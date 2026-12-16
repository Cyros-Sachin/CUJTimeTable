-- 020_duty_remuneration_emails.sql
-- Log of remuneration forms ("Proforma for Invigilation Duties") emailed to staff whose duties are over
-- (Invigilation Duties > Remuneration). One row per send attempt; the latest row per roster + staff is
-- the status shown on the page. Same layout as duty_letter_emails, plus the amount on the form.

CREATE TABLE IF NOT EXISTS duty_remuneration_emails (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  roster_id INT UNSIGNED NOT NULL,
  staff_id INT UNSIGNED NOT NULL,
  email VARCHAR(160) NOT NULL,
  status ENUM('SENT','FAILED') NOT NULL,
  error VARCHAR(500) NULL,
  duties_hash CHAR(40) NOT NULL,
  duty_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  amount INT UNSIGNED NOT NULL DEFAULT 0,
  sent_by INT UNSIGNED NULL,
  sent_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_dre_roster_staff (roster_id, staff_id, id),
  CONSTRAINT fk_dre_roster FOREIGN KEY (roster_id) REFERENCES duty_rosters(id) ON DELETE CASCADE,
  CONSTRAINT fk_dre_staff FOREIGN KEY (staff_id) REFERENCES staff(id) ON DELETE CASCADE
) ENGINE=InnoDB;
