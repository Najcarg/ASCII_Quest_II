<?php
declare(strict_types=1);
require_once __DIR__ . '/CombatEnemyResolver.php';

require_once __DIR__ . '/CombatClock.php';
require_once __DIR__ . '/CharacterProgression.php';
require_once __DIR__ . '/CombatActionResolver.php';
require_once __DIR__ . '/CaveBrutePolicy.php';
require_once __DIR__ . '/CombatDefinitionRegistry.php';
require_once __DIR__ . '/CombatRandomSource.php';
require_once __DIR__ . '/CombatTurnEngine.php';
require_once __DIR__ . '/ItemDropService.php';

final class CombatSynchronizer
{
    private int $maxCatchupMilliseconds;
    private Closure $dueEventProcessor;
    private ?object $repository;
    private ?CombatDefinitionRegistry $definitions;
    private ?CaveBrutePolicy $caveBrutePolicy;
    private ?CombatActionResolver $actionResolver;
    private ?CombatRandomSource $randomSource;
    private ?ItemDropService $itemDropService;

    public function __construct(
        private CombatClock $clock,
        private CombatTurnEngine $turnEngine,
        float $maxCatchupSeconds,
        ?Closure $dueEventProcessor = null,
        ?object $repository = null,
        ?CombatDefinitionRegistry $definitions = null,
        ?CaveBrutePolicy $caveBrutePolicy = null,
        ?CombatActionResolver $actionResolver = null,
        ?CombatRandomSource $randomSource = null,
        ?ItemDropService $itemDropService = null,
    ) {
        if (!is_finite($maxCatchupSeconds) || $maxCatchupSeconds <= 0) {
            throw new InvalidArgumentException('Combat catch-up limit must be positive.');
        }

        $this->maxCatchupMilliseconds = (int) round($maxCatchupSeconds * 1000);
        if ($this->maxCatchupMilliseconds <= 0) {
            throw new InvalidArgumentException('Combat catch-up limit is too short.');
        }

        $this->repository = $repository;
        $this->definitions = $definitions;
        $this->caveBrutePolicy = $caveBrutePolicy;
        $this->actionResolver = $actionResolver;
        $this->randomSource = $randomSource;
        $this->itemDropService = $itemDropService;

        $this->dueEventProcessor = $dueEventProcessor ?? ($repository === null
            ? static fn (array $encounter, int $throughTimelineMs): array => $encounter
            : static function (array $encounter, int $throughTimelineMs) use ($repository): array {
                $encounterId = self::integer($encounter, 'id');
                foreach ($repository->lockActionsForEncounter($encounterId) as $action) {
                    if (
                        ($action['actor'] ?? null) !== 'player' ||
                        ($action['action_kind'] ?? null) !== 'weapon' ||
                        ($action['state'] ?? null) !== 'pending'
                    ) {
                        continue;
                    }
                    $resolvesAt = self::integer($action, 'resolves_timeline_ms');
                    if ($resolvesAt > $throughTimelineMs) {
                        continue;
                    }
                    if (!$repository->resolveLockedAction(
                        $encounterId,
                        self::positiveInteger($action, 'id'),
                        $resolvesAt,
                    )) {
                        throw new RuntimeException('Combat action resolution changed concurrently.');
                    }
                }

                return $encounter;
            });
    }

    public function synchronize(
        array $encounter,
        array $lockedCharacter,
        int $playerActionAllowance,
        int $enemyActionAllowance,
    ): array {
        if ($this->definitions !== null) {
            $enemyActionAllowance = CombatEnemyResolver::resolve($encounter)['action'];
        }
        if ($this->actionResolver === null) {
            return [
                'encounter' => $this->synchronizeWithoutActionResolver(
                    $encounter,
                    $lockedCharacter,
                    $playerActionAllowance,
                    $enemyActionAllowance,
                ),
                'character' => $lockedCharacter,
            ];
        }
        if (
            $this->repository === null ||
            $this->definitions === null ||
            $this->caveBrutePolicy === null
        ) {
            throw new LogicException(
                'Chronological combat synchronization requires locked combat dependencies.',
            );
        }

        return $this->synchronizeChronologically(
            $encounter,
            $lockedCharacter,
            $playerActionAllowance,
            $enemyActionAllowance,
        );
    }

