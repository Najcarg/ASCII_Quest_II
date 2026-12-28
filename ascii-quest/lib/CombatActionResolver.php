<?php
declare(strict_types=1);
require_once __DIR__ . '/CombatEnemyResolver.php';

require_once __DIR__ . '/BlockResolver.php';
require_once __DIR__ . '/SkillCatalogue.php';
require_once __DIR__ . '/CharacterStats.php';
require_once __DIR__ . '/CombatDefinitionRegistry.php';
require_once __DIR__ . '/CombatEquipmentProvider.php';
require_once __DIR__ . '/CombatRepository.php';
require_once __DIR__ . '/EnemyDefenseResolver.php';
require_once __DIR__ . '/CombatStatusEffects.php';
require_once __DIR__ . '/SystemCombatRandomSource.php';

final class CombatActionResolver
{
    public function __construct(
        private CombatRepository $repository,
        private CombatDefinitionRegistry $definitions,
        private CombatEquipmentProvider $equipment,
        private EnemyDefenseResolver $enemyDefense,
        private BlockResolver $blockResolver,
        private ?CombatRandomSource $statusRandom = null,
    ) {
    }

    public function resolvePending(
        array $encounter,
        array $lockedCharacter,
        array $lockedAction,
    ): array {
        CombatEnemyResolver::resolve($encounter);
        if (($lockedAction['state'] ?? null) !== 'pending') {
            throw new DomainException('Only a pending combat action can be resolved.');
        }
        self::assertActionBelongsToEncounter($encounter, $lockedAction);

        return match ($lockedAction['actor'] ?? null) {
            'player' => $this->resolvePlayerAction(
                $encounter,
                $lockedCharacter,
                $lockedAction,
            ),
            'enemy' => $this->resolveEnemyAttackUsingCurrentDefense(
                $encounter,
                $lockedCharacter,
                $lockedAction,
            ),
            default => throw new DomainException('Unsupported combat action actor.'),
        };
    }

    private function resolvePlayerAction(
        array $encounter,
        array $lockedCharacter,
        array $lockedAction,
    ): array {
        $definitionKey = self::requiredString($lockedAction, 'definition_key');
        $frozenSkill = $lockedAction['snapshot_skill_definition'] ?? null;
        $definition = $frozenSkill === null ? $this->definitions->playerAction($definitionKey)
            : SkillCatalogue::decodeSnapshot($frozenSkill);
        if ($frozenSkill === null && ($lockedAction['action_kind'] ?? null) === 'skill' && $definitionKey !== 'prototype_flame_strike') {
            throw new DomainException('Canonical pending skill snapshot is missing.');
        }
        if (($definition['key'] ?? null) !== $definitionKey) { throw new DomainException('Frozen action identity mismatch.'); }
        if ($frozenSkill !== null && CharacterProgression::nonNegativeInteger($lockedAction['snapshot_base_damage'] ?? null) !== $definition['prototype_damage']) {
            throw new DomainException('Frozen skill numeric snapshot mismatch.');
        }
        if (
            $definition === null ||
            !in_array($definition['kind'] ?? null, ['weapon', 'skill'], true) ||
            ($lockedAction['action_kind'] ?? null) !== ($definition['kind'] ?? null) ||
            (($definition['kind'] ?? null) === 'skill' &&
                ($lockedAction['snapshot_damage_type'] ?? null) !== ($definition['damage_type'] ?? null))
        ) {
            throw new DomainException('Unsupported player combat action.');
        }

        $enemyDefinition = $this->enemyDefinition($encounter);
        $statuses = new CombatStatusEffects($this->repository);
        $enemyDefinition['server_only']['active_shock_potency'] = $statuses->potency(
            (int) $encounter['id'], 'shock', (int) $lockedAction['resolves_timeline_ms'],
        );
        $damage = $this->enemyDefense->resolve($lockedAction, $enemyDefinition);
        $appliedDamage = self::requiredNonNegativeInteger($damage, 'applied_damage');
        $preventedDamage = self::requiredNonNegativeInteger($damage, 'prevented_damage');
        $enemyCurrentHp = self::requiredNonNegativeInteger($encounter, 'enemy_current_hp');
        $completedTimelineMs = self::requiredNonNegativeInteger(
            $lockedAction,
            'resolves_timeline_ms',
        );

        $encounter['enemy_current_hp'] = max(0, $enemyCurrentHp - $appliedDamage);
        $oldCurrentHp = self::requiredNonNegativeInteger($lockedCharacter, 'current_hp');
        $lockedCharacter = $this->applyLifeOnHit($lockedCharacter, $definition, $damage);
        $healed = self::requiredNonNegativeInteger($lockedCharacter, 'current_hp') - $oldCurrentHp;

        if (!$this->repository->resolveLockedActionWithDamage(
            self::requiredPositiveInteger($encounter, 'id'),
            self::requiredPositiveInteger($lockedAction, 'id'),
            $completedTimelineMs,
            $appliedDamage,
            $preventedDamage,
        )) {
            throw new RuntimeException('Pending player action resolution could not be persisted.');
        }

        $this->recordOutcome($encounter, $damage, true);
        if ($healed > 0) {
            $this->repository->appendEvent(
                self::requiredPositiveInteger($encounter, 'id'),
                'player_life_on_hit',
                "You recover {$healed} Life.",
                null,
            );
        }

        $statuses->applyContact($encounter, $lockedAction, $damage, $enemyDefinition,
            $this->statusRandom ??= new SystemCombatRandomSource());

        $statuses->applySkillContact($encounter, $lockedAction, $damage, $enemyDefinition,
            $this->statusRandom ??= new SystemCombatRandomSource());

        if (($definition['kind'] ?? null) === 'skill' && isset($definition['effect'])) {
            $this->createResolvedEffect(
                self::requiredPositiveInteger($encounter, 'id'),
                self::requiredPositiveInteger($lockedAction, 'id'),
                $completedTimelineMs,
                $definition,
            );
        }

        return [
            'encounter' => $encounter,
            'character' => $lockedCharacter,
        ];
    }

