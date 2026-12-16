-- Land Scheme manual incentive: one collection row per bill/payment.
-- Manual incentive is stored separately and linked to the original payment.
CREATE TABLE IF NOT EXISTS land_scheme_manual_payouts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  payment_id BIGINT UNSIGNED NOT NULL,
  payout_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  notes VARCHAR(500) NULL,
  created_by INT NULL,
  updated_by INT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL,
  UNIQUE KEY uq_land_scheme_payment (payment_id),
  KEY idx_land_scheme_payment (payment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Existing legacy wallet_manual_entries are automatically matched to the original
-- Land Scheme payment by branch + amount + date when branch_payout.php/dashboard loads.
-- No existing payment/bill is deleted or modified.
