-- 014_reserve_designations.sql
-- Rotation setting: reserves are given only to Assistant and Associate Professors, never to
-- Professors (or staff without one of those designations).
--   reserve_asst_assoc_only   1 = on (default), 0 = anyone may be a reserve
-- The ALTER checks information_schema first, so a re-run after a partial failure is safe.

SET @has_col = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'duty_rosters' AND column_name = 'reserve_asst_assoc_only');
SET @ddl = IF(@has_col = 0, 'ALTER TABLE duty_rosters ADD COLUMN reserve_asst_assoc_only TINYINT(1) NOT NULL DEFAULT 1 AFTER reserve_per_slot', 'DO 0');
PREPARE add_reserve_desig FROM @ddl;
EXECUTE add_reserve_desig;
DEALLOCATE PREPARE add_reserve_desig;