    private function applyLifeOnHit(array $character, array $definition, array $damage): array
    {
        $currentHp = self::requiredNonNegativeInteger($character, 'current_hp');
        if (
            ($definition['kind'] ?? null) !== 'weapon' ||
            ($character['life_state'] ?? null) !== 'alive' ||
            $currentHp === 0 ||
            !in_array($damage['outcome'] ?? null, ['HIT', 'CRITICAL', 'BLOCK'], true)
        ) {
            return $character;
        }

        // Resolution-time utility, using the same equipment-aware authority as
        // CombatService. Equipment mutations are blocked in unresolved combat.
        // Offensive snapshots remain immutable; percentage Block is landed contact
        // even when its rounding leaves zero applied damage.
        $stats = method_exists($this->equipment, 'characterStats')
            ? $this->equipment->characterStats($character)
            : CharacterStats::calculate($character);
        $lifeOnHit = self::requiredNonNegativeInteger($stats['utility'], 'life_on_hit');
        $maxLife = self::requiredNonNegativeInteger($stats['resources'], 'max_life');
        // Subtract before adding: never overflow the cap, or damage an already
        // over-cap Champion. Normal equipment HP clamping remains unchanged.
        $healed = min($lifeOnHit, max(0, $maxLife - $currentHp));
        if ($healed === 0) {
            return $character;
        }
        $newCurrentHp = $currentHp + $healed;
        if (!$this->repository->updateLockedCharacterCurrentHp(
            self::requiredPositiveInteger($character, 'user_id'),
            self::requiredPositiveInteger($character, 'id'),
            $currentHp,
            $newCurrentHp,
        )) {
            throw new RuntimeException('Champion current HP changed before Life on Hit resolution.');
        }
        $character['current_hp'] = $newCurrentHp;

        return $character;
    }

    private function createResolvedEffect(
        int $encounterId,
        int $parentActionId,
        int $startedTimelineMs,
        array $skillDefinition,
    ): void {
        $effect = $skillDefinition['effect'] ?? null;
        if (!is_array($effect)) {
            throw new DomainException('Player skill effect is unavailable.');
        }
        $durationMs = (int) round((float) ($effect['duration_seconds'] ?? 0) * 1000);
        if ($durationMs <= 0) {
            throw new DomainException('Player skill effect duration is invalid.');
        }

        $stored = $this->repository->createAction($encounterId, [
            'parent_action_id' => $parentActionId,
            'actor' => 'system',
            'action_kind' => 'skill',
            'definition_key' => self::requiredString($effect, 'key'),
            'request_token' => null,
            'active_slot' => null,
            'state' => 'resolved',
            'started_timeline_ms' => $startedTimelineMs,
            'resolves_timeline_ms' => $startedTimelineMs + $durationMs,
            'cooldown_ready_timeline_ms' => null,
            'completed_timeline_ms' => $startedTimelineMs,
            'snapshot_weapon_key' => null,
            'snapshot_damage_type' => null,
            'snapshot_base_damage' => null,
            'snapshot_accuracy' => null,
            'snapshot_critical_chance' => null,
            'snapshot_critical_damage' => null,
        ]);
        if (
            ($stored['actor'] ?? null) !== 'system' ||
            ($stored['state'] ?? null) !== 'resolved' ||
            self::requiredPositiveInteger($stored, 'parent_action_id') !== $parentActionId
        ) {
            throw new RuntimeException('Player skill effect persistence returned invalid state.');
        }
    }

