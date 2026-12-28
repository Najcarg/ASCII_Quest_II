<?php
declare(strict_types=1);
require_once __DIR__ . '/CombatEnemyResolver.php';

require_once __DIR__ . '/CombatDefinitionRegistry.php';
require_once __DIR__ . '/CharacterProgression.php';
require_once __DIR__ . '/SkillService.php';
require_once __DIR__ . '/CombatPlayerActionEvaluator.php';
require_once __DIR__ . '/CombatEquipmentProvider.php';
require_once __DIR__ . '/CombatTurnEngine.php';
require_once __DIR__ . '/ItemProjector.php';
require_once __DIR__ . '/CombatStatusEffects.php';

final class CombatStateProjector
{
    private const EVENT_EMPHASIS = [
        'critical',
        'blocked',
        'level_up',
        'dead',
    ];

    // Event types persist the server decision without adding snapshot/schema columns.
    private const ATTACK_RESULTS = [
        'player_attack_hit' => ['outcome' => 'HIT', 'blocked' => false],
        'player_attack_miss' => ['outcome' => 'MISS', 'blocked' => false],
        'player_attack_critical' => ['outcome' => 'CRITICAL', 'blocked' => false],
        'player_attack_critical_block' => ['outcome' => 'CRITICAL', 'blocked' => true],
        'player_attack_block' => ['outcome' => 'BLOCK', 'blocked' => true],
        'enemy_attack_hit' => ['outcome' => 'HIT', 'blocked' => false],
        'enemy_attack_dodge' => ['outcome' => 'DODGE', 'blocked' => false],
        'enemy_attack_block' => ['outcome' => 'BLOCK', 'blocked' => true],
    ];

    private CombatPlayerActionEvaluator $playerActionEvaluator;
    private ItemProjector $itemProjector;

    public function __construct(
        private object $repository,
        private CombatDefinitionRegistry $definitions,
        ?CombatPlayerActionEvaluator $playerActionEvaluator = null,
        ?ItemProjector $itemProjector = null,
        private ?CombatEquipmentProvider $equipmentProvider = null,
        private ?SkillService $skillService = null,
    ) {
        $this->playerActionEvaluator = $playerActionEvaluator ??
            new CombatPlayerActionEvaluator(
                new CombatTurnEngine($definitions->turnDurationSeconds()),
            );
        $this->itemProjector = $itemProjector ?? new ItemProjector();
    }

