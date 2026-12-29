-- 027_duty_room_seat_map.sql
-- duty_rooms.seat_map   who sits on which seat, as the automatic allotment placed them (JSON:
--                       {"groups": [programme key, ...], "seats": [[row, seat, desk, group, roll or null], ...]};
--                       the roll is kept for re-appear students, who have the same seat for all their papers).
--                       Ignored when the room's programmes or counts were changed since (seating upload / by hand).
-- Guarded by information_schema, so a re-run is safe.

SET @has_col = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'duty_rooms' AND column_name = 'seat_map');
SET @ddl = IF(@has_col = 0, 'ALTER TABLE duty_rooms ADD COLUMN seat_map MEDIUMTEXT NULL', 'DO 0');
PREPARE add_seat_map FROM @ddl;
EXECUTE add_seat_map;
DEALLOCATE PREPARE add_seat_map;
