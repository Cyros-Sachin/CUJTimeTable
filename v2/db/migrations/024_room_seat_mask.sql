-- 024_room_seat_mask.sql
-- exam_rooms.seat_mask   optional seats picked by hand in the room picture (Admin > Rooms & Capacity),
--                        for a room with desk rows: rows separated by "|", desks by ",", one character
--                        per seat ("1" = used, "0" = kept empty), e.g. "10,10|101,101|01,01". When set,
--                        capacity = the seats marked used and the automatic seating uses only those
--                        seats. NULL = seats chosen automatically. Cleared when the rows change.
-- Guarded by information_schema, so a re-run is safe.

SET @has_col = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'exam_rooms' AND column_name = 'seat_mask');
SET @ddl = IF(@has_col = 0, 'ALTER TABLE exam_rooms ADD COLUMN seat_mask TEXT NULL AFTER layout', 'DO 0');
PREPARE add_room_seat_mask FROM @ddl;
EXECUTE add_room_seat_mask;
DEALLOCATE PREPARE add_room_seat_mask;
