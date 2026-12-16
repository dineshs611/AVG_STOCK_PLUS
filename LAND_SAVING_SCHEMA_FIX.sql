-- Land Saving backward-compatible schema repair.
-- The PHP module also performs this repair automatically on page load.
-- Run this file only if your MySQL user does not permit automatic ALTER TABLE.

ALTER TABLE land_saving_groups
  ADD COLUMN IF NOT EXISTS monthly_contribution DECIMAL(14,2) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS fixed_return_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS total_members TINYINT UNSIGNED NOT NULL DEFAULT 20,
  ADD COLUMN IF NOT EXISTS start_month DATE NOT NULL DEFAULT '2000-01-01',
  ADD COLUMN IF NOT EXISTS status ENUM('OPEN','ACTIVE','COMPLETED','CANCELLED') NOT NULL DEFAULT 'OPEN';

ALTER TABLE land_saving_members
  ADD COLUMN IF NOT EXISTS status ENUM('ACTIVE','WINNER','RETURN_PENDING','EXITED','REMOVED') NOT NULL DEFAULT 'ACTIVE',
  ADD COLUMN IF NOT EXISTS joined_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ADD COLUMN IF NOT EXISTS exited_at DATETIME NULL,
  ADD COLUMN IF NOT EXISTS exit_cycle TINYINT UNSIGNED NULL;

ALTER TABLE land_saving_cycles
  ADD COLUMN IF NOT EXISTS status ENUM('READY','WINNER_SELECTED','RETURN_PAID') NOT NULL DEFAULT 'READY',
  ADD COLUMN IF NOT EXISTS selected_at DATETIME NULL,
  ADD COLUMN IF NOT EXISTS return_paid_at DATETIME NULL,
  ADD COLUMN IF NOT EXISTS return_reference VARCHAR(120) NULL,
  ADD COLUMN IF NOT EXISTS selected_by INT NULL,
  ADD COLUMN IF NOT EXISTS return_paid_by INT NULL,
  ADD COLUMN IF NOT EXISTS notes VARCHAR(500) NULL;


-- Fixed monthly contribution + variable company return schedule.
CREATE TABLE IF NOT EXISTS land_saving_monthly_schedule (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  group_id INT UNSIGNED NOT NULL,
  cycle_no TINYINT UNSIGNED NOT NULL,
  cycle_month DATE NOT NULL,
  contribution_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  return_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  status ENUM('OPEN','LOCKED','COMPLETED') NOT NULL DEFAULT 'OPEN',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_land_month_schedule (group_id,cycle_no),
  KEY idx_land_month_group (group_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE land_saving_monthly_schedule
  ADD COLUMN IF NOT EXISTS return_amount DECIMAL(14,2) NOT NULL DEFAULT 0;

-- For older schedules, use the group's existing fixed return as the default return.
UPDATE land_saving_monthly_schedule s
JOIN land_saving_groups g ON g.id = s.group_id
SET s.return_amount = g.fixed_return_amount
WHERE s.return_amount = 0 AND g.fixed_return_amount > 0;
