<?php
declare(strict_types=1);

function enemySnapshotConfig(): array { return require __DIR__ . '/../ascii-quest/config/combat.php'; }
function enemySnapshotJson(?array $config = null): string
{
    $config ??= enemySnapshotConfig();
    return CombatEnemyResolver::create($config['prototype_balance']['enemies']['cave_brute'], $config['prototype_encounters']['deep_cave_01_cave_brute']);
}
function enemySnapshotService(FakeCombatPdo $pdo, Task4MutableCombatClock $clock, array $config): CombatService
{
    $repo = new CombatRepository($pdo);
    $definitions = new CombatDefinitionRegistry($config);
    $equipment = new Task5MutableEquipmentProvider();
    $random = new Task6SequenceRandomSource(array_fill(0, 100, 100));
    $turn = new CombatTurnEngine(10.0);
    $resolver = new CombatActionResolver($repo, $definitions, $equipment, new PrototypeEnemyDefenseResolver($random),
        new PrototypeBlockResolver(new PrototypeChampionDamageResolver(), $random, $definitions->playerReaction('basic_block')));
    $sync = new CombatSynchronizer($clock, $turn, 5.0, null, $repo, $definitions, new CaveBrutePolicy($turn), $resolver, $random);
    return new CombatService($repo, $definitions, $clock, $sync, $equipment);
}
function enemySnapshotStart(FakeCombatPdo $pdo, CombatService $service, array $source = []): array
{
    // Use the service's repository through the same aggregate lock protocol.
    $property = new ReflectionProperty(CombatService::class, 'repository');
    $repo = $property->getValue($service);
    $guard = new CombatAccessGuard($repo);
    try {
        $decision = $guard->beginAtomic(CombatAccessGuard::GAME_LOAD, 7, 42);
        $state = $service->startOrResumeForLockedMovement(7, $decision['character'], $source);
        $guard->commit();
        return $state;
    } catch (Throwable $e) { $guard->rollBack(); throw $e; }
}

