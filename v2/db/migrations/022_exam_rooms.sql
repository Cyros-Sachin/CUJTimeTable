-- 022_exam_rooms.sql
-- Seating capacity inside the app.
--
-- exam_rooms          master list of examination rooms / classes (Admin > Rooms & Capacity):
--                     centre (building), floor, room name, desks, seats per desk and the seating
--                     capacity. One paper never takes more than one seat per desk, so `desks` is also
--                     the most students of one paper a room can take. seats_per_desk is NULL for a room
--                     with mixed desks (e.g. 12 desks of 2 + 6 desks of 3).
-- exam_cycle_rooms    the rooms chosen for one exam cycle; automatic seating allotment fills only these.

CREATE TABLE IF NOT EXISTS exam_rooms (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  centre VARCHAR(60) NOT NULL,
  floor VARCHAR(80) NULL,
  name VARCHAR(60) NOT NULL,
  desks SMALLINT UNSIGNED NOT NULL,
  seats_per_desk TINYINT UNSIGNED NULL,
  capacity SMALLINT UNSIGNED NOT NULL,
  notes VARCHAR(200) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  sort_order INT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_exam_room (centre, name),
  CONSTRAINT chk_er_capacity CHECK (capacity BETWEEN 1 AND 1000),
  CONSTRAINT chk_er_desks CHECK (desks BETWEEN 1 AND 1000)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS exam_cycle_rooms (
  exam_cycle_id INT UNSIGNED NOT NULL,
  room_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (exam_cycle_id, room_id),
  CONSTRAINT fk_ecr_cycle FOREIGN KEY (exam_cycle_id) REFERENCES exam_cycles(id) ON DELETE CASCADE,
  CONSTRAINT fk_ecr_room FOREIGN KEY (room_id) REFERENCES exam_rooms(id) ON DELETE CASCADE
) ENGINE=InnoDB;
