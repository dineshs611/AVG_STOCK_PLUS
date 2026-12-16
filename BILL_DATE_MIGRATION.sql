-- AGILAVETRI GROUPS: selectable Bill / Payment Date
-- Run this only if the hosting database user cannot auto-alter the table from payment.php.
ALTER TABLE payments ADD COLUMN bill_date DATE NULL AFTER paid_at;
UPDATE payments SET bill_date = DATE(paid_at) WHERE bill_date IS NULL;
