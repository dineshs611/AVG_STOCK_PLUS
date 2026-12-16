<?php
require_once __DIR__ . '/config.php';
login_required();

function inventory_install(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_products (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
      sku VARCHAR(80) NOT NULL UNIQUE,
      barcode VARCHAR(100) NULL,
      product_name VARCHAR(190) NOT NULL,
      category VARCHAR(100) NOT NULL DEFAULT 'General',
      unit VARCHAR(30) NOT NULL DEFAULT 'pcs',
      cost_price DECIMAL(12,2) NOT NULL DEFAULT 0,
      selling_price DECIMAL(12,2) NOT NULL DEFAULT 0,
      gst_percent DECIMAL(5,2) NOT NULL DEFAULT 0,
      track_stock TINYINT(1) NOT NULL DEFAULT 1,
      active TINYINT(1) NOT NULL DEFAULT 1,
      created_by INT NULL,
      created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
      INDEX idx_inventory_product_name (product_name), INDEX idx_inventory_category (category)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $columnCheck = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='inventory_products' AND COLUMN_NAME='track_stock'")->fetchColumn();
    if (!(int)$columnCheck) $pdo->exec('ALTER TABLE inventory_products ADD COLUMN track_stock TINYINT(1) NOT NULL DEFAULT 1 AFTER gst_percent');
    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_stock (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
      branch_id INT NOT NULL,
      product_id INT UNSIGNED NOT NULL,
      quantity DECIMAL(14,3) NOT NULL DEFAULT 0,
      updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      UNIQUE KEY uq_inventory_branch_product (branch_id, product_id),
      INDEX idx_inventory_stock_product (product_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_stock_movements (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
      branch_id INT NOT NULL,
      product_id INT UNSIGNED NOT NULL,
      movement_type ENUM('OPENING','STOCK_IN','ADJUSTMENT','SALE','TRANSFER_IN','TRANSFER_OUT','SALE_VOID') NOT NULL,
      quantity_change DECIMAL(14,3) NOT NULL,
      unit_cost DECIMAL(12,2) NOT NULL DEFAULT 0,
      reference_type VARCHAR(40) NULL,
      reference_id BIGINT NULL,
      note VARCHAR(255) NULL,
      user_id INT NULL,
      created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      INDEX idx_inventory_movement_branch_date (branch_id, created_at),
      INDEX idx_inventory_movement_product (product_id), INDEX idx_inventory_movement_ref (reference_type, reference_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_sales (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
      sale_no VARCHAR(40) NULL UNIQUE,
      branch_id INT NOT NULL,
      customer_name VARCHAR(190) NULL,
      customer_phone VARCHAR(40) NULL,
      subtotal DECIMAL(14,2) NOT NULL DEFAULT 0,
      discount_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
      tax_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
      total_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
      payment_method ENUM('Cash','UPI/Bank','UPI','Card','Bank','Credit') NOT NULL DEFAULT 'Cash',
      notes VARCHAR(255) NULL,
      status ENUM('completed','void') NOT NULL DEFAULT 'completed',
      user_id INT NULL,
      created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      INDEX idx_inventory_sales_branch_date (branch_id, created_at), INDEX idx_inventory_sales_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Extend existing installations without removing historical payment-method values.
    $paymentType = $pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='inventory_sales' AND COLUMN_NAME='payment_method'")->fetchColumn();
    if ($paymentType && strpos((string)$paymentType, "'UPI/Bank'") === false) {
        $pdo->exec("ALTER TABLE inventory_sales MODIFY payment_method ENUM('Cash','UPI/Bank','UPI','Card','Bank','Credit') NOT NULL DEFAULT 'Cash'");
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_sale_items (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
      sale_id BIGINT UNSIGNED NOT NULL,
      product_id INT UNSIGNED NOT NULL,
      product_name VARCHAR(190) NOT NULL,
      sku VARCHAR(80) NOT NULL,
      quantity DECIMAL(14,3) NOT NULL,
      unit_price DECIMAL(12,2) NOT NULL,
      unit_cost DECIMAL(12,2) NOT NULL DEFAULT 0,
      gst_percent DECIMAL(5,2) NOT NULL DEFAULT 0,
      line_subtotal DECIMAL(14,2) NOT NULL,
      line_tax DECIMAL(14,2) NOT NULL DEFAULT 0,
      line_total DECIMAL(14,2) NOT NULL,
      INDEX idx_inventory_items_sale (sale_id), INDEX idx_inventory_items_product (product_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_transfers (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
      transfer_no VARCHAR(40) NULL UNIQUE,
      from_branch_id INT NOT NULL,
      to_branch_id INT NOT NULL,
      product_id INT UNSIGNED NOT NULL,
      quantity DECIMAL(14,3) NOT NULL,
      note VARCHAR(255) NULL,
      user_id INT NULL,
      created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      INDEX idx_inventory_transfer_date (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}
inventory_install($pdo);

function inventory_branches(PDO $pdo): array {
    return $pdo->query("SELECT id, branch_name, branch_code FROM branches WHERE active=1 ORDER BY branch_name")->fetchAll();
}
function inventory_is_admin(): bool { return function_exists('is_main_admin') ? is_main_admin() : in_array(($_SESSION['role'] ?? ''), ['admin','main_admin'], true); }
function inventory_is_warehouse_user(): bool { return function_exists('is_warehouse_stock_user') && is_warehouse_stock_user(); }
function inventory_require_warehouse_user(): void { if (!inventory_is_warehouse_user() && !inventory_is_admin()) { http_response_code(403); exit('Warehouse Stock access required.'); } }
function inventory_branch_id(): int {
    if (inventory_is_admin()) return (int)($_REQUEST['branch_id'] ?? $_SESSION['branch_id'] ?? 0);
    return (int)($_SESSION['branch_id'] ?? 0);
}
function inventory_require_branch(): int {
    $id = inventory_branch_id();
    if ($id < 1) throw new RuntimeException('Please select a branch.');
    if (!inventory_is_admin() && $id !== (int)($_SESSION['branch_id'] ?? 0)) throw new RuntimeException('You cannot access another branch.');
    return $id;
}
function inventory_flash_page(string $title, string $active = ''): void {
    $GLOBALS['title'] = $title;
    require __DIR__ . '/header.php';
    echo '<style>.inv-wrap{max-width:1400px;margin:20px auto;padding:0 14px}.inv-head{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}.inv-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:14px}.inv-card{background:#fff;border:1px solid #dce5f3;border-radius:14px;padding:18px;box-shadow:0 5px 18px #153b7020}.inv-card h2,.inv-card h3{margin-top:0;color:#163567}.inv-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;align-items:end}.inv-wrap label{display:block;font-weight:600;font-size:13px;color:#273c5d}.inv-wrap input,.inv-wrap select,.inv-wrap textarea{display:block;width:100%;box-sizing:border-box;margin-top:6px;padding:10px 11px;border:1px solid #cbd8ec;border-radius:8px;background:#fff;color:#14233e}.inv-btn{display:inline-block;background:#0866d7;color:#fff;border:0;border-radius:8px;padding:10px 15px;font-weight:700;text-decoration:none;cursor:pointer}.inv-btn.alt{background:#eaf2ff;color:#124a91}.inv-btn.green{background:#07856f}.inv-table-wrap{overflow:auto}.inv-table{border-collapse:collapse;width:100%;font-size:13px}.inv-table th{background:#eef4fc;color:#17396b;text-align:left;white-space:nowrap}.inv-table th,.inv-table td{padding:10px;border-bottom:1px solid #e1e8f2}.inv-alert{padding:12px;border-radius:9px;margin:12px 0;background:#e6f8ed;color:#166534}.inv-error{background:#fee2e2;color:#991b1b}.inv-muted{color:#667792;font-size:13px}.inv-actions{display:flex;gap:8px;flex-wrap:wrap}.inv-total{font-size:24px;font-weight:800;color:#0d4ca4}.inv-low{color:#b42318;font-weight:700}@media(max-width:700px){.inv-wrap{padding:0 8px}.inv-card{padding:13px}.inv-table th,.inv-table td{padding:8px}}</style><div class="inv-wrap">';
}
function inventory_end_page(): void { echo '</div>'; require __DIR__ . '/footer.php'; }
function inventory_escape($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function inventory_csrf_input(): string { return '<input type="hidden" name="csrf" value="'.inventory_escape(csrf()).'">'; }
function inventory_verify_post(): void { if ($_SERVER['REQUEST_METHOD'] === 'POST') check_csrf(); }
function inventory_stock_for_branch(PDO $pdo, int $branchId, int $productId, bool $lock = false): float {
    $sql = 'SELECT quantity FROM inventory_stock WHERE branch_id=? AND product_id=?'.($lock?' FOR UPDATE':'');
    $s=$pdo->prepare($sql); $s->execute([$branchId,$productId]); $v=$s->fetchColumn(); return $v===false?0.0:(float)$v;
}
function inventory_change_stock(PDO $pdo, int $branchId, int $productId, float $delta, string $type, float $unitCost=0, ?string $refType=null, ?int $refId=null, ?string $note=null): void {
    $s=$pdo->prepare('INSERT INTO inventory_stock (branch_id,product_id,quantity) VALUES (?,?,?) ON DUPLICATE KEY UPDATE quantity=quantity+VALUES(quantity)');
    $s->execute([$branchId,$productId,$delta]);
    $m=$pdo->prepare('INSERT INTO inventory_stock_movements (branch_id,product_id,movement_type,quantity_change,unit_cost,reference_type,reference_id,note,user_id) VALUES (?,?,?,?,?,?,?,?,?)');
    $m->execute([$branchId,$productId,$type,$delta,$unitCost,$refType,$refId,$note,(int)($_SESSION['uid']??0)]);
}
