-- 015_reserve_limit.sql
-- Rotation setting: the most reserve duties one person may get in the whole exam cycle.
--   max_reserve_per_person   1 = one reserve duty per person (default), 0 = no limit
-- The ALTER checks information_schema first, so a re-run after a partial failure is safe.

SET @has_col = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'duty_rosters' AND column_name = 'max_reserve_per_person');
SET @ddl = IF(@has_col = 0, 'ALTER TABLE duty_rosters ADD COLUMN max_reserve_per_person TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER reserve_per_slot', 'DO 0');
PREPARE add_reserve_limit FROM @ddl;
EXECUTE add_reserve_limit;
DEALLOCATE PREPARE add_reserve_limit;
