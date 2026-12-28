/* SOURCE ONLY: not applied. Future disposable rehearsal must explicitly select
   its database and SET @enemy_snapshot_target_database to that exact name.
   No USE statement: never redirect an explicitly selected rehearsal database.
   Quiesce application writes first. DDL implicitly commits; partial installs
   require recovery, not blind rerun. No historical backfill. */
DELIMITER $$
CREATE PROCEDURE run_015_enemy_snapshots()
BEGIN
    DECLARE v_count INT DEFAULT 0;
    DECLARE v_lock INT DEFAULT 0;
    DECLARE v_lock_name VARCHAR(64);
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_lock = 1 THEN DO RELEASE_LOCK(v_lock_name); END IF;
        RESIGNAL;
    END;
    IF DATABASE() IS NULL OR @enemy_snapshot_target_database IS NULL
        OR BINARY DATABASE() <> BINARY @enemy_snapshot_target_database THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Migration015 requires explicit matching target database';
    END IF;
    SET v_lock_name = CONCAT('aq.m015.', SHA2(DATABASE(), 224));
    SELECT GET_LOCK(v_lock_name, 0) INTO v_lock;
    IF v_lock IS NULL OR v_lock <> 1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Migration015 lock unavailable'; END IF;
    IF @@session.check_constraint_checks <> 1 OR @@session.foreign_key_checks <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Migration015 requires constraint enforcement';
    END IF;
    SELECT COUNT(*) INTO v_count FROM schema_migrations WHERE migration_id='014_universal_passive_tree';
    IF v_count <> 1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Migration015 requires014'; END IF;
    SELECT COUNT(*) INTO v_count FROM schema_migrations WHERE LEFT(migration_id,4)='015_';
    IF v_count <> 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Migration015 already applied'; END IF;
    SELECT COUNT(*) INTO v_count FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME IN ('combat_encounters','schema_migrations') AND ENGINE='InnoDB';
    IF v_count <> 2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Migration015 requires InnoDB prerequisites'; END IF;
    SELECT COUNT(*) INTO v_count FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='combat_encounters' AND COLUMN_NAME='enemy_snapshot';
    IF v_count <> 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Migration015 partial column'; END IF;
    SELECT COUNT(*) INTO v_count FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE()
        AND TABLE_NAME='combat_encounters' AND CONSTRAINT_NAME='chk_combat_enemy_snapshot';
    IF v_count <> 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Migration015 partial constraint'; END IF;
    SELECT COUNT(*) INTO v_count FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='combat_encounters' AND COLUMN_NAME='id' AND IS_NULLABLE='NO'
        AND DATA_TYPE='int' AND COLUMN_TYPE REGEXP '^int(\\([0-9]+\\))? unsigned$';
    IF v_count <> 1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Migration015 unexpected encounter parent'; END IF;
    SELECT COUNT(*) INTO v_count FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='combat_encounters' AND COLUMN_NAME='reward_progression' AND DATA_TYPE='longtext' AND IS_NULLABLE='YES';
    IF v_count <> 1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Migration015 prerequisite snapshot missing'; END IF;
    ALTER TABLE combat_encounters ADD COLUMN enemy_snapshot LONGTEXT NULL,
        ADD CONSTRAINT chk_combat_enemy_snapshot CHECK (enemy_snapshot IS NULL OR JSON_VALID(enemy_snapshot));
    INSERT INTO schema_migrations (migration_id) VALUES ('015_enemy_snapshots');
    DO RELEASE_LOCK(v_lock_name);
END$$
DELIMITER ;
CALL run_015_enemy_snapshots();
DROP PROCEDURE run_015_enemy_snapshots;
