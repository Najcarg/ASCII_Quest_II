<?php
declare(strict_types=1);
// Synthetic persisted enemy, real game template, no database/bootstrap access.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
foreach (['CharacterStatsTest.php','CombatRepositoryTest.php','CombatServiceTest.php','CombatTask6Test.php','CombatTask7Test.php','CharacterProgressionTest.php','SkillCombatTest.php'] as $file) {
    require __DIR__.'/../'.$file;
}
[$pdo,$clock,$combat] = task34bCombat('warrior', false);
$config = require __DIR__.'/../../ascii-quest/config/combat.php';
$config['prototype_balance']['enemies']['cave_brute']['name'] = '<Old & Brute><img src=x>';
$pdo->encounters[91]['enemy_snapshot'] = CombatEnemyResolver::create(
    $config['prototype_balance']['enemies']['cave_brute'], $config['prototype_encounters']['deep_cave_01_cave_brute']);
$pdo->encounters[91]['enemy_current_hp'] = 0;
$task34bCombatState = $combat->state(7,42);
$task34bState = $task34bCombatState['skill_state'];
$task34bExperience = 1600;
$argv[] = '--combat';
require __DIR__.'/task33_game.php';