    private function synchronizeWithoutActionResolver(
        array $encounter,
        array $lockedCharacter,
        int $playerActionAllowance,
        int $enemyActionAllowance,
    ): array {
        $timeline = self::integer($encounter, 'timeline_elapsed_ms');
        $lastSynchronizedAt = self::utcTimestamp($encounter, 'last_synchronized_at');
        $serverNow = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));

        $actualGapMilliseconds = max(
            0,
            self::epochMilliseconds($serverNow) - self::epochMilliseconds($lastSynchronizedAt),
        );
        $appliedGapMilliseconds = min(
            $actualGapMilliseconds,
            $this->maxCatchupMilliseconds,
        );

        $targetTimeline = $timeline + $appliedGapMilliseconds;
        $encounter['last_synchronized_at'] = $serverNow->format('Y-m-d H:i:s.u');

        $turnStart = self::integer($encounter, 'turn_started_timeline_ms');
        $turnState = $this->turnEngine->synchronizeTurn(
            [],
            $turnStart,
            $playerActionAllowance,
            $enemyActionAllowance,
        );
        $turnState['turn_number'] = self::positiveInteger($encounter, 'turn_number');
        $turnState['player_actions_remaining'] = self::integer(
            $encounter,
            'player_actions_remaining',
        );
        $turnState['enemy_actions_remaining'] = self::integer(
            $encounter,
            'enemy_actions_remaining',
        );

        $cursor = $timeline;
        if (
            ($encounter['enemy_ai_initialized_timeline_ms'] ?? null) !== null &&
            self::integer($encounter, 'next_enemy_decision_timeline_ms') <= $cursor
        ) {
            if (
                $lockedCharacter === null ||
                $this->repository === null ||
                $this->definitions === null ||
                $this->caveBrutePolicy === null
            ) {
                throw new LogicException(
                    'Enemy decision processing requires locked combat dependencies.',
                );
            }
            $decisionResult = $this->processEnemyDecisionAtCursor(
                $encounter,
                $lockedCharacter,
                $turnState,
                $cursor,
            );
            $encounter = $decisionResult['encounter'];
            $turnState = $decisionResult['turn_state'];
            // The one-shot Task 5 hook has no later enemy-decision candidate.
            // Task 6 will reuse the returned invocation-local suppression flag.
        }

        if (($encounter['status'] ?? null) !== 'active') {
            return $encounter;
        }

        while ($cursor < $targetTimeline) {
            $nextTimeline = min(
                $targetTimeline,
                $turnState['turn_ends_timeline_ms'],
            );
            if ($nextTimeline <= $cursor) {
                throw new DomainException('Stored combat Turn is behind its logical timeline.');
            }

            $encounter['timeline_elapsed_ms'] = $nextTimeline;

            // This seam deliberately runs before a same-position Turn rollover.
            // Later tasks can resolve persisted due actions here in chronological
            // order without changing the authoritative timeline architecture.
            $encounter = ($this->dueEventProcessor)($encounter, $nextTimeline);
            $processedTimeline = self::integer($encounter, 'timeline_elapsed_ms');
            if ($processedTimeline <= $cursor || $processedTimeline > $nextTimeline) {
                throw new DomainException(
                    'Combat due-event processing returned an invalid logical timeline.',
                );
            }

            $turnState['player_actions_remaining'] = self::integer(
                $encounter,
                'player_actions_remaining',
            );
            $turnState['enemy_actions_remaining'] = self::integer(
                $encounter,
                'enemy_actions_remaining',
            );
            if (($encounter['status'] ?? null) !== 'active') {
                $targetTimeline = $processedTimeline;
                $cursor = $processedTimeline;
                break;
            }

            $turnState = $this->turnEngine->synchronizeTurn(
                $turnState,
                $processedTimeline,
                $playerActionAllowance,
                $enemyActionAllowance,
            );
            self::copyTurnState($turnState, $encounter);
            $cursor = $processedTimeline;
        }

        $encounter['timeline_elapsed_ms'] = $targetTimeline;
        $encounter['next_enemy_decision_timeline_ms'] = max(
            self::integer($encounter, 'next_enemy_decision_timeline_ms'),
            self::integer($encounter, 'turn_started_timeline_ms'),
        );

        return $encounter;
    }

    private function synchronizeChronologically(
        array $encounter,
        array $lockedCharacter,
        int $playerActionAllowance,
        int $enemyActionAllowance,
    ): array {
        $startTimeline = self::integer($encounter, 'timeline_elapsed_ms');
        $lastSynchronizedAt = self::utcTimestamp($encounter, 'last_synchronized_at');
        $serverNow = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $actualGapMilliseconds = max(
            0,
            self::epochMilliseconds($serverNow) - self::epochMilliseconds($lastSynchronizedAt),
        );
        $targetTimeline = $startTimeline + min(
            $actualGapMilliseconds,
            $this->maxCatchupMilliseconds,
        );
        $encounter['last_synchronized_at'] = $serverNow->format('Y-m-d H:i:s.u');

        $turnStart = self::integer($encounter, 'turn_started_timeline_ms');
        $turnState = $this->turnEngine->synchronizeTurn(
            [],
            $turnStart,
            $playerActionAllowance,
            $enemyActionAllowance,
        );
        $turnState['turn_number'] = self::positiveInteger($encounter, 'turn_number');
        $turnState['player_actions_remaining'] = self::integer(
            $encounter,
            'player_actions_remaining',
        );
        $turnState['enemy_actions_remaining'] = self::integer(
            $encounter,
            'enemy_actions_remaining',
        );

        if (($encounter['status'] ?? null) !== 'active') {
            return ['encounter' => $encounter, 'character' => $lockedCharacter];
        }

        if (($encounter['enemy_ai_initialized_timeline_ms'] ?? null) === null) {
            $encounter['enemy_ai_initialized_timeline_ms'] = $startTimeline;
            $encounter['next_enemy_decision_timeline_ms'] = $startTimeline;
        }

        $statuses = new CombatStatusEffects($this->repository);
        $cursorMs = $startTimeline;
        $enemyDecisionSuppressed = false;
        while (true) {
            $encounter['timeline_elapsed_ms'] = $cursorMs;
            $dueActions = $this->duePendingActionsAt(
                self::positiveInteger($encounter, 'id'),
                $cursorMs,
            );
            if (
                ($encounter['status'] ?? null) === 'active' &&
                self::integer($lockedCharacter, 'current_hp') === 0
            ) {
                [$encounter, $lockedCharacter] = $this->transitionToDefeat(
                    $encounter,
                    $lockedCharacter,
                    $cursorMs,
                    $serverNow,
                );
            } elseif (
                ($encounter['status'] ?? null) === 'active' &&
                self::integer($encounter, 'enemy_current_hp') === 0
            ) {
                [$encounter, $lockedCharacter] = $this->transitionToVictory(
                    $encounter,
                    $lockedCharacter,
                    $cursorMs,
                    $serverNow,
                );
            }
            if (($encounter['status'] ?? null) === 'active') {
                $encounter = $statuses->processAt($encounter,
                    CombatEnemyResolver::resolve($encounter), $cursorMs);
                if (self::integer($encounter, 'enemy_current_hp') === 0) {
                    [$encounter, $lockedCharacter] = $this->transitionToVictory(
                        $encounter, $lockedCharacter, $cursorMs, $serverNow,
                    );
                }
            }
            foreach ($dueActions as $action) {
                if (($encounter['status'] ?? null) !== 'active') {
                    break;
                }
                $resolved = $this->actionResolver->resolvePending(
                    $encounter,
                    $lockedCharacter,
                    $action,
                );
                $encounter = $resolved['encounter'];
                $lockedCharacter = $resolved['character'];
                if (
                    ($encounter['status'] ?? null) === 'active' &&
                    self::integer($lockedCharacter, 'current_hp') === 0
                ) {
                    [$encounter, $lockedCharacter] = $this->transitionToDefeat(
                        $encounter,
                        $lockedCharacter,
                        $cursorMs,
                        $serverNow,
                    );
                    break;
                }
                if (
                    ($encounter['status'] ?? null) === 'active' &&
                    self::integer($encounter, 'enemy_current_hp') === 0
                ) {
                    [$encounter, $lockedCharacter] = $this->transitionToVictory(
                        $encounter,
                        $lockedCharacter,
                        $cursorMs,
                        $serverNow,
                    );
                    break;
                }
            }

            if (($encounter['status'] ?? null) !== 'active') {
                $targetTimeline = $cursorMs;
                break;
            }

            $turnState = $this->turnEngine->synchronizeTurn(
                $turnState,
                $cursorMs,
                $playerActionAllowance,
                $enemyActionAllowance,
            );
            self::copyTurnState($turnState, $encounter);

            if (
                !$enemyDecisionSuppressed &&
                self::integer($encounter, 'next_enemy_decision_timeline_ms') <= $cursorMs
            ) {
                $decisionResult = $this->processEnemyDecisionAtCursor(
                    $encounter,
                    $lockedCharacter,
                    $turnState,
                    $cursorMs,
                );
                $encounter = $decisionResult['encounter'];
                $turnState = $decisionResult['turn_state'];
                $enemyDecisionSuppressed =
                    (bool) $decisionResult['suppress_enemy_decisions'];
            }
            self::copyTurnState($turnState, $encounter);

            if ($cursorMs === $targetTimeline) {
                break;
            }

            $candidates = $this->strictlyFutureCandidates(
                $encounter,
                $turnState,
                $enemyDecisionSuppressed,
                $cursorMs,
                $targetTimeline,
            );
            if ($candidates === []) {
                throw new DomainException('Combat synchronization has no future cursor.');
            }
            $cursorMs = min($candidates);
        }

        $encounter['timeline_elapsed_ms'] = $targetTimeline;
        $encounter['next_enemy_decision_timeline_ms'] = max(
            self::integer($encounter, 'next_enemy_decision_timeline_ms'),
            self::integer($encounter, 'turn_started_timeline_ms'),
        );

        return ['encounter' => $encounter, 'character' => $lockedCharacter];
    }

    private function transitionToDefeat(
        array $encounter,
        array $lockedCharacter,
        int $timelineMs,
        DateTimeImmutable $serverNow,
    ): array {
        $encounterId = self::positiveInteger($encounter, 'id');
        $characterId = self::positiveInteger($lockedCharacter, 'id');
        $userId = self::positiveInteger($lockedCharacter, 'user_id');
        $killerEnemyKey = (string) ($encounter['enemy_key'] ?? '');
        $processedAt = $serverNow->format('Y-m-d H:i:s.u');

        if (!$this->repository->markLockedCharacterDead($userId, $characterId, $processedAt)) {
            throw new RuntimeException('Champion death changed concurrently. Please retry.');
        }
        if (!$this->repository->transitionLockedEncounterToDefeat(
            $encounterId,
            $killerEnemyKey,
            $processedAt,
        )) {
            throw new RuntimeException('Combat defeat changed concurrently. Please retry.');
        }

        $this->repository->cancelLockedPendingActionsForEncounter($encounterId, $timelineMs);
        $enemy = CombatEnemyResolver::resolve($encounter);
        $enemyName = is_array($enemy) ? (string) ($enemy['name'] ?? 'The enemy') : 'The enemy';
        $this->repository->appendEvent(
            $encounterId,
            'champion_defeated',
            $enemyName . ' has slain the Champion.',
            'dead',
        );

        $encounter['status'] = 'defeated';
        $encounter['active_slot'] = null;
        $encounter['timeline_elapsed_ms'] = $timelineMs;
        $encounter['death_processed_at'] = $processedAt;
        $encounter['killer_enemy_key'] = $killerEnemyKey;
        $lockedCharacter['current_hp'] = 0;
        $lockedCharacter['life_state'] = 'dead';
        $lockedCharacter['died_at'] = $processedAt;

        return [$encounter, $lockedCharacter];
    }

    private function transitionToVictory(
        array $encounter,
        array $lockedCharacter,
        int $timelineMs,
        DateTimeImmutable $serverNow,
    ): array {
        $encounterId = self::positiveInteger($encounter, 'id');
        $issuedAt = $serverNow->format('Y-m-d H:i:s.u');
        $experience = self::integer($encounter, 'reward_experience');
        $progression = CharacterProgression::victoryReward($lockedCharacter, $experience);
        if (!$this->repository->transitionLockedEncounterToVictory($encounterId, $issuedAt, $progression)) {
            throw new RuntimeException('Combat victory changed concurrently. Please retry.');
        }

        $gold = self::integer($encounter, 'reward_gold');
        $userId = self::positiveInteger($lockedCharacter, 'user_id');
        $characterId = self::positiveInteger($lockedCharacter, 'id');
        if (!$this->repository->addLockedCharacterVictoryRewards(
            $userId,
            $characterId,
            $gold,
            $experience,
            $progression,
        )) {
            throw new RuntimeException('Champion rewards changed concurrently. Please retry.');
        }

        if ($this->itemDropService !== null) {
            $this->itemDropService->generateForVictory($encounter, $issuedAt);
        }

        $this->repository->cancelLockedPendingActionsForEncounter($encounterId, $timelineMs);
        $this->repository->appendEvent(
            $encounterId,
            'victory_rewards',
            sprintf('Victory! You receive %d Gold and %d EXP.', $gold, $experience),
            'dead',
        );

        if ($progression['new_level'] > $progression['old_level']) {
            $this->repository->appendEvent(
                $encounterId,
                'level_up',
                sprintf('Level Up! %d → %d.', $progression['old_level'], $progression['new_level']),
                'level_up',
            );
        }

        $encounter['reward_progression'] = json_encode($progression, JSON_THROW_ON_ERROR);
        $encounter['status'] = 'victory_loot';
        $encounter['enemy_current_hp'] = 0;
        $encounter['timeline_elapsed_ms'] = $timelineMs;
        $encounter['rewards_issued_at'] = $issuedAt;
        $lockedCharacter['gold'] = self::integer($lockedCharacter, 'gold') + $gold;
        $lockedCharacter['experience'] = $progression['total_xp_after'];
        $lockedCharacter['level'] = $progression['new_level'];

        return [$encounter, $lockedCharacter];
    }

    private function duePendingActionsAt(int $encounterId, int $cursorMs): array
    {
        return array_values(array_filter(
            $this->repository->lockPendingActionsForEncounter($encounterId),
            static fn (array $action): bool =>
                self::integer($action, 'resolves_timeline_ms') === $cursorMs,
        ));
    }

    private function strictlyFutureCandidates(
        array $encounter,
        array $turnState,
        bool $enemyDecisionSuppressed,
        int $cursorMs,
        int $targetTimelineMs,
    ): array {
        $candidates = [];
        if ($targetTimelineMs > $cursorMs) {
            $candidates[] = $targetTimelineMs;
        }

        $turnEnd = self::integer($turnState, 'turn_ends_timeline_ms');
        if ($turnEnd > $cursorMs && $turnEnd <= $targetTimelineMs) {
            $candidates[] = $turnEnd;
        }

        foreach ($this->repository->lockPendingActionsForEncounter(
            self::positiveInteger($encounter, 'id'),
        ) as $action) {
            $resolvesAt = self::integer($action, 'resolves_timeline_ms');
            if ($resolvesAt > $cursorMs && $resolvesAt <= $targetTimelineMs) {
                $candidates[] = $resolvesAt;
                break;
            }
        }

        $statusDue = (new CombatStatusEffects($this->repository))->nextDue(self::positiveInteger($encounter, 'id'));
        if ($statusDue !== null && $statusDue > $cursorMs && $statusDue <= $targetTimelineMs) {
            $candidates[] = $statusDue;
        }

        if (!$enemyDecisionSuppressed) {
            $nextEnemyDecision = self::integer(
                $encounter,
                'next_enemy_decision_timeline_ms',
            );
            if ($nextEnemyDecision > $cursorMs && $nextEnemyDecision <= $targetTimelineMs) {
                $candidates[] = $nextEnemyDecision;
            }
        }

        return $candidates;
    }

    private function processEnemyDecisionAtCursor(
        array $encounter,
        array $lockedCharacter,
        array $turnState,
        int $cursorMs,
    ): array {
        $encounterId = self::positiveInteger($encounter, 'id');
        $enemyDefinition = CombatEnemyResolver::resolve($encounter);
        if ($enemyDefinition === null) {
            throw new DomainException('Combat enemy definition is unavailable.');
        }

        // Feed the same frozen duration to policy fit checks and persistence.
        // Pending actions and base cooldowns are deliberately untouched.
        $freeze = (new CombatStatusEffects($this->repository))->potency($encounterId, 'freeze', $cursorMs);
        foreach ($enemyDefinition['actions'] as &$enemyAction) {
            $baseMs = (int) round($enemyAction['duration_seconds'] * 1000);
            $enemyAction['duration_seconds'] = round($baseMs * (1 + min(50, $freeze) / 100)) / 1000;
        }
        unset($enemyAction);
        $history = $this->repository->lockActionsForEncounter($encounterId);
        $decision = $this->caveBrutePolicy->decide(
            $encounter,
            self::integer($lockedCharacter, 'current_hp'),
            $enemyDefinition,
            $history,
            $turnState,
            $cursorMs,
        );

        return match ($decision['decision'] ?? null) {
            'start' => $this->startEnemyActionAtCursor(
                $encounter,
                $turnState,
                $enemyDefinition,
                (string) ($decision['definition_key'] ?? ''),
                $cursorMs,
            ),
            'wait' => $this->waitForEnemyDecision(
                $encounter,
                $turnState,
                self::integer($decision, 'next_timeline_ms'),
                $cursorMs,
            ),
            'stop' => [
                'encounter' => $encounter,
                'turn_state' => $turnState,
                'started_action' => null,
                'suppress_enemy_decisions' => true,
            ],
            default => throw new DomainException('Enemy decision is invalid.'),
        };
    }

    private function startEnemyActionAtCursor(
        array $encounter,
        array $turnState,
        array $enemyDefinition,
        string $definitionKey,
        int $cursorMs,
    ): array {
        $definition = $enemyDefinition['actions'][$definitionKey] ?? null;
        if (!is_array($definition)) {
            throw new DomainException('Enemy action definition is unavailable.');
        }

        $durationSeconds = $definition['duration_seconds'] ?? null;
        $serverOnly = $definition['server_only'] ?? null;
        if (
            (!is_int($durationSeconds) && !is_float($durationSeconds)) ||
            !is_array($serverOnly) ||
            (!is_int($serverOnly['cooldown_seconds'] ?? null) &&
                !is_float($serverOnly['cooldown_seconds'] ?? null)) ||
            !is_int($serverOnly['prototype_damage'] ?? null) ||
            !is_string($definition['damage_type'] ?? null) ||
            !is_string($definition['kind'] ?? null)
        ) {
            throw new DomainException('Enemy action definition is invalid.');
        }

        $durationMs = (int) round($durationSeconds * 1000);
        $cooldownMs = (int) round($serverOnly['cooldown_seconds'] * 1000);
        if (!$this->turnEngine->canStartAction(
            $turnState,
            'enemy',
            $cursorMs,
            $durationMs,
        )) {
            throw new DomainException('Enemy combat action cannot start.');
        }
        if ($cooldownMs <= 0) {
            throw new DomainException('Enemy action cooldown is invalid.');
        }

        $turnState = $this->turnEngine->consumeAction(
            $turnState,
            'enemy',
            $cursorMs,
            $durationMs,
        );
        $blockPrompt = $this->blockPromptForEnemyAction($cursorMs + $durationMs);
        $action = $this->repository->createAction(
            self::positiveInteger($encounter, 'id'),
            [
                'actor' => 'enemy',
                'action_kind' => (string) ($definition['kind'] ?? ''),
                'definition_key' => $definitionKey,
                'request_token' => null,
                'active_slot' => 1,
                'state' => 'pending',
                'started_timeline_ms' => $cursorMs,
                'resolves_timeline_ms' => $cursorMs + $durationMs,
                'cooldown_ready_timeline_ms' => $cursorMs + $cooldownMs,
                'snapshot_weapon_key' => null,
                'snapshot_damage_type' => $definition['damage_type'],
                'snapshot_base_damage' => $serverOnly['prototype_damage'],
                'snapshot_accuracy' => null,
                'snapshot_critical_chance' => null,
                'snapshot_critical_damage' => null,
                'block_token' => $blockPrompt['block_token'],
                'block_expires_timeline_ms' => $blockPrompt['block_expires_timeline_ms'],
                'block_attempted_timeline_ms' => null,
                'block_prompt_x' => $blockPrompt['block_prompt_x'],
                'block_prompt_y' => $blockPrompt['block_prompt_y'],
            ],
        );

        $encounter['enemy_actions_remaining'] = $turnState['enemy_actions_remaining'];
        $encounter['next_enemy_decision_timeline_ms'] =
            self::integer($action, 'resolves_timeline_ms');

        return [
            'encounter' => $encounter,
            'turn_state' => $turnState,
            'started_action' => $action,
            'suppress_enemy_decisions' => false,
        ];
    }

    private function blockPromptForEnemyAction(
        int $resolvesTimelineMs,
    ): array {
        if ($this->randomSource === null) {
            return [
                'block_token' => null,
                'block_expires_timeline_ms' => null,
                'block_prompt_x' => null,
                'block_prompt_y' => null,
            ];
        }

        $block = $this->definitions?->playerReaction('basic_block');
        $bounds = is_array($block) ? ($block['prompt_safe_bounds'] ?? null) : null;
        if (!is_array($bounds)) {
            throw new DomainException('Player Block reaction prompt definition is unavailable.');
        }

        return [
            'block_token' => $this->randomSource->token(32),
            'block_expires_timeline_ms' => $resolvesTimelineMs,
            'block_prompt_x' => $this->randomSource->integer(
                self::integer($bounds, 'x_min_thousandths'),
                self::integer($bounds, 'x_max_thousandths'),
            ) / 1000,
            'block_prompt_y' => $this->randomSource->integer(
                self::integer($bounds, 'y_min_thousandths'),
                self::integer($bounds, 'y_max_thousandths'),
            ) / 1000,
        ];
    }

    private function waitForEnemyDecision(
        array $encounter,
        array $turnState,
        int $nextTimelineMs,
        int $cursorMs,
    ): array {
        if ($nextTimelineMs <= $cursorMs) {
            throw new DomainException('Enemy wait position must be in the future.');
        }
        $encounter['next_enemy_decision_timeline_ms'] = $nextTimelineMs;

        return [
            'encounter' => $encounter,
            'turn_state' => $turnState,
            'started_action' => null,
            'suppress_enemy_decisions' => false,
        ];
    }

    private static function epochMilliseconds(DateTimeImmutable $time): int
    {
        return ((int) $time->format('U') * 1000) + intdiv((int) $time->format('u'), 1000);
    }

    private static function integer(array $values, string $key): int
    {
        $value = $values[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A\d+\z/D', $value) === 1) {
            return (int) $value;
        }

        throw new InvalidArgumentException('Invalid combat integer: ' . $key);
    }

    private static function positiveInteger(array $values, string $key): int
    {
        $value = self::integer($values, $key);
        if ($value <= 0) {
            throw new InvalidArgumentException('Invalid positive combat integer: ' . $key);
        }

        return $value;
    }

    private static function copyTurnState(array $turnState, array &$encounter): void
    {
        foreach ([
            'turn_number',
            'turn_started_timeline_ms',
            'player_actions_remaining',
            'enemy_actions_remaining',
        ] as $key) {
            $encounter[$key] = $turnState[$key];
        }
    }

    private static function utcTimestamp(array $values, string $key): DateTimeImmutable
    {
        $value = $values[$key] ?? null;
        if (!is_string($value)) {
            throw new InvalidArgumentException('Invalid combat timestamp: ' . $key);
        }

        $timestamp = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s.u',
            $value,
            new DateTimeZone('UTC'),
        );
        if ($timestamp === false || $timestamp->format('Y-m-d H:i:s.u') !== $value) {
            throw new InvalidArgumentException('Invalid combat timestamp: ' . $key);
        }

        return $timestamp;
    }
}
