<?php
declare(strict_types=1);

/** The sole decoding boundary for persisted fight enemies. Never reads the catalogue. */
final class CombatEnemyResolver
{
    public const FAMILIES = ['Undead', 'Beasts', 'Humanoids', 'Demons', 'Elementals', 'Constructs'];
    public const RARITIES = ['Normal', 'Magic', 'Rare', 'Elite', 'Boss'];

    public static function create(array $enemy, array $source): string
    {
        $payload = [
            'version' => 1,
            'source' => array_intersect_key($source, array_flip(['id', 'map_key', 'map_file', 'x', 'y', 'depth'])),
            'level' => $enemy['level'] ?? null,
            'family' => $enemy['family'] ?? null,
            'rarity' => $enemy['rarity'] ?? null,
            'affixes' => [],
            'policy' => 'cave_brute_v1',
            'enemy' => array_intersect_key($enemy, array_flip(['key', 'name', 'glyph', 'action', 'actions', 'block'])),
            'resistances' => $enemy['server_only']['resistances'] ?? null,
        ];
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        self::resolve(['enemy_key' => $enemy['key'], 'enemy_snapshot' => $json]);
        return $json;
    }

    public static function resolve(array $row): array
    {
        if (!array_key_exists('enemy_snapshot', $row) || ($row['enemy_key'] ?? null) !== 'cave_brute') {
            throw new DomainException('Stored enemy identity or snapshot column is invalid.');
        }
        if ($row['enemy_snapshot'] === null) {
            return self::legacy();
        }
        if (!is_string($row['enemy_snapshot'])) {
            throw new DomainException('Stored enemy snapshot must be JSON text.');
        }
        try {
            $object = json_decode($row['enemy_snapshot'], false, 32, JSON_THROW_ON_ERROR);
            if (!$object instanceof stdClass || !isset($object->affixes) || !is_array($object->affixes)) {
                throw new DomainException('Enemy snapshot must be an object with an affix list.');
            }
            $p = json_decode($row['enemy_snapshot'], true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new DomainException('Malformed enemy snapshot.', 0, $e);
        }
        self::shape($p, ['version', 'source', 'level', 'family', 'rarity', 'affixes', 'policy', 'enemy', 'resistances']);
        if ($p['version'] !== 1 || $p['policy'] !== 'cave_brute_v1' || $p['affixes'] !== [] ||
            !in_array($p['family'], self::FAMILIES, true) || !in_array($p['rarity'], self::RARITIES, true)) {
            throw new DomainException('Unsupported enemy snapshot metadata.');
        }
        self::integer($p['level'], 1, 100);
        self::shape($p['source'], ['id', 'map_key', 'map_file', 'x', 'y', 'depth']);
        foreach (['id', 'map_key'] as $key) {
            if (!is_string($p['source'][$key]) || preg_match('/\A[a-z0-9][a-z0-9_-]{0,63}\z/D', $p['source'][$key]) !== 1) {
                throw new DomainException('Invalid enemy source identity.');
            }
        }
        $file = $p['source']['map_file'];
        if (!is_string($file) || basename($file) !== $file || !str_ends_with($file, '.json')) {
            throw new DomainException('Invalid enemy source map.');
        }
        self::integer($p['source']['depth'], 1, 1000000);
        foreach (['x', 'y'] as $key) { self::integer($p['source'][$key], 0, 1000000); }
        $enemy = $p['enemy'];
        self::shape($enemy, ['key', 'name', 'glyph', 'action', 'actions', 'block']);
        if ($enemy['key'] !== $row['enemy_key']) { throw new DomainException('Enemy snapshot identity mismatch.'); }
        self::text($enemy['name']);
        self::text($enemy['glyph']);
        self::integer($enemy['action'], 1, 100);
        self::shape($enemy['actions'], ['smash', 'fire_slam']);
        foreach (['smash' => ['attack', 'physical'], 'fire_slam' => ['skill', 'fire']] as $key => [$kind, $type]) {
            $a = $enemy['actions'][$key];
            self::shape($a, ['key', 'name', 'kind', 'damage_type', 'duration_seconds', 'server_only']);
            if ($a['key'] !== $key || $a['kind'] !== $kind || $a['damage_type'] !== $type) {
                throw new DomainException('Unsupported enemy action.');
            }
            self::text($a['name']);
            self::seconds($a['duration_seconds']);
            self::shape($a['server_only'], ['cooldown_seconds', 'prototype_damage']);
            self::seconds($a['server_only']['cooldown_seconds']);
            self::integer($a['server_only']['prototype_damage'], 1, 2147483647);
        }
        self::shape($enemy['block'], ['key', 'name', 'server_only']);
        if ($enemy['block']['key'] !== 'basic_block') { throw new DomainException('Unsupported enemy Block.'); }
        self::text($enemy['block']['name']);
        self::shape($enemy['block']['server_only'], ['prototype_chance_percent', 'prototype_reduction_percent']);
        foreach ($enemy['block']['server_only'] as $value) { self::integer($value, 0, 100); }
        self::shape($p['resistances'], ['fire', 'lightning', 'cold', 'poison']);
        foreach ($p['resistances'] as $value) { self::integer($value, 0, 100); }
        $enemy['server_only'] = ['resistances' => $p['resistances']];
        return $enemy;
    }

    /** Accepted pre-snapshot mechanics. Deliberately independent of mutable configuration. */
    private static function legacy(): array
    {
        return [
            'key' => 'cave_brute', 'name' => 'Cave Brute', 'glyph' => 'B', 'action' => 2,
            'actions' => [
                'smash' => ['key' => 'smash', 'name' => 'Smash', 'kind' => 'attack', 'damage_type' => 'physical',
                    'duration_seconds' => 1.5, 'server_only' => ['cooldown_seconds' => 3.0, 'prototype_damage' => 18]],
                'fire_slam' => ['key' => 'fire_slam', 'name' => 'Fire Slam', 'kind' => 'skill', 'damage_type' => 'fire',
                    'duration_seconds' => 2.0, 'server_only' => ['cooldown_seconds' => 6.0, 'prototype_damage' => 24]],
            ],
            'block' => ['key' => 'basic_block', 'name' => 'Basic Block',
                'server_only' => ['prototype_chance_percent' => 20, 'prototype_reduction_percent' => 50]],
            'server_only' => ['resistances' => ['fire' => 0, 'lightning' => 0, 'cold' => 0, 'poison' => 0]],
        ];
    }

    private static function shape(mixed $value, array $keys): void
    {
        if (!is_array($value) || count($value) !== count($keys) || array_diff($keys, array_keys($value)) !== []) {
            throw new DomainException('Invalid enemy snapshot shape.');
        }
    }
    private static function integer(mixed $value, int $min, int $max): void
    {
        if (!is_int($value) || $value < $min || $value > $max) { throw new DomainException('Invalid enemy integer.'); }
    }
    private static function text(mixed $value): void
    {
        if (!is_string($value) || trim($value) === '' || strlen($value) > 255) { throw new DomainException('Invalid enemy display.'); }
    }
    private static function seconds(mixed $value): void
    {
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || $value <= 0 || $value > 3600 || $value * 1000 < 1) {
            throw new DomainException('Invalid enemy timing.');
        }
    }
}
