-- 010_duty_letter_emails.sql
-- Log of duty letters emailed to staff (Invigilation Duties > Duty load > Email letters).
-- One row per send attempt; the latest row per roster + staff is the status shown on the page.
-- duties_hash fingerprints the person's duties at send time, so the page can flag letters whose
-- duties changed after they were emailed.

CREATE TABLE IF NOT EXISTS duty_letter_emails (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  roster_id INT UNSIGNED NOT NULL,
  staff_id INT UNSIGNED NOT NULL,
  email VARCHAR(160) NOT NULL,
  status ENUM('SENT','FAILED') NOT NULL,
  error VARCHAR(500) NULL,
  duties_hash CHAR(40) NOT NULL,
  duty_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  sent_by INT UNSIGNED NULL,
  sent_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_dle_roster_staff (roster_id, staff_id, id),
  CONSTRAINT fk_dle_roster FOREIGN KEY (roster_id) REFERENCES duty_rosters(id) ON DELETE CASCADE,
  CONSTRAINT fk_dle_staff FOREIGN KEY (staff_id) REFERENCES staff(id) ON DELETE CASCADE
) ENGINE=InnoDB;
