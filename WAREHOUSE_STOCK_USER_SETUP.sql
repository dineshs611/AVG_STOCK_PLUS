-- AGILAVETRI GROUPS - Warehouse Stock User role
-- Safe to run after the current database migration.
-- If users.role is already VARCHAR, no change is needed.

SET @role_type := (SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='role' LIMIT 1);

-- For ENUM-based users.role, add warehouse_stock while preserving existing values.
SET @sql := IF(@role_type LIKE 'enum(%' AND @role_type NOT LIKE '%''warehouse_stock''%',
  CONCAT('ALTER TABLE users MODIFY role ENUM(',
    REPLACE(REPLACE(SUBSTRING(@role_type,6,LENGTH(@role_type)-6), '''', ''''), ',', ','),
    ',''warehouse_stock'') NOT NULL DEFAULT ''staff'''),
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Warehouse users should be identified by role = warehouse_stock.
-- Assign the account to Head Office when creating it from Staff Management.
