/* READ ONLY; SOURCE ONLY in Task36A. Select the target explicitly and set
   @enemy_snapshot_target_database to the same database before future use.
   Every check must report PASS. This does not validate application payloads. */
SELECT 'explicit_target' AS check_name,
    IF(DATABASE() IS NOT NULL AND @enemy_snapshot_target_database IS NOT NULL
        AND BINARY DATABASE() = BINARY @enemy_snapshot_target_database, 'PASS', 'FAIL') AS result
UNION ALL
SELECT 'prerequisite_marker', IF((SELECT COUNT(*) FROM schema_migrations WHERE migration_id='014_universal_passive_tree')=1,'PASS','FAIL')
UNION ALL
SELECT 'innodb_tables', IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
    AND TABLE_NAME IN ('combat_encounters','schema_migrations') AND ENGINE='InnoDB')=2,'PASS','FAIL')
UNION ALL
SELECT 'migration_marker', IF((SELECT COUNT(*) FROM schema_migrations WHERE migration_id='015_enemy_snapshots')=1
    AND (SELECT COUNT(*) FROM schema_migrations WHERE LEFT(migration_id,4)='015_')=1,'PASS','FAIL')
UNION ALL
SELECT 'nullable_longtext', IF((SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='combat_encounters' AND COLUMN_NAME='enemy_snapshot'
    AND DATA_TYPE='longtext' AND IS_NULLABLE='YES')=1,'PASS','FAIL')
UNION ALL
SELECT 'json_constraint', IF((SELECT COUNT(*) FROM information_schema.CHECK_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='combat_encounters'
    AND CONSTRAINT_NAME='chk_combat_enemy_snapshot'
    /* Normalize quotes/whitespace as in014; anchor the entire two-atom clause.
       Parentheses may only group these atoms or their identifier. JSON_VALID
       must remain a function call, not an identically spelled column. */
    AND LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(CHECK_CLAUSE,
        '`',''),' ',''),CHAR(9),''),CHAR(10),''),CHAR(13),''))
        REGEXP '^[(]*enemy_snapshot[)]*isnull[)]*or[(]*json_valid[(][(]*enemy_snapshot[)]*[)][)]*$')=1,'PASS','FAIL')
UNION ALL
SELECT 'valid_json', IF((SELECT COUNT(*) FROM combat_encounters
    WHERE enemy_snapshot IS NOT NULL AND NOT JSON_VALID(enemy_snapshot))=0,'PASS','FAIL')
UNION ALL
SELECT 'constraint_enforcement', IF(@@session.check_constraint_checks=1 AND @@session.foreign_key_checks=1,'PASS','FAIL');
