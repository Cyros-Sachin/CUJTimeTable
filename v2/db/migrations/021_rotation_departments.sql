-- 021_rotation_departments.sql
-- Rotation setting (optional): only staff of these departments are drawn by the automatic rotation.
--   duty_rosters.rotation_departments   comma-separated department ids; 0 stands for staff with no
--                                       department. NULL = every department (the default).
-- Manual add / replace / swap are not limited by it.
-- Guarded by information_schema, so a re-run is safe.

SET @has_col = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'duty_rosters' AND column_name = 'rotation_departments');
SET @ddl = IF(@has_col = 0, 'ALTER TABLE duty_rosters ADD COLUMN rotation_departments VARCHAR(2000) NULL', 'DO 0');
PREPARE add_rotation_departments FROM @ddl;
EXECUTE add_rotation_departments;
DEALLOCATE PREPARE add_rotation_departments;