    public function project(array $character, array $encounter): array
    {
        $encounterId = self::integer($encounter, 'id');
        $enemy = CombatEnemyResolver::resolve($encounter);
        if ($enemy === null) {
            throw new RuntimeException('Stored combat enemy is unavailable.');
        }

        $lockedActions = $this->repository->actionsForEncounter($encounterId);
        $playerActions = [];
        $activeEnemyAction = null;
        $reactionPrompt = null;
        $activeEffects = [];
        $timelineMs = self::integer($encounter, 'timeline_elapsed_ms');
        foreach ($lockedActions as $action) {
            if (($action['actor'] ?? null) === 'player') {
                $playerActions[] = self::allowlist($action, [
                    'id', 'action_kind', 'definition_key', 'state',
                    'started_timeline_ms', 'resolves_timeline_ms',
                    'cooldown_ready_timeline_ms', 'completed_timeline_ms',
                ]);
                if (($action['snapshot_skill_definition'] ?? null) !== null) {
                    $frozen=SkillCatalogue::decodeSnapshot($action['snapshot_skill_definition']);
                    $last=array_key_last($playerActions);
                    $playerActions[$last]['name']=$frozen['name'];
                    $playerActions[$last]['skill_slot']=$frozen['slot'];
                }
            }
            if (
                ($action['actor'] ?? null) === 'system' &&
                ($action['action_kind'] ?? null) === 'skill' &&
                ($action['state'] ?? null) === 'resolved'
            ) {
                $effect = $this->definitions->playerEffect(
                    (string) ($action['definition_key'] ?? ''),
                );
                if ($effect !== null) {
                    $startedTimelineMs = self::integer($action, 'started_timeline_ms');
                    $endsTimelineMs = self::integer($action, 'resolves_timeline_ms');
                    if ($startedTimelineMs <= $timelineMs && $endsTimelineMs > $timelineMs) {
                        $activeEffects[] = [
                            'key' => (string) $effect['key'],
                            'name' => (string) $effect['name'],
                            'started_timeline_ms' => $startedTimelineMs,
                            'ends_timeline_ms' => $endsTimelineMs,
                        ];
                    }
                }
            }
            if (
                $activeEnemyAction !== null ||
                ($encounter['status'] ?? null) !== 'active' ||
                ($action['actor'] ?? null) !== 'enemy' ||
                ($action['state'] ?? null) !== 'pending'
            ) {
                continue;
            }

            $definitionKey = (string) ($action['definition_key'] ?? '');
            $definition = $enemy['actions'][$definitionKey] ?? null;
            if (!is_array($definition)) {
                throw new RuntimeException('Stored enemy combat action is unavailable.');
            }
            $activeEnemyAction = [
                'id' => self::integer($action, 'id'),
                'action_kind' => (string) $action['action_kind'],
                'definition_key' => $definitionKey,
                'name' => (string) $definition['name'],
                'damage_type' => (string) $definition['damage_type'],
                'state' => 'pending',
                'started_timeline_ms' => self::integer($action, 'started_timeline_ms'),
                'resolves_timeline_ms' => self::integer($action, 'resolves_timeline_ms'),
            ];

            if ($reactionPrompt === null) {
                $reactionPrompt = self::reactionPrompt(
                    $action,
                    $definition,
                    $timelineMs,
                );
            }
        }

        $events = [];
        foreach ($this->repository->eventsForEncounter($encounterId) as $event) {
            $emphasis = $event['emphasis'] ?? null;
            $events[] = [
                'sequence_number' => self::integer($event, 'sequence_number'),
                'message' => (string) ($event['message'] ?? ''),
                'emphasis' => is_string($emphasis) && in_array(
                    $emphasis,
                    self::EVENT_EMPHASIS,
                    true,
                ) ? $emphasis : null,
            ] + (self::ATTACK_RESULTS[$event['event_type'] ?? ''] ?? []);
        }

        $playerAttackDefinition = $this->definitions->playerAction(
            CombatPlayerActionEvaluator::WEAPON_ACTION_KEY,
        );
        if ($playerAttackDefinition === null) {
            throw new RuntimeException('Player weapon action is unavailable.');
        }
        $playerAttackState = $this->playerActionState(
            $encounter, $character, $lockedActions, $playerAttackDefinition,
        );
        $playerSkills = [];
        if ($this->skillService !== null) {
            foreach ($this->skillService->combatSlots($character) as $slot) {
                $definition = $slot['definition'];
                $skillState = $definition === null ? [
                    'duration_ms'=>0,'cooldown_started_timeline_ms'=>null,'cooldown_ready_timeline_ms'=>null,
                    'available'=>false,'disabled_reason'=>'empty_slot',
                ] : $this->playerActionState($encounter,$character,$lockedActions,$definition);
                if ($slot['disabled_reason'] !== null) { $skillState['available']=false; $skillState['disabled_reason']=$slot['disabled_reason']; }
                $playerSkills[] = [
                    'slot'=>$slot['slot'],'key'=>$slot['key'],'name'=>$slot['name'] ?? 'Empty',
                    'duration_ms'=>$skillState['duration_ms'],
                    'cooldown_ms'=>$definition===null?0:(int)round($definition['cooldown_seconds']*1000),
                    'cooldown_started_timeline_ms'=>$skillState['cooldown_started_timeline_ms'],
                    'cooldown_ready_timeline_ms'=>$skillState['cooldown_ready_timeline_ms'],
                    'available'=>$skillState['available'],'disabled_reason'=>$skillState['disabled_reason'],
                    'effect'=>$slot['effect'],'damage_type'=>$definition['damage_type']??null,
                    'damage'=>$definition['prototype_damage']??0,'requires_slot'=>true,
                ];
            }
        } else {
            // Explicit legacy fixture adapter. Real PDO bootstrap always supplies SkillService.
            foreach ($this->definitions->playerActions() as $definition) {
                if (($definition['kind'] ?? null) !== 'skill') { continue; }
                $skillState = $this->playerActionState($encounter,$character,$lockedActions,$definition);
                $playerSkills[] = [
                    'slot'=>(string)$definition['slot'],'key'=>(string)$definition['key'],'name'=>(string)$definition['name'],
                    'duration_ms'=>$skillState['duration_ms'],
                    'cooldown_started_timeline_ms'=>$skillState['cooldown_started_timeline_ms'],
                    'cooldown_ready_timeline_ms'=>$skillState['cooldown_ready_timeline_ms'],
                    'available'=>$skillState['available'],'disabled_reason'=>$skillState['disabled_reason'],
                ];
            }
        }

        return [
            'encounter_id' => $encounterId,
            'status' => (string) $encounter['status'],
            'server_observed_at' => (new DateTimeImmutable(
                (string) ($encounter['last_synchronized_at'] ?? ''),
                new DateTimeZone('UTC'),
            ))->format(DATE_ATOM),
            'timeline' => ['elapsed_ms' => self::integer($encounter, 'timeline_elapsed_ms')],
            'version' => self::integer($encounter, 'version'),
            'turn' => [
                'number' => self::integer($encounter, 'turn_number'),
                'started_timeline_ms' => self::integer($encounter, 'turn_started_timeline_ms'),
                'ends_timeline_ms' => $this->playerActionEvaluator->turnEndsTimelineMs($encounter),
                'player_actions_remaining' => self::integer($encounter, 'player_actions_remaining'),
                'enemy_actions_remaining' => self::integer($encounter, 'enemy_actions_remaining'),
            ],
            'champion' => [
                'id' => self::integer($character, 'id'),
                'current_hp' => self::integer($character, 'current_hp'),
                'current_mana' => self::integer($character, 'current_mana'),
                'progression' => CharacterProgression::project($character),
            ],
            'enemy' => [
                'key' => (string) $enemy['key'],
                'name' => (string) $enemy['name'],
                'glyph' => (string) $enemy['glyph'],
                'current_hp' => self::integer($encounter, 'enemy_current_hp'),
                'maximum_hp' => self::integer($encounter, 'enemy_max_hp'),
                'active_action' => $activeEnemyAction,
                'status_effects' => (new CombatStatusEffects($this->repository))->project($encounter),
            ],
            'player_attack' => [
                'key' => (string) $playerAttackDefinition['key'],
                'name' => (string) $playerAttackDefinition['name'],
                'duration_ms' => $playerAttackState['duration_ms'],
                'cooldown_started_timeline_ms' =>
                    $playerAttackState['cooldown_started_timeline_ms'],
                'cooldown_ready_timeline_ms' =>
                    $playerAttackState['cooldown_ready_timeline_ms'],
                'available' => $playerAttackState['available'],
                'disabled_reason' => $playerAttackState['disabled_reason'],
            ],
            'player_skills' => $playerSkills,
            'player_actions' => $playerActions,
            'active_effects' => $activeEffects,
            'reaction_prompt' => $reactionPrompt,
            'potion' => [
                'key' => (string) ($encounter['potion_key'] ?? ''),
                'charge_allowance' => self::integer($encounter, 'potion_charge_allowance'),
                'charges_remaining' => self::integer($encounter, 'potion_charges_remaining'),
            ],
            'battle_events' => $events,
            'loot_phase' => ($encounter['status'] ?? null) === 'victory_loot'
                ? [
                    'rewards' => [
                        'gold' => self::integer($encounter, 'reward_gold'),
                        'experience' => self::integer($encounter, 'reward_experience'),
                        // NULL means pre-012 history: do not invent a level-up.
                        'progression' => CharacterProgression::rewardSnapshot($encounter['reward_progression'] ?? null),
                    ],
                    'physical_drops' => ($encounter['item_drops_generated_at'] ?? null) === null
                        ? []
                        : $this->physicalDrops($encounterId),
                ]
                : null,
        ] + ($this->skillService===null?[]:['skill_state'=>$this->skillService->stateForCombat($character,$encounter)]);
    }

