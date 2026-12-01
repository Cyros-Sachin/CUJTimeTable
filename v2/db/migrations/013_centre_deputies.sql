-- 013_centre_deputies.sql  (also: Superintendent of the whole examination, see the end)
-- One Deputy Superintendent per examination centre for the WHOLE exam cycle (the same person
-- every day), assigned by hand in Invigilation Duties > Deputy Superintendents.
-- Replaces the per-session DEPUTY duties of 012: those are converted (first deputy found per
-- centre) and removed from duty_assignments. Idempotent.

CREATE TABLE IF NOT EXISTS duty_centre_deputies (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  roster_id INT UNSIGNED NOT NULL,
  centre VARCHAR(60) NOT NULL,
  staff_id INT UNSIGNED NOT NULL,
  created_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_cd_centre (roster_id, centre),
  UNIQUE KEY uq_cd_staff (roster_id, staff_id),
  CONSTRAINT fk_cd_roster FOREIGN KEY (roster_id) REFERENCES duty_rosters(id) ON DELETE CASCADE,
  CONSTRAINT fk_cd_staff FOREIGN KEY (staff_id) REFERENCES staff(id),
  CONSTRAINT fk_cd_user FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB;

INSERT IGNORE INTO duty_centre_deputies (roster_id, centre, staff_id)
SELECT roster_id, centre, MIN(staff_id) FROM duty_assignments
WHERE role = 'DEPUTY' AND centre IS NOT NULL
GROUP BY roster_id, centre;

DELETE FROM duty_assignments WHERE role = 'DEPUTY';

-- Superintendent of the whole examination: one person per cycle, out of every duty.
SET @has_col = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'duty_rosters' AND column_name = 'superintendent_staff_id');
SET @ddl = IF(@has_col = 0, 'ALTER TABLE duty_rosters ADD COLUMN superintendent_staff_id INT UNSIGNED NULL AFTER exclude_own_department, ADD CONSTRAINT fk_roster_supdt FOREIGN KEY (superintendent_staff_id) REFERENCES staff(id) ON DELETE SET NULL', 'DO 0');
PREPARE add_supdt FROM @ddl;
EXECUTE add_supdt;
DEALLOCATE PREPARE add_supdt;
