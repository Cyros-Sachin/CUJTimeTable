-- 019_duty_letter_serials.sql
-- Serial number of each person's duty letter, per roster. The Exam Cell types a starting serial such as
-- "CUJ/Exam/Invigilation/2026/101"; each letter without a serial gets the next free number after the
-- highest one already used with the same prefix, and a person keeps their serial when the letter is
-- downloaded or emailed again. prefix + number are the serial split at its trailing digits.

CREATE TABLE IF NOT EXISTS duty_letter_serials (
  roster_id INT UNSIGNED NOT NULL,
  staff_id INT UNSIGNED NOT NULL,
  serial VARCHAR(60) NOT NULL,
  prefix VARCHAR(60) NOT NULL,
  number INT UNSIGNED NOT NULL,
  assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (roster_id, staff_id),
  KEY ix_dls_prefix (roster_id, prefix, number),
  CONSTRAINT fk_dls_roster FOREIGN KEY (roster_id) REFERENCES duty_rosters(id) ON DELETE CASCADE,
  CONSTRAINT fk_dls_staff FOREIGN KEY (staff_id) REFERENCES staff(id) ON DELETE CASCADE
) ENGINE=InnoDB;
