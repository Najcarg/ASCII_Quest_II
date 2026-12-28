<?php
declare(strict_types=1);

function snapshotSpecificRejection(callable $command): void
{
    try { $command(); } catch (DomainException $e) {
        assertSameValue(true, str_contains(strtolower($e->getMessage()), 'snapshot'), 'Snapshot-specific rejection: '.$e->getMessage());
        return;
    }
    throw new RuntimeException('Expected snapshot-specific rejection.');
}

return [
    'Snapshot migration uses an anonymous block with guards before persistent DDL' => function (): void {
        $sql=file_get_contents(__DIR__.'/../database/migrations/015_enemy_snapshots.sql');
        assertSameValue(true,str_contains($sql,'BEGIN NOT ATOMIC'),'Anonymous block');
        assertSameValue(0,preg_match('/\b(CREATE|DROP|CALL)\s+(PROCEDURE|FUNCTION)?/i',$sql),'No persistent helpers');
        foreach (['explicit matching target','lock unavailable','requires014','already applied','partial column','partial constraint','constraint enforcement','InnoDB prerequisites'] as $guard) {
            assertSameValue(true,strpos($sql,$guard)!==false && strpos($sql,$guard)<strpos($sql,'ALTER TABLE'),'Guard precedes ALTER: '.$guard);
        }
        assertSameValue(true,strpos($sql,'explicit matching target')<strpos($sql,'SELECT GET_LOCK'),'Target checked before lock');
        assertSameValue(true,strpos($sql,'DECLARE EXIT HANDLER')<strpos($sql,'explicit matching target'),'Handler installed before guards');
        assertSameValue(true,str_contains($sql,'IF v_lock = 1 THEN DO RELEASE_LOCK(v_lock_name); END IF;'),'Release only acquired lock on exception');
        assertSameValue(1,substr_count($sql,'ALTER TABLE'),'Single ALTER');
        assertSameValue(true,strpos($sql,'INSERT INTO schema_migrations')>strpos($sql,'ALTER TABLE'),'Marker after ALTER');
        assertSameValue(true,str_contains($sql,'SHA2(DATABASE(), 224)'),'Target scoped lock');
        assertSameValue(true,str_contains($sql,'RESIGNAL'),'Exception propagated');
    },
    'Snapshot verifier compares the whole normalized check and rejects conflicting markers' => function (): void {
        $sql=file_get_contents(__DIR__.'/../database/migrations/015_enemy_snapshots_verify.sql');
        assertSameValue(false,str_contains($sql,'LIKE'),'No permissive substring matching');
        assertSameValue(true,str_contains($sql,"LEFT(migration_id,4)='015_'"),'All015 markers counted');
        // Extract the actual anchored SQL pattern; run only a PHP static model,
        // not SQL or a claim of MariaDB's PCRE execution behavior.
        preg_match("/REGEXP '([^']+)'/",$sql,$matches);
        $pattern=$matches[1] ?? '';
        assertSameValue(true,str_starts_with($pattern,'^') && str_ends_with($pattern,'$'),'Full clause anchored');
        $accepts=static fn(string $s): bool => preg_match('~'.$pattern.'~D',strtolower(str_replace(['`',' ',"\t","\n","\r"],'',$s)))===1;
        foreach (['enemy_snapshot IS NULL OR JSON_VALID(enemy_snapshot)','((`enemy_snapshot` is null) or (json_valid(`enemy_snapshot`)))','(enemy_snapshot) IS NULL OR json_valid((enemy_snapshot))',"(enemy_snapshot\tIS NULL\nOR JSON_VALID(enemy_snapshot))"] as $good) {
            assertSameValue(true,$accepts($good),'Equivalent formatting');
        }
        foreach (['enemy_snapshot IS NULL OR JSON_VALID(enemy_snapshot) OR CHAR_LENGTH(enemy_snapshot)>5','enemy_snapshot IS NULL OR NOT JSON_VALID(enemy_snapshot)','other IS NULL OR JSON_VALID(other)','JSON_VALID(enemy_snapshot) OR enemy_snapshot IS NULL','enemy_snapshot IS NULL OR json_validenemy_snapshot',''] as $bad) {
            assertSameValue(false,$accepts($bad),'Reject weak/missing/reversed clause');
        }
        $markerValid=static fn(array $ids): bool => count(array_filter($ids,static fn($id)=>str_starts_with($id,'015_')))===1 && count(array_keys($ids,'015_enemy_snapshots',true))===1;
        assertSameValue(true,$markerValid(['015_enemy_snapshots']),'Expected marker');
        foreach ([[],['015_wrong'],['015_enemy_snapshots','015_conflict']] as $ids) { assertSameValue(false,$markerValid($ids),'Missing/conflicting marker'); }
    },
    'Manual claim validates persisted enemy before receipts or ownership writes' => function (): void {
        $valid=json_decode(enemySnapshotJson(),true);
        $mismatch=$valid; $mismatch['enemy']['key']='wrong';
        $unsupported=$valid; $unsupported['version']=2;
        foreach (['{','null','MISSING',json_encode($mismatch),json_encode($unsupported)] as $snapshot) {
            $repo=new ClaimRepositoryFake();
            $repo->drop['enemy_key']='cave_brute'; $repo->drop['enemy_snapshot']=$snapshot;
            if ($snapshot==='MISSING') { unset($repo->drop['enemy_snapshot']); }
            $before=$repo->drop;
            snapshotSpecificRejection(fn()=>(new InventoryService($repo,new ItemProjector()))->claim(7,42,7,equipmentToken(3691)));
            assertSameValue($before,$repo->drop,'Item/drop unchanged');
            assertSameValue([], $repo->receipts,'No receipts');
            assertSameValue(0,$repo->receiptWrites,'No attempted receipt insert');
            assertSameValue(0,$repo->claimWrites,'No transfer');
            assertSameValue(false,$repo->inTransaction,'Clean rollback');
            assertSameValue(1,$repo->rollbacks,'Rollback used');
        }
    },
    'Manual claims accept valid snapshot and pinned legacy with replay and collision' => function (): void {
        foreach ([null,enemySnapshotJson()] as $snapshot) {
            $repo=new ClaimRepositoryFake(); $repo->drop['enemy_key']='cave_brute'; $repo->drop['enemy_snapshot']=$snapshot;
            $service=new InventoryService($repo,new ItemProjector()); $token=equipmentToken(3692);
            $result=$service->claim(7,42,7,$token);
            $repo->drop['enemy_snapshot']='null'; // Completed replay must remain stable.
            assertSameValue($result,$service->claim(7,42,7,$token),'Completed replay');
            try { $service->claim(7,42,8,$token); throw new RuntimeException('Expected collision'); }
            catch (DomainException $e) { assertSameValue('Item request token collision.',$e->getMessage(),'Changed payload'); }
            assertSameValue(1,$repo->claimWrites,'One transfer');
            assertSameValue(false,str_contains(json_encode([$result,$repo->receipts]),'enemy_snapshot'),'No snapshot leaks');
        }
        $source=file_get_contents(__DIR__.'/../ascii-quest/lib/ItemRepository.php');
        assertSameValue(true,str_contains($source,'ce.enemy_key, ce.enemy_snapshot'),'Locked query loads identity');
    },
    'Blocked critical event keeps short text and bounds long ASCII and multibyte names' => function (): void {
        foreach (['Cave Brute',str_repeat('A',255),str_repeat('界',85)] as $name) {
            $pdo=new FakeCombatPdo(); $repo=new CombatRepository($pdo);
            $config=enemySnapshotConfig(); $config['prototype_balance']['enemies']['cave_brute']['name']=$name;
            $encounter=task4Encounter(['enemy_snapshot'=>enemySnapshotJson($config)]);
            $resolver=new CombatActionResolver($repo,new CombatDefinitionRegistry(enemySnapshotConfig()),new Task5MutableEquipmentProvider(),new PrototypeEnemyDefenseResolver(new Task6SequenceRandomSource([100])),new PrototypeBlockResolver(new PrototypeChampionDamageResolver(),new Task6SequenceRandomSource([100]),(new CombatDefinitionRegistry(enemySnapshotConfig()))->playerReaction('basic_block')));
            $method=new ReflectionMethod(CombatActionResolver::class,'recordOutcome');
            $repo->beginTransaction(); $repo->lockOwnedCharacter(7,42);
            $pdo->encounters[91]=$encounter; $repo->lockOwnedAccountActiveEncounter(7,42);
            $method->invoke($resolver,$encounter,['outcome'=>'CRITICAL','applied_damage'=>1,'blocked'=>true],true);
            $event=end($pdo->events); $message=$event['message'];
            assertSameValue(true,preg_match_all('/./us',$message)<=500,'VARCHAR500 character bound');
            assertSameValue('critical',$event['emphasis'],'Emphasis');
            if ($name==='Cave Brute') { assertSameValue('CRITICAL! You hit Cave Brute for 1 damage. Cave Brute partially blocks the attack.',$message,'Short text unchanged'); }
            if (strlen($name)===255 && $name[0]==='A') { assertSameValue(1,substr_count($message,$name),'Full identity once'); }
            assertSameValue(1,preg_match('//u',$message),'Valid UTF8');
            $repo->rollBack();
        }
    },
];
