<?php
declare(strict_types=1);
require_once __DIR__ . '/CombatEnemyResolver.php';

final class CombatDefinitionRegistry
{
    private float $turnDurationSeconds;
    private float $maxDisconnectedCatchupSeconds;

    /** @var array<string, array<string, mixed>> */
    private array $encounters;

    /** @var array<string, array<string, mixed>> */
    private array $enemies;

    /** @var array<string, array<string, mixed>> */
    private array $playerActions;

    /** @var array<string, array<string, mixed>> */
    private array $playerEffects;

    /** @var array<string, array<string, mixed>> */
    private array $potions;

    /** @var array<string, array<string, mixed>> */
    private array $playerReactions;
    private array $itemDrops;

    public function __construct(array $config)
    {
        if (($config['foundation_only'] ?? null) !== true) {
            throw new RuntimeException('Combat configuration must be marked foundation-only.');
        }

        $this->turnDurationSeconds = self::positiveNumber(
            $config,
            'turn_duration_seconds',
        );
        $this->maxDisconnectedCatchupSeconds = self::positiveNumber(
            $config,
            'max_disconnected_catchup_seconds',
        );
        $itemDrops = self::requiredArray($config, 'item_drops');
        self::positiveInteger($itemDrops, 'reward_slots');
        $baseChance = $itemDrops['base_drop_chance_bp'] ?? null;
        if (!is_int($baseChance) || $baseChance < 0 || $baseChance > 10000) {
            throw new RuntimeException('Item drop chance must use bounded basis points.');
        }
        $weights = self::requiredArray($itemDrops, 'rarity_weights');
        if (array_keys($weights) !== ['normal', 'magic', 'rare']) {
            throw new RuntimeException('Item rarity weights are invalid.');
        }
        foreach ($weights as $weight) {
            if (!is_int($weight) || $weight < 0) {
                throw new RuntimeException('Item rarity weights must be non-negative integers.');
            }
        }
        $this->itemDrops = $itemDrops;

        $prototypeBalance = self::requiredArray($config, 'prototype_balance');
        $this->playerActions = self::validatePlayerActions(
            self::requiredArray($prototypeBalance, 'player_actions'),
        );
        $this->playerEffects = self::playerEffects($this->playerActions);
        $this->potions = self::validatePotions(
            self::requiredArray($prototypeBalance, 'potions'),
        );
        $this->playerReactions = self::validatePlayerReactions(
            self::requiredArray($prototypeBalance, 'player_reactions'),
        );
        $this->enemies = self::validateEnemies(
            self::requiredArray($prototypeBalance, 'enemies'),
        );
        $this->encounters = self::validateEncounters(
            self::requiredArray($config, 'prototype_encounters'),
            $this->enemies,
        );
    }

    public static function withSkillCatalogue(SkillCatalogue $catalogue): self
    {
        $config = require __DIR__ . '/../config/combat.php';
        foreach ($catalogue->actions() as $key => $action) { $config['prototype_balance']['player_actions'][$key] = $action; }
        return new self($config);
    }

    public static function fromDefaultConfig(): self
    {
        return new self(require __DIR__ . '/../config/combat.php');
    }

    public function turnDurationSeconds(): float
    {
        return $this->turnDurationSeconds;
    }

    public function maxDisconnectedCatchupSeconds(): float
    {
        return $this->maxDisconnectedCatchupSeconds;
    }

    public function enemy(string $key): ?array
    {
        return $this->enemies[$key] ?? null;
    }

    public function playerAction(string $key): ?array
    {
        return $this->playerActions[$key] ?? null;
    }

    public function playerActions(): array
    {
        return array_values($this->playerActions);
    }

    public function playerEffect(string $key): ?array
    {
        return $this->playerEffects[$key] ?? null;
    }

    public function potion(string $key): ?array
    {
        return $this->potions[$key] ?? null;
    }

    public function playerReaction(string $key): ?array
    {
        return $this->playerReactions[$key] ?? null;
    }

    public function encounter(string $id): ?array
    {
        return $this->encounters[$id] ?? null;
    }

    public function encounters(): array
    {
        return array_values($this->encounters);
    }

    public function itemDropConfiguration(): array
    {
        return $this->itemDrops;
    }

    private static function validatePlayerActions(array $actions): array
    {
        if ($actions === []) {
            throw new RuntimeException('At least one prototype player action is required.');
        }

        foreach ($actions as $key => $action) {
            self::assertDefinitionIdentity($key, $action, 'player action');
            self::assertNonEmptyString($action, 'name', 'Player action');
            self::assertNonEmptyString($action, 'kind', 'Player action');
            if (!in_array($action['kind'], ['weapon', 'skill'], true)) {
                throw new RuntimeException('Player action kind is invalid.');
            }
            self::assertNonEmptyString($action, 'damage_type', 'Player action');
            self::positiveNumber($action, 'duration_seconds');
            self::positiveNumber($action, 'cooldown_seconds');
            self::positiveInteger($action, 'prototype_damage');

            if (array_key_exists('effect', $action)) {
                $effect = self::requiredArray($action, 'effect');
                self::assertCanonicalIdentifier(
                    $effect['key'] ?? null,
                    'Player action effect',
                );
                self::assertNonEmptyString($effect, 'name', 'Player action effect');
                self::positiveNumber($effect, 'duration_seconds');
            }
            if (($action['kind'] ?? null) === 'skill') {
                self::assertCanonicalIdentifier($action['slot'] ?? null, 'Player skill slot');
                // Canonical learned skills may be direct damage only. Legacy
                // Flame Strike retains its original optional cosmetic effect.
            }
        }

        return $actions;
    }