$tests = [
    'Enemy snapshots pin legacy mechanics and reject missing storage fields' => function (): void {
        $enemy = CombatEnemyResolver::resolve(task4Encounter(['enemy_snapshot' => null]));
        assertSameValue(24, $enemy['actions']['fire_slam']['server_only']['prototype_damage'], 'Pinned damage');
        assertTask3CombatRejected(fn () => CombatEnemyResolver::resolve(['enemy_key' => 'cave_brute']), 'Missing snapshot column');
        assertTask3CombatRejected(fn () => CombatEnemyResolver::resolve(['enemy_key' => 'unknown', 'enemy_snapshot' => null]), 'Unknown legacy key');
    },
    'Enemy fight creation pending action and placement-independent resume survive catalogue edits' => function (): void {
        $pdo = new FakeCombatPdo();
        $clock = new Task4MutableCombatClock(new DateTimeImmutable('2026-09-01 12:00:00.000000', new DateTimeZone('UTC')));
        $config = enemySnapshotConfig();
        $pdo->characters[42]['current_map_key'] = 'deep_cave_01';
        $service = enemySnapshotService($pdo, $clock, $config);
        $source = $config['prototype_encounters']['deep_cave_01_cave_brute'];
        enemySnapshotStart($pdo, $service, $source);
        $state = $service->state(7, 42);
        $id = array_key_first($pdo->encounters);
        $saved = $pdo->encounters[$id];
        $pending = $pdo->actions;
        $first = array_values($pending)[0];
        assertSameValue([24, 'fire', 2000, 6000], [$first['snapshot_base_damage'], $first['snapshot_damage_type'],
            $first['resolves_timeline_ms']-$first['started_timeline_ms'], $first['cooldown_ready_timeline_ms']-$first['started_timeline_ms']], 'Queued action uses accepted damage/timing');
        assertSameValue('fire_slam', $state['enemy']['active_action']['definition_key'] ?? $state['enemy_action']['definition_key'] ?? array_values($pending)[0]['definition_key'], 'Fire Slam first');
        $changed = $config;
        $changed['prototype_balance']['enemies']['cave_brute']['name'] = '<New & Brute>';
        $changed['prototype_balance']['enemies']['cave_brute']['actions']['fire_slam']['name'] = 'Changed Slam';
        $changed['prototype_balance']['enemies']['cave_brute']['actions']['fire_slam']['duration_seconds'] = 3.0;
        $changed['prototype_balance']['enemies']['cave_brute']['actions']['fire_slam']['server_only']['cooldown_seconds'] = 8.0;
        $changed['prototype_balance']['enemies']['cave_brute']['actions']['fire_slam']['server_only']['prototype_damage'] = 99;
        $changed['prototype_balance']['enemies']['cave_brute']['server_only']['resistances']['fire'] = 75;
        $changed['prototype_balance']['enemies']['cave_brute']['server_only']['prototype_gold_reward'] = 77;
        $changed['prototype_encounters']['deep_cave_01_cave_brute']['map_key'] = 'replacement_map';
        $changed['prototype_encounters']['deep_cave_01_cave_brute']['x'] = 5;
        $service = enemySnapshotService($pdo, $clock, $changed);
        $reloaded = $service->state(7, 42);
        $resumed = enemySnapshotStart($pdo, $service); // No placement or map lookup.
        assertSameValue('Fire Slam', $resumed['enemy']['active_action']['name'], 'Saved active action display');
        assertSameValue(['Cave Brute', 'Cave Brute', $pending, $saved['enemy_snapshot'], 25, 40, 1],
            [$reloaded['enemy']['name'], $resumed['enemy']['name'], $pdo->actions, $pdo->encounters[$id]['enemy_snapshot'],
                $pdo->encounters[$id]['reward_gold'], $pdo->encounters[$id]['reward_experience'], $pdo->encounters[$id]['loot_source_level']], 'Saved fight survives all live edits');
        assertSameValue(0, CombatEnemyResolver::resolve($pdo->encounters[$id])['server_only']['resistances']['fire'], 'Old resistance');
        foreach (['enemy_snapshot','cave_brute_v1','prototype_damage','resistances'] as $hidden) {
            assertSameValue(false, str_contains(json_encode($resumed), $hidden), 'No hidden enemy field '.$hidden);
        }
        // Resolve the original action after the catalogue edit under controlled defence.
        $pdo->characters[42]['toughness']=0;
        $pdo->characters[42]['fire_resistance']=0;
        $hp=(int)$pdo->characters[42]['current_hp'];
        $clock->set($clock->now()->modify('+2 seconds'));
        $service->state(7,42);
        assertSameValue('resolved',$pdo->actions[$first['id']]['state'],'Original Fire Slam resolves at2000');
        assertSameValue(24,$pdo->actions[$first['id']]['resolved_damage'],'Original base damage with controlled defence');
        assertSameValue($hp-24,(int)$pdo->characters[42]['current_hp'],'Damage applied once');
        $service->state(7,42);
        assertSameValue($hp-24,(int)$pdo->characters[42]['current_hp'],'No second resolution');
        $second=end($pdo->actions);
        assertSameValue(['smash',18,1500,3000],[$second['definition_key'],$second['snapshot_base_damage'],$second['resolves_timeline_ms']-$second['started_timeline_ms'],$second['cooldown_ready_timeline_ms']-$second['started_timeline_ms']],'Subsequent old decision');
        // Finish and close the old fight before creating the next one.
        $pdo->encounters[$id]['enemy_current_hp'] = 0;
        $service->state(7, 42);
        $service->closeVictory(7, 42);
        $pdo->characters[42]['current_map_key'] = 'replacement_map';
        $next = enemySnapshotStart($pdo, $service, $changed['prototype_encounters']['deep_cave_01_cave_brute']);
        assertSameValue('<New & Brute>', $next['enemy']['name'], 'New fight uses new template');
        $service->state(7,42);
        $newAction=end($pdo->actions);
        assertSameValue(['fire_slam',99,3000,8000],[$newAction['definition_key'],$newAction['snapshot_base_damage'],$newAction['resolves_timeline_ms']-$newAction['started_timeline_ms'],$newAction['cooldown_ready_timeline_ms']-$newAction['started_timeline_ms']],'New Fire Slam uses edited rules');
        $new = end($pdo->encounters);
        assertSameValue([75, 77], [CombatEnemyResolver::resolve($new)['server_only']['resistances']['fire'], $new['reward_gold']], 'New mechanics/rewards');
    },
    'Enemy snapshot malformed payload rolls back all state on every service route' => function (): void {
        foreach (['state', 'attack', 'block', 'potion', 'close'] as $route) {
            $pdo = new FakeCombatPdo();
            $pdo->encounters[91] = task4Encounter(['enemy_snapshot' => 'null']);
            if ($route==='close') { $pdo->encounters[91]['status']='victory_loot'; $pdo->encounters[91]['enemy_current_hp']=0; $pdo->encounters[91]['rewards_issued_at']='2026-09-01 12:00:00.000000'; }
            $clock = new Task4MutableCombatClock(new DateTimeImmutable('2026-09-01 12:00:05.000000', new DateTimeZone('UTC')));
            $service = enemySnapshotService($pdo, $clock, enemySnapshotConfig());
            $before = [$pdo->encounters, $pdo->characters, $pdo->actions, $pdo->events, $pdo->statuses];
            snapshotSpecificRejection(function () use ($service, $route): void {
                match ($route) {
                    'state' => $service->state(7,42),
                    'attack' => $service->startPlayerAction(7,42,'prototype_weapon_attack',equipmentToken(3601)),
                    'block' => $service->attemptBlock(7,42,1,str_repeat('a',64),equipmentToken(3602)),
                    'potion' => $service->usePotion(7,42,equipmentToken(3603)),
                    'close' => $service->closeVictory(7,42),
                };
            });
            assertSameValue($before, [$pdo->encounters,$pdo->characters,$pdo->actions,$pdo->events,$pdo->statuses], 'No partial writes');
        }
    },
    'Enemy snapshot metadata validates complete vocabulary boundaries and unsupported structures' => function (): void {
        $valid = json_decode(enemySnapshotJson(), true, 512, JSON_THROW_ON_ERROR);
        foreach (CombatEnemyResolver::FAMILIES as $family) {
            foreach (CombatEnemyResolver::RARITIES as $rarity) {
                foreach ([1,100] as $level) {
                    $p = array_replace($valid, compact('family','rarity','level'));
                    assertSameValue('cave_brute', CombatEnemyResolver::resolve(['enemy_key'=>'cave_brute','enemy_snapshot'=>json_encode($p)])['key'], 'Valid vocabulary');
                }
            }
        }
        $invalid = ['null','{}','{','[]', str_replace('"affixes":[]', '"affixes":{}', enemySnapshotJson())];
        foreach ([['version',2],['policy','unknown'],['level',0],['level',101],['level','1'],['family','unknown'],['rarity','unknown'],['affixes',['new']]] as [$key,$value]) {
            $p = $valid; $p[$key] = $value; $invalid[] = json_encode($p);
        }
        foreach (array_keys($valid) as $key) { $p=$valid; unset($p[$key]); $invalid[]=json_encode($p); }
        $p=$valid; $p['enemy']['key']='wrong'; $invalid[]=json_encode($p);
        $p=$valid; $p['enemy']['actions']['smash']['damage_type']='cold'; $invalid[]=json_encode($p);
        $p=$valid; $p['enemy']['actions']['fire_slam']['duration_seconds']='2'; $invalid[]=json_encode($p);
        foreach ($invalid as $bad) {
            assertTask3CombatRejected(fn () => CombatEnemyResolver::resolve(['enemy_key'=>'cave_brute','enemy_snapshot'=>$bad]), 'Invalid payload');
        }
    },
    'Enemy snapshot Freeze uses fresh base copy for consecutive decisions and reconnect' => function (): void {
        [$pdo,$clock] = task29Fixture();
        $pdo->encounters[91]['enemy_snapshot'] = $saved = enemySnapshotJson();
        $pdo->encounters[91]['next_enemy_decision_timeline_ms'] = 3000;
        $pdo->encounters[91]['enemy_actions_remaining'] = 2;
        task29Seed($pdo,'freeze',20);
        $service=enemySnapshotService($pdo,$clock,enemySnapshotConfig());
        $service->state(7,42);
        assertSameValue([3000,5400,9000],array_values(array_intersect_key($pdo->actions[1],array_flip(['started_timeline_ms','resolves_timeline_ms','cooldown_ready_timeline_ms']))),'First frozen action');
        task29At($clock,2.4); $service->state(7,42);
        assertSameValue(1800,$pdo->actions[2]['resolves_timeline_ms']-$pdo->actions[2]['started_timeline_ms'],'Smash slowed once from base1500');
        enemySnapshotService($pdo,$clock,enemySnapshotConfig())->state(7,42);
        assertSameValue($saved,$pdo->encounters[91]['enemy_snapshot'],'Immutable through decisions');
    },
    'Enemy repository rejects null and invalid new snapshots before inserts' => function (): void {
        foreach ([null,'null','{}'] as $snapshot) {
            [$repo,$pdo]=combatRepositoryFixture();
            $repo->beginTransaction(); $repo->lockOwnedCharacter(7,42); $repo->lockOwnedAccountActiveEncounter(7,42);
            $before=$pdo->encounters;
            assertTask3CombatRejected(fn ()=>$repo->createEncounter(42,combatEncounterFixture(['enemy_snapshot'=>$snapshot])),'New snapshot mandatory');
            assertSameValue($before,$pdo->encounters,'No insert');
            $repo->rollBack();
        }
    },
    'Enemy snapshot survives defeat victory and close without update writes' => function (): void {
        foreach (['victory','defeat'] as $terminal) {
            $pdo=new FakeCombatPdo(); $saved=enemySnapshotJson();
            $pdo->encounters[91]=task4Encounter(['enemy_snapshot'=>$saved,'enemy_current_hp'=>$terminal==='victory'?0:73]);
            if ($terminal==='defeat') { $pdo->characters[42]['current_hp']=0; }
            $clock=new Task4MutableCombatClock(new DateTimeImmutable('2026-09-01 12:00:00.000000',new DateTimeZone('UTC')));
            $service=enemySnapshotService($pdo,$clock,enemySnapshotConfig());
            $service->state(7,42);
            if ($terminal==='victory') { $service->closeVictory(7,42); $service->closeVictory(7,42); }
            assertSameValue($saved,$pdo->encounters[91]['enemy_snapshot'],'No terminal rewrite');
            foreach ($pdo->preparedSql as $sql) {
                if (str_starts_with($sql,'UPDATE combat_encounters')) { assertSameValue(false,str_contains($sql,'enemy_snapshot'),'No snapshot UPDATE'); }
            }
        }
    },
    'Enemy migration source targets selected database and verifier remains read only' => function (): void {
        $sql = file_get_contents(__DIR__.'/../database/migrations/015_enemy_snapshots.sql');
        $verify = file_get_contents(__DIR__.'/../database/migrations/015_enemy_snapshots_verify.sql');
        foreach (['@enemy_snapshot_target_database','GET_LOCK','RELEASE_LOCK','014_universal_passive_tree','partial column','partial constraint','JSON_VALID(enemy_snapshot)','LONGTEXT NULL'] as $required) {
            assertSameValue(true, str_contains($sql,$required), 'Migration guard '.$required);
        }
        assertSameValue(0, preg_match('/^\s*(USE|UPDATE|DELETE)\s/im',$sql), 'No redirection/backfill');
        assertSameValue(0, preg_match('/^\s*(USE|UPDATE|DELETE|INSERT|ALTER|CREATE|CALL|SET)\s/im',$verify), 'Read-only verifier');
        assertSameValue(true, str_contains($verify,'CHECK_CLAUSE'), 'Verifier checks JSON constraint');
    },
    'Enemy movement resume and victory identity do not depend on current placement or raw HTML' => function (): void {
        $move = file_get_contents(__DIR__.'/../ascii-quest/move_character.php');
        $start = strpos($move, '// Existing owned fights');
        $end = strpos($move, 'sendJson([', $start);
        assertSameValue(false, str_contains(substr($move,$start,$end-$start),'validatedEncounterForMap'), 'Resume no map lookup');
        $game=file_get_contents(__DIR__.'/../ascii-quest/game.php');
        assertSameValue(true, str_contains($game, 'e($combatState[\'enemy\'][\'name\'])'), 'Escaped victory identity');
        $js=file_get_contents(__DIR__.'/../ascii-quest/js/combat_hud.js');
        assertSameValue(true, str_contains($js, 'setText(documentRoot, "combatVictoryEnemyName", view.enemy.name)'), 'Safe updates');
    },
];
foreach (['active','victory_loot','defeated'] as $status) {
    $tests['Enemy legacy '.$status.' keeps accepted identity after catalogue edit'] = function () use ($status): void {
        $config = enemySnapshotConfig();
        $config['prototype_balance']['enemies']['cave_brute']['name']='Changed';
        $pdo=new FakeCombatPdo();
        $pdo->encounters[91]=task4Encounter(['status'=>$status,'enemy_snapshot'=>null,'enemy_current_hp'=>$status==='victory_loot'?0:73]);
        if ($status==='victory_loot') { $pdo->encounters[91]['rewards_issued_at']='2026-09-01 11:59:00.000000'; }
        if ($status==='defeated') {
            $pdo->characters[42]['life_state']='dead'; $pdo->characters[42]['current_hp']=0;
            $pdo->characters[42]['died_at']='2026-09-01 11:59:00.000000';
            $pdo->encounters[91]['active_slot']=null;
            $pdo->encounters[91]['death_processed_at']='2026-09-01 11:59:00.000000';
            $pdo->encounters[91]['killer_enemy_key']='cave_brute';
        }
        $before=$pdo->encounters[91];
        $clock=new Task4MutableCombatClock(new DateTimeImmutable('2026-09-01 12:00:00.000000',new DateTimeZone('UTC')));
        $state=enemySnapshotService($pdo,$clock,$config)->state(7,42);
        assertSameValue('Cave Brute',$state['enemy']['name'],'Pinned legacy display');
        assertSameValue(null,$pdo->encounters[91]['enemy_snapshot'],'No backfill');
        if ($status==='defeated') {
            assertSameValue($before,$pdo->encounters[91],'Historical defeat unchanged');
            assertSameValue(true,(bool)array_filter($pdo->preparedSql,static fn($sql)=>str_contains($sql,'death_processed_at IS NOT NULL')),'History lookup used');
        }
    };
}
return $tests;
