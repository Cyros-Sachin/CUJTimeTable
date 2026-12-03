-- 018_room_floor_reappear_centre.sql
-- duty_rooms.floor               floor of the room, e.g. "3rd Floor PPPA Department", "B Floor"; printed
--                                with the room on the attendance sheet, duty chart, exports and letters.
--                                Optional (seating upload column "Floor"): NULL = not given.
-- duty_rosters.reappear_centre   the centre (building) where re-appear papers are written. Re-appear
--                                sessions are listed under it, and its Deputy Superintendent (set on the
--                                Duties page like any centre) signs their attendance sheets.
-- Guarded by information_schema, so a re-run is safe.

SET @has_col = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'duty_rooms' AND column_name = 'floor');
SET @ddl = IF(@has_col = 0, 'ALTER TABLE duty_rooms ADD COLUMN floor VARCHAR(80) NULL AFTER centre', 'DO 0');
PREPARE add_room_floor FROM @ddl;
EXECUTE add_room_floor;
DEALLOCATE PREPARE add_room_floor;

SET @has_col = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'duty_rosters' AND column_name = 'reappear_centre');
SET @ddl = IF(@has_col = 0, 'ALTER TABLE duty_rosters ADD COLUMN reappear_centre VARCHAR(60) NULL', 'DO 0');
PREPARE add_reappear_centre FROM @ddl;
EXECUTE add_reappear_centre;
DEALLOCATE PREPARE add_reappear_centre;

-- Re-appear papers of the December 2026 examination are written in the PMMMNMTT Building.
UPDATE duty_rosters SET reappear_centre = 'PMMMNMTT' WHERE reappear_centre IS NULL;
