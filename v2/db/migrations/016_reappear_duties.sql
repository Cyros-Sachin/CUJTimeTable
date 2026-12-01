-- 016_reappear_duties.sql
-- Re-appear papers are not part of the rotation: their invigilators are assigned by hand on the
-- Duties page. Those duties are marked here so generation never touches them.
--   duty_assignments.is_reappear   1 = duty in a re-appear examination session (always manual)
-- The ALTER checks information_schema first, so a re-run after a partial failure is safe.

SET @has_col = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'duty_assignments' AND column_name = 'is_reappear');
SET @ddl = IF(@has_col = 0, 'ALTER TABLE duty_assignments ADD COLUMN is_reappear TINYINT(1) NOT NULL DEFAULT 0 AFTER is_manual', 'DO 0');
PREPARE add_is_reappear FROM @ddl;
EXECUTE add_is_reappear;
DEALLOCATE PREPARE add_is_reappear;