    private function playerActionState(
        array $encounter,
        array $character,
        array $actions,
        array $definition,
    ): array {
        $baseDurationMs = (int) round((float) ($definition['duration_seconds'] ?? 0) * 1000);
        try {
            $durationMs = $this->equipmentProvider !== null && method_exists($this->equipmentProvider, 'effectiveDurationMs')
                ? $this->equipmentProvider->effectiveDurationMs(
                    $character,
                    (string) $definition['key'],
                    $baseDurationMs,
                )
                : $baseDurationMs;
        } catch (DomainException $exception) {
            if (($definition['kind'] ?? null) !== 'weapon') {
                throw $exception;
            }
            $state = $this->playerActionEvaluator->evaluate(
                $encounter, $character, $actions, $definition, $baseDurationMs,
            );
            $state['available'] = false;
            $state['disabled_reason'] = 'weapon_unavailable';
            return $state;
        }

        return $this->playerActionEvaluator->evaluate(
            $encounter, $character, $actions, $definition, $durationMs,
        );
    }

    private function physicalDrops(int $encounterId): array
    {
        if (!method_exists($this->repository, 'dropsForEncounter')) {
            return [];
        }
        $rows = array_values(array_filter(
            $this->repository->dropsForEncounter($encounterId),
            static fn (array $row): bool => ($row['claim_state'] ?? null) !== 'none',
        ));
        $itemIds = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $affixes = method_exists($this->repository, 'affixesForItems')
            ? $this->repository->affixesForItems($itemIds)
            : [];
        $drops = [];
        foreach ($rows as $row) {
            $dropId = self::integer($row, 'drop_id');
            $itemId = self::integer($row, 'id');
            $drops[] = [
                'id' => $dropId,
                'claim_state' => (string) $row['claim_state'],
                'item' => $this->itemProjector->projectItem($row, $affixes[$itemId] ?? []),
            ];
        }
        return $drops;
    }