    private static function playerEffects(array $actions): array
    {
        $effects = [];
        foreach ($actions as $action) {
            $effect = $action['effect'] ?? null;
            if (!is_array($effect)) {
                continue;
            }
            $key = (string) $effect['key'];
            if (isset($effects[$key])) {
                throw new RuntimeException('Player effect identifiers must be unique.');
            }
            $effects[$key] = $effect;
        }

        return $effects;
    }

    private static function validatePotions(array $potions): array
    {
        if ($potions === []) {
            throw new RuntimeException('At least one prototype potion is required.');
        }

        foreach ($potions as $key => $potion) {
            self::assertDefinitionIdentity($key, $potion, 'potion');
            self::assertNonEmptyString($potion, 'name', 'Potion');
            self::positiveInteger($potion, 'charges');
            self::positiveInteger($potion, 'prototype_healing');
        }

        return $potions;
    }

    private static function validatePlayerReactions(array $reactions): array
    {
        if (count($reactions) !== 1 || !array_key_exists('basic_block', $reactions)) {
            throw new RuntimeException('Combat foundation requires the Basic Block player reaction.');
        }

        foreach ($reactions as $key => $reaction) {
            self::assertDefinitionIdentity($key, $reaction, 'player reaction');
            self::assertNonEmptyString($reaction, 'name', 'Player reaction');
            $promptBounds = self::requiredArray($reaction, 'prompt_safe_bounds');
            self::normalizedBounds($promptBounds, 'x');
            self::normalizedBounds($promptBounds, 'y');
            $serverOnly = self::requiredArray($reaction, 'server_only');
            self::percentage($serverOnly, 'prototype_chance_percent');
            self::percentage($serverOnly, 'prototype_reduction_percent');
        }

        return $reactions;
    }

    private static function validateEnemies(array $enemies): array
    {
        if ($enemies === []) {
            throw new RuntimeException('At least one prototype enemy is required.');
        }

        foreach ($enemies as $key => $enemy) {
            self::assertDefinitionIdentity($key, $enemy, 'enemy');
            self::assertNonEmptyString($enemy, 'name', 'Enemy');
            self::assertNonEmptyString($enemy, 'glyph', 'Enemy');
            self::positiveInteger($enemy, 'maximum_hp');
            self::positiveInteger($enemy, 'action');

            $actions = self::requiredArray($enemy, 'actions');
            if ($key === 'cave_brute') {
                if (
                    count($actions) !== 2 ||
                    !array_key_exists('smash', $actions) ||
                    !array_key_exists('fire_slam', $actions)
                ) {
                    throw new RuntimeException(
                        'Cave Brute requires exactly Smash and Fire Slam.',
                    );
                }
                if (($actions['smash']['kind'] ?? null) !== 'attack') {
                    throw new RuntimeException('Cave Brute Smash must be an attack.');
                }
                if (($actions['fire_slam']['kind'] ?? null) !== 'skill') {
                    throw new RuntimeException('Cave Brute Fire Slam must be a skill.');
                }
            }

            foreach ($actions as $actionKey => $action) {
                self::assertDefinitionIdentity($actionKey, $action, 'enemy action');
                self::assertNonEmptyString($action, 'name', 'Enemy action');
                self::assertNonEmptyString($action, 'kind', 'Enemy action');
                self::assertNonEmptyString($action, 'damage_type', 'Enemy action');
                self::positiveNumber($action, 'duration_seconds');
                if (array_key_exists('cooldown_seconds', $action)) {
                    throw new RuntimeException('Enemy cooldowns must remain server-only.');
                }

                $serverOnly = self::requiredArray($action, 'server_only');
                self::positiveNumber($serverOnly, 'cooldown_seconds');
                self::positiveInteger($serverOnly, 'prototype_damage');
            }

            $block = self::requiredArray($enemy, 'block');
            self::assertCanonicalIdentifier($block['key'] ?? null, 'Enemy Block');
            self::assertNonEmptyString($block, 'name', 'Enemy Block');
            $blockServerOnly = self::requiredArray($block, 'server_only');
            self::percentage($blockServerOnly, 'prototype_chance_percent');
            self::percentage($blockServerOnly, 'prototype_reduction_percent');

            $serverOnly = self::requiredArray($enemy, 'server_only');
            $resistances = self::requiredArray($serverOnly, 'resistances');
            foreach (['fire', 'lightning', 'cold', 'poison'] as $type) {
                $value = $resistances[$type] ?? null;
                if (!is_int($value) || $value < 0 || $value > 100) {
                    throw new RuntimeException('Enemy elemental resistance must be an integer between 0 and 100.');
                }
            }
            self::positiveInteger($serverOnly, 'prototype_gold_reward');
            self::positiveInteger($serverOnly, 'prototype_raw_exp_reward');
        }

        return $enemies;
    }

