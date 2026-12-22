-- 023_room_layout.sql
-- exam_rooms.layout   optional desk rows of the room, front to back per row, stored one entry per row:
--                     "7x2,7x2,8x2,8x2" = 4 rows; rows 1-2 have 7 desks, rows 3-4 have 8 desks; 2 seats
--                     per desk. Rows may differ ("8x2,8x2,6x3"). When set, desks / seats per desk /
--                     capacity are worked out from it, and the automatic seating fills the room desk by
--                     desk (one paper never twice on a desk). NULL = only the totals are known.
-- Guarded by information_schema, so a re-run is safe.

SET @has_col = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'exam_rooms' AND column_name = 'layout');
SET @ddl = IF(@has_col = 0, 'ALTER TABLE exam_rooms ADD COLUMN layout VARCHAR(500) NULL AFTER capacity', 'DO 0');
PREPARE add_room_layout FROM @ddl;
EXECUTE add_room_layout;
DEALLOCATE PREPARE add_room_layout;
