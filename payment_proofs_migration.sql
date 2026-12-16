-- Multi-proof support: run once in phpMyAdmin if the application cannot create tables automatically.
CREATE TABLE IF NOT EXISTS payment_proofs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  payment_id INT NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  method VARCHAR(20) NOT NULL,
  reference_no VARCHAR(120) NULL,
  proof_path VARCHAR(255) NULL,
  created_by INT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_payment_proofs_reference (reference_no),
  KEY idx_payment_proofs_payment (payment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
