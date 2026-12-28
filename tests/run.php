<?php
declare(strict_types=1);

$tests = array_merge(
    require __DIR__ . '/CharacterStatsTest.php',
    require __DIR__ . '/CharacterStatAllocatorTest.php',
    require __DIR__ . '/WarpTest.php',
    require __DIR__ . '/CombatDefinitionTest.php',
    require __DIR__ . '/CombatTurnEngineTest.php',
    require __DIR__ . '/CombatMigrationTest.php',
    require __DIR__ . '/CombatMigration004Test.php',
    require __DIR__ . '/ItemInventoryMigrationTest.php',
    require __DIR__ . '/ItemDropMigrationTest.php',
    require __DIR__ . '/EquipmentMigrationTest.php',
    require __DIR__ . '/EquipmentStatTest.php',
    require __DIR__ . '/EquipmentServiceTest.php',
    require __DIR__ . '/StarterEquipmentTest.php',
    require __DIR__ . '/EquipmentCombatIntegrationTest.php',
    require __DIR__ . '/EffectiveWeaponDamageTest.php',
    require __DIR__ . '/StrengthUnarmedDamageTest.php',
    require __DIR__ . '/EquipmentEndpointTest.php',
    require __DIR__ . '/GameRouteTest.php',
    require __DIR__ . '/ItemGeneratorTest.php',
    require __DIR__ . '/ItemDropServiceTest.php',
    require __DIR__ . '/InventoryServiceTest.php',
    require __DIR__ . '/ItemEndpointSecurityTest.php',
    require __DIR__ . '/ItemClaimEndpointTest.php',
    require __DIR__ . '/CombatRepositoryTest.php',
    require __DIR__ . '/CombatServiceTest.php',
    require __DIR__ . '/CombatSecurityTest.php',
    require __DIR__ . '/CombatTask6Test.php',
    require __DIR__ . '/CombatTask7Test.php',
    require __DIR__ . '/CombatTask8Test.php',
    require __DIR__ . '/CombatTask9ATest.php',
    require __DIR__ . '/CombatTask10Test.php',
    require __DIR__ . '/CombatTask12Test.php',
    require __DIR__ . '/CombatTask13Test.php',
    require __DIR__ . '/CombatTask14Test.php',
    require __DIR__ . '/CombatTask25Test.php',
    require __DIR__ . '/CombatTask26Test.php',
    require __DIR__ . '/CombatTask27Test.php',
    require __DIR__ . '/CombatTask28Test.php',
    require __DIR__ . '/CombatTask29Test.php',
    require __DIR__ . '/CombatTask29BehaviorTest.php',
    require __DIR__ . '/CombatTask29EdgeTest.php',
    require __DIR__ . '/CombatTask30Test.php',
    require __DIR__ . '/CombatTask31Test.php',
    require __DIR__ . '/TestEquipmentGrantTest.php',
    require __DIR__ . '/DatabaseBootstrapTest.php',
    require __DIR__ . '/CharacterProgressionTest.php',
    require __DIR__ . '/CharacterProgressionCombatTest.php',
    require __DIR__ . '/CharacterProgressionMigrationTest.php',
    require __DIR__ . '/SkillSystemTest.php',
    require __DIR__ . '/SkillMutationTest.php',
    require __DIR__ . '/SkillCombatTest.php',
    require __DIR__ . '/SkillMigrationTest.php',
    require __DIR__ . '/SkillEndpointTest.php',
    require __DIR__ . '/PassiveSystemTest.php',
    require __DIR__ . '/PassiveStatTest.php',
    require __DIR__ . '/PassiveMigrationTest.php',
    require __DIR__ . '/PassiveRepositoryTest.php',
    require __DIR__ . '/PassiveCombatTest.php',
    require __DIR__ . '/PassiveEndpointTest.php',
    require __DIR__ . '/EnemySnapshotTest.php',
    require __DIR__ . '/EnemySnapshotReviewTest.php',
);

$passed = 0;
$failed = 0;

echo "ASCII Quest Tests\n\n";

foreach ($tests as $name => $test) {
    try {
        $test();
        echo "[PASS] {$name}\n";
        $passed++;
    } catch (Throwable $e) {
        echo "[FAIL] {$name}: {$e->getMessage()}\n";
        $failed++;
    }
}

echo "\n{$passed} passed\n{$failed} failed\n";
exit($failed === 0 ? 0 : 1);
