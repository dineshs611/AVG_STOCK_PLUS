-- AGILAVETRI GROUPS: multiple payment proofs for one existing bill
-- Run this once in phpMyAdmin after selecting the billing database.
-- This adds a child table and does not modify OCR/UTR validation code.
CREATE TABLE IF NOT EXISTS payment_proofs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  payment_id BIGINT UNSIGNED NOT NULL,
  proof_amount DECIMAL(12,2) NOT NULL,
  reference_no VARCHAR(120) NOT NULL,
  proof_path VARCHAR(255) NOT NULL,
  ocr_status ENUM('verified','failed','pending') NOT NULL DEFAULT 'pending',
  ocr_text MEDIUMTEXT NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_payment_proofs_payment_id (payment_id),
  KEY idx_payment_proofs_reference_no (reference_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
