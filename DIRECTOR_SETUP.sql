CREATE TABLE IF NOT EXISTS director_branch_assignments (
  user_id INT NOT NULL,
  branch_id INT NOT NULL,
  assigned_by INT NULL,
  assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, branch_id),
  KEY idx_dba_branch (branch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
