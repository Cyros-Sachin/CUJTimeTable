-- 012_duty_centres_deputies.sql
-- Examination centres, reserves per centre and Deputy Superintendents.
--
-- duty_rooms.centre          the centre (building) a room belongs to, e.g. "DDE", "Aryabhatta".
--                            NULL = taken from the first word of the room name.
-- duty_assignments.role      adds DEPUTY (Deputy Superintendent).
-- duty_assignments.centre    the centre a DEPUTY / RESERVE serves (NULL for invigilators, who
--                            have a room, and for slots without seating).
-- duty_rosters.reserve_per_slot   now means reserves per centre per session (default 2).
-- duty_rosters.deputy_per_centre  Deputy Superintendents per centre per session (default 1).
-- Each ALTER checks information_schema first, so a re-run after a partial failure is safe.

SET @has_col = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'duty_rooms' AND column_name = 'centre');
SET @ddl = IF(@has_col = 0, 'ALTER TABLE duty_rooms ADD COLUMN centre VARCHAR(60) NULL AFTER room', 'DO 0');
PREPARE add_room_centre FROM @ddl;
EXECUTE add_room_centre;
DEALLOCATE PREPARE add_room_centre;

SET @has_col = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'duty_assignments' AND column_name = 'centre');
SET @ddl = IF(@has_col = 0, 'ALTER TABLE duty_assignments ADD COLUMN centre VARCHAR(60) NULL AFTER room_id', 'DO 0');
PREPARE add_duty_centre FROM @ddl;
EXECUTE add_duty_centre;
DEALLOCATE PREPARE add_duty_centre;

ALTER TABLE duty_assignments MODIFY role ENUM('INVIGILATOR','RESERVE','DEPUTY') NOT NULL DEFAULT 'INVIGILATOR';

SET @has_col = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'duty_rosters' AND column_name = 'deputy_per_centre');
SET @ddl = IF(@has_col = 0, 'ALTER TABLE duty_rosters ADD COLUMN deputy_per_centre TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER reserve_per_slot', 'DO 0');
PREPARE add_deputy FROM @ddl;
EXECUTE add_deputy;
DEALLOCATE PREPARE add_deputy;

ALTER TABLE duty_rosters ALTER COLUMN reserve_per_slot SET DEFAULT 2;
-- Draft rosters that had no reserves get the new default of 2 per centre (published ones are left alone).
UPDATE duty_rosters SET reserve_per_slot = 2 WHERE reserve_per_slot = 0 AND status = 'DRAFT';