    private static function validateEncounters(array $encounters, array $enemies): array
    {
        if (count($encounters) !== 1) {
            throw new RuntimeException('Combat foundation requires exactly one prototype encounter.');
        }

        foreach ($encounters as $id => $encounter) {
            self::assertDefinitionIdentity($id, $encounter, 'encounter');
            self::assertCanonicalIdentifier($encounter['map_key'] ?? null, 'Encounter map');
            self::assertCanonicalIdentifier($encounter['enemy_key'] ?? null, 'Encounter enemy');
            if (!isset($enemies[$encounter['enemy_key']])) {
                throw new RuntimeException('Encounter enemy definition is unavailable.');
            }
            if (
                !is_string($encounter['map_file'] ?? null) ||
                basename($encounter['map_file']) !== $encounter['map_file'] ||
                !str_ends_with($encounter['map_file'], '.json')
            ) {
                throw new RuntimeException('Encounter map file is invalid.');
            }
            foreach (['x', 'y'] as $coordinate) {
                if (!is_int($encounter[$coordinate] ?? null) || $encounter[$coordinate] < 0) {
                    throw new RuntimeException('Encounter coordinates must be non-negative integers.');
                }
            }
            self::assertNonEmptyString($encounter, 'glyph', 'Encounter');
            if (($encounter['stationary'] ?? null) !== true) {
                throw new RuntimeException('Prototype encounter must be stationary.');
            }
            if (($encounter['fighting_range'] ?? null) !== 1) {
                throw new RuntimeException('Prototype encounter fighting range must be one.');
            }
            if (($encounter['range_shape'] ?? null) !== 'orthogonal') {
                throw new RuntimeException('Prototype encounter range must be orthogonal.');
            }
            self::positiveInteger($encounter, 'loot_source_level');
            CombatEnemyResolver::create($enemies[$encounter['enemy_key']], $encounter);
        }

        return $encounters;
    }

    private static function assertDefinitionIdentity(
        mixed $index,
        mixed $definition,
        string $label,
    ): void {
        self::assertCanonicalIdentifier($index, ucfirst($label));
        if (!is_array($definition) || ($definition['key'] ?? $definition['id'] ?? null) !== $index) {
            throw new RuntimeException(ucfirst($label) . ' key must match its index.');
        }
    }

    private static function assertCanonicalIdentifier(mixed $value, string $label): void
    {
        if (
            !is_string($value) ||
            preg_match('/\A[a-z0-9][a-z0-9_-]{0,63}\z/D', $value) !== 1
        ) {
            throw new RuntimeException($label . ' identifier is invalid.');
        }
    }

    private static function assertNonEmptyString(
        array $definition,
        string $key,
        string $label,
    ): void {
        if (!is_string($definition[$key] ?? null) || trim($definition[$key]) === '') {
            throw new RuntimeException($label . ' ' . $key . ' is invalid.');
        }
    }

    private static function positiveNumber(array $definition, string $key): float
    {
        $value = $definition[$key] ?? null;
        if (!is_int($value) && !is_float($value)) {
            throw new RuntimeException("Combat {$key} must be numeric.");
        }

        $number = (float) $value;
        if (!is_finite($number) || $number <= 0) {
            throw new RuntimeException("Combat {$key} must be positive.");
        }

        return $number;
    }

    private static function positiveInteger(array $definition, string $key): int
    {
        $value = $definition[$key] ?? null;
        if (!is_int($value) || $value <= 0) {
            throw new RuntimeException("Combat {$key} must be a positive integer.");
        }

        return $value;
    }

    private static function percentage(array $definition, string $key): int
    {
        $value = self::positiveInteger($definition, $key);
        if ($value > 100) {
            throw new RuntimeException("Combat {$key} cannot exceed 100.");
        }

        return $value;
    }

    private static function normalizedBounds(array $bounds, string $axis): void
    {
        $minimumKey = $axis . '_min_thousandths';
        $maximumKey = $axis . '_max_thousandths';
        $minimum = $bounds[$minimumKey] ?? null;
        $maximum = $bounds[$maximumKey] ?? null;
        if (
            !is_int($minimum) ||
            !is_int($maximum) ||
            $minimum < 0 ||
            $maximum > 1000 ||
            $minimum >= $maximum
        ) {
            throw new RuntimeException('Combat Block prompt bounds are invalid.');
        }
    }

    private static function requiredArray(array $definition, string $key): array
    {
        $value = $definition[$key] ?? null;
        if (!is_array($value)) {
            throw new RuntimeException("Combat {$key} definition is invalid.");
        }

        return $value;
    }
}
