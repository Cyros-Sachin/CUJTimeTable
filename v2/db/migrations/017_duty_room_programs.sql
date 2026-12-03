-- 017_duty_room_programs.sql
-- Which programme + semester groups sit in each room of the seating allotment. A course code can be
-- shared by several programmes (e.g. IBOT1C01: Int Botany and B.Ed (B.Sc.-B.Ed.)); without this the
-- room chart and attendance sheet list every programme writing the code, even ones seated elsewhere.
-- JSON list [{"program": "...", "semester": 1, "students": 3}, ...]. Optional: NULL = not given.
-- Guarded by information_schema, so a re-run is safe.

SET @has_col = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'duty_rooms' AND column_name = 'programs');
SET @ddl = IF(@has_col = 0, 'ALTER TABLE duty_rooms ADD COLUMN programs TEXT NULL AFTER course_codes', 'DO 0');
PREPARE add_room_programs FROM @ddl;
EXECUTE add_room_programs;
DEALLOCATE PREPARE add_room_programs;
