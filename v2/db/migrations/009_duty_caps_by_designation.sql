-- 009_duty_caps_by_designation.sql
-- Per-cycle limit on total duties (invigilator + reserve) by designation, editable in
-- Invigilation Duties > Rotation settings. 0 means no limit.
--   max_duties_asst   Assistant Professor  (default 8)
--   max_duties_assoc  Associate Professor  (default 6)
--   max_duties_prof   Professor            (default 4)
-- The ALTER checks information_schema first, so a re-run after a partial failure is safe.

SET @has_col = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'duty_rosters' AND column_name = 'max_duties_asst');
SET @ddl = IF(@has_col = 0, 'ALTER TABLE duty_rosters ADD COLUMN max_duties_asst TINYINT UNSIGNED NOT NULL DEFAULT 8 AFTER max_per_day, ADD COLUMN max_duties_assoc TINYINT UNSIGNED NOT NULL DEFAULT 6 AFTER max_duties_asst, ADD COLUMN max_duties_prof TINYINT UNSIGNED NOT NULL DEFAULT 4 AFTER max_duties_assoc', 'DO 0');
PREPARE add_duty_caps FROM @ddl;
EXECUTE add_duty_caps;
DEALLOCATE PREPARE add_duty_caps;
