-- 011_duty_auto_raise_caps.sql
-- Rotation setting: when the designation limits leave rooms without invigilators, raise the
-- limits automatically while generating - Assistant Professor first, then Associate Professor,
-- then Professor, one duty at a time.
--   auto_raise_caps   1 = on (default), 0 = off
--   raised_asst / raised_assoc / raised_prof
--                     extra duties added to each limit by the last generation (reset on every
--                     generation and whenever a limit is edited)
-- The ALTER checks information_schema first, so a re-run after a partial failure is safe.

SET @has_col = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'duty_rosters' AND column_name = 'auto_raise_caps');
SET @ddl = IF(@has_col = 0, 'ALTER TABLE duty_rosters ADD COLUMN auto_raise_caps TINYINT(1) NOT NULL DEFAULT 1 AFTER max_duties_prof, ADD COLUMN raised_asst TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER auto_raise_caps, ADD COLUMN raised_assoc TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER raised_asst, ADD COLUMN raised_prof TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER raised_assoc', 'DO 0');
PREPARE add_auto_raise FROM @ddl;
EXECUTE add_auto_raise;
DEALLOCATE PREPARE add_auto_raise;
