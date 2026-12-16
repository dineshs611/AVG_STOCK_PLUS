-- Branch-wise customer master migration for AGILAVETRI Billing
ALTER TABLE customers ADD COLUMN branch_id INT NULL AFTER id;
UPDATE customers c
JOIN (
  SELECT customer_id, SUBSTRING_INDEX(GROUP_CONCAT(branch_id ORDER BY paid_at, id), ',', 1) AS branch_id
  FROM payments
  WHERE customer_id IS NOT NULL AND branch_id IS NOT NULL
  GROUP BY customer_id
) x ON x.customer_id=c.id
SET c.branch_id=CAST(x.branch_id AS UNSIGNED)
WHERE c.branch_id IS NULL;
CREATE INDEX idx_customers_branch ON customers(branch_id);