    private static function integer(array $values, string $key): int
    {
        $value = $values[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A-?\d+\z/D', $value) === 1) {
            return (int) $value;
        }

        throw new InvalidArgumentException('Invalid combat integer: ' . $key);
    }

    private static function allowlist(array $values, array $keys): array
    {
        $result = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $values)) {
                $result[$key] = $values[$key];
            }
        }

        return $result;
    }

    private static function reactionPrompt(
        array $action,
        array $definition,
        int $timelineMs,
    ): ?array {
        $token = $action['block_token'] ?? null;
        $expiresTimelineMs = $action['block_expires_timeline_ms'] ?? null;
        $promptX = $action['block_prompt_x'] ?? null;
        $promptY = $action['block_prompt_y'] ?? null;
        if (
            ($action['block_attempted_timeline_ms'] ?? null) !== null ||
            !is_string($token) ||
            preg_match('/\A[0-9a-f]{64}\z/D', $token) !== 1 ||
            (!is_int($expiresTimelineMs) && !is_string($expiresTimelineMs)) ||
            preg_match('/\A\d+\z/D', (string) $expiresTimelineMs) !== 1 ||
            (int) $expiresTimelineMs <= $timelineMs ||
            !is_numeric($promptX) ||
            !is_numeric($promptY) ||
            (float) $promptX < 0.0 ||
            (float) $promptX > 1.0 ||
            (float) $promptY < 0.0 ||
            (float) $promptY > 1.0
        ) {
            return null;
        }

        return [
            'enemy_action_id' => self::integer($action, 'id'),
            'definition_key' => (string) $action['definition_key'],
            'name' => (string) $definition['name'],
            'damage_type' => (string) $definition['damage_type'],
            'resolves_timeline_ms' => self::integer($action, 'resolves_timeline_ms'),
            'expires_timeline_ms' => (int) $expiresTimelineMs,
            'block_token' => $token,
            'x' => (float) $promptX,
            'y' => (float) $promptY,
        ];
    }
}
