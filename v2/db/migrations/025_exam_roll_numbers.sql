-- 025_exam_roll_numbers.sql
-- exam_roll_numbers   roll lists of an exam cycle, for the roll-wise seating plan (Duties > Seating
--                     plan). One row per student of a programme + semester, in roll order (seq).
--                     course_code is optional: '' = the whole programme + semester; a code = the
--                     students of that paper only (electives), used for that paper instead.
--                     Uploading a programme + semester again replaces its list.

CREATE TABLE IF NOT EXISTS exam_roll_numbers (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  exam_cycle_id INT UNSIGNED NOT NULL,
  program VARCHAR(200) NOT NULL,
  semester TINYINT UNSIGNED NOT NULL,
  course_code VARCHAR(40) NOT NULL DEFAULT '',
  roll_no VARCHAR(40) NOT NULL,
  student_name VARCHAR(120) NULL,
  seq INT UNSIGNED NOT NULL,
  UNIQUE KEY uq_roll (exam_cycle_id, program(150), semester, course_code, roll_no),
  KEY ix_roll_list (exam_cycle_id, program(150), semester, course_code, seq),
  CONSTRAINT fk_roll_cycle FOREIGN KEY (exam_cycle_id) REFERENCES exam_cycles(id) ON DELETE CASCADE
) ENGINE=InnoDB;