    private function resolveEnemyAttackUsingCurrentDefense(
        array $encounter,
        array $lockedCharacter,
        array $lockedAction,
    ): array {
        $enemyDefinition = $this->enemyDefinition($encounter);
        $definitionKey = self::requiredString($lockedAction, 'definition_key');
        $definition = $enemyDefinition['actions'][$definitionKey] ?? null;
        if (
            !is_array($definition) ||
            !in_array($definitionKey, ['smash', 'fire_slam'], true) ||
            ($lockedAction['action_kind'] ?? null) !== ($definition['kind'] ?? null) ||
            ($lockedAction['snapshot_damage_type'] ?? null) !== ($definition['damage_type'] ?? null)
        ) {
            throw new DomainException('Unsupported enemy combat action.');
        }

        $damage = $this->blockResolver->resolve(
            $lockedAction,
            $this->equipment->currentDefense($lockedCharacter),
            ($lockedAction['block_attempted_timeline_ms'] ?? null) !== null,
        );
        $appliedDamage = self::requiredNonNegativeInteger($damage, 'applied_damage');
        $preventedDamage = self::requiredNonNegativeInteger($damage, 'prevented_damage');
        $currentHp = self::requiredNonNegativeInteger($lockedCharacter, 'current_hp');
        $newCurrentHp = max(0, $currentHp - $appliedDamage);

        if (!$this->repository->updateLockedCharacterCurrentHp(
            self::requiredPositiveInteger($lockedCharacter, 'user_id'),
            self::requiredPositiveInteger($lockedCharacter, 'id'),
            $currentHp,
            $newCurrentHp,
        )) {
            throw new RuntimeException('Champion current HP changed before action resolution.');
        }
        if (!$this->repository->resolveLockedActionWithDamage(
            self::requiredPositiveInteger($encounter, 'id'),
            self::requiredPositiveInteger($lockedAction, 'id'),
            self::requiredNonNegativeInteger($lockedAction, 'resolves_timeline_ms'),
            $appliedDamage,
            $preventedDamage,
        )) {
            throw new RuntimeException('Pending enemy action resolution could not be persisted.');
        }

        $this->recordOutcome($encounter, $damage, false);
        $lockedCharacter['current_hp'] = $newCurrentHp;

        return [
            'encounter' => $encounter,
            'character' => $lockedCharacter,
        ];
    }

    private function recordOutcome(array $encounter, array $damage, bool $player): void
    {
        $outcome = $damage['outcome'] ?? null;
        if (!in_array($outcome, ['HIT', 'MISS', 'CRITICAL', 'DODGE', 'BLOCK'], true)) {
            throw new DomainException('Combat damage outcome is unavailable.');
        }
        $enemyName = self::requiredString($this->enemyDefinition($encounter), 'name');
        $applied = self::requiredNonNegativeInteger($damage, 'applied_damage');
        $blocked = ($damage['blocked'] ?? false) === true;
        $message = $player
            ? match ($outcome) {
                'MISS' => "You miss {$enemyName}.",
                'CRITICAL' => "CRITICAL! You hit {$enemyName} for {$applied} damage.",
                'BLOCK' => "BLOCK! {$enemyName} blocks your attack; you deal {$applied} damage.",
                default => "You hit {$enemyName} for {$applied} damage.",
            }
            : match ($outcome) {
                'DODGE' => "DODGE! You dodge {$enemyName}'s attack.",
                'BLOCK' => "BLOCK! You block {$enemyName}'s attack and take {$applied} damage.",
                default => "{$enemyName} hits you for {$applied} damage.",
            };
        if ($player && $outcome === 'CRITICAL' && $blocked) {
            $secondClause = " {$enemyName} partially blocks the attack.";
            // VARCHAR(500) counts characters, not UTF-8 bytes. Keep short-name
            // wording; a long combined message needs the full identity only once.
            if (preg_match_all('/./us', $message . $secondClause) > 500) {
                $secondClause = ' The attack is partially blocked.';
            }
            $message .= $secondClause;
        }
        $this->repository->appendEvent(
            self::requiredPositiveInteger($encounter, 'id'),
            ($player ? 'player_attack_' : 'enemy_attack_') . strtolower($outcome) .
                ($outcome === 'CRITICAL' && $blocked ? '_block' : ''),
            $message,
            match ($outcome) {
                'CRITICAL' => 'critical',
                'BLOCK' => 'blocked',
                default => null,
            },
        );
    }

    private function enemyDefinition(array $encounter): array
    {
        $enemyKey = self::requiredString($encounter, 'enemy_key');
        $definition = CombatEnemyResolver::resolve($encounter);
        if ($definition === null) {
            throw new DomainException('Combat enemy definition is unavailable.');
        }

        return $definition;
    }

    private static function assertActionBelongsToEncounter(
        array $encounter,
        array $lockedAction,
    ): void {
        if (
            self::requiredPositiveInteger($encounter, 'id') !==
            self::requiredPositiveInteger($lockedAction, 'encounter_id')
        ) {
            throw new DomainException('Combat action does not belong to the encounter.');
        }
    }

    private static function requiredString(array $values, string $key): string
    {
        $value = $values[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw new DomainException("Combat action field {$key} is invalid.");
        }

        return $value;
    }

    private static function requiredPositiveInteger(array $values, string $key): int
    {
        $value = self::requiredNonNegativeInteger($values, $key);
        if ($value === 0) {
            throw new DomainException("Combat action field {$key} must be positive.");
        }

        return $value;
    }

    private static function requiredNonNegativeInteger(array $values, string $key): int
    {
        $value = $values[$key] ?? null;
        if (is_string($value) && preg_match('/^\d+$/D', $value) === 1) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < 0) {
            throw new DomainException("Combat action field {$key} is invalid.");
        }

        return $value;
    }
}
