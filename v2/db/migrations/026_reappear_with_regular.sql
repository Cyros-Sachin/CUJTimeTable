-- 026_reappear_with_regular.sql
-- duty_rosters.reappear_with_regular   0 = re-appear papers are held separately (own centre, invigilators
--                                      assigned by hand), as before; 1 = re-appear students are seated in
--                                      the rooms of the regular students of the same session.
-- Re-appear roll lists are kept in exam_roll_numbers with course_code 'R:' + the paper's code.
-- Guarded by information_schema, so a re-run is safe.

SET @has_col = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'duty_rosters' AND column_name = 'reappear_with_regular');
SET @ddl = IF(@has_col = 0, 'ALTER TABLE duty_rosters ADD COLUMN reappear_with_regular TINYINT(1) NOT NULL DEFAULT 0', 'DO 0');
PREPARE add_reappear_with_regular FROM @ddl;
EXECUTE add_reappear_with_regular;
DEALLOCATE PREPARE add_reappear_with_regular;
