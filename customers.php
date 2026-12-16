<?php
require_once __DIR__ . '/config.php';
login_required();
$branches=$pdo->query('SELECT * FROM branches WHERE active=1 ORDER BY branch_name')->fetchAll();
try { $customerCols=$pdo->query("SHOW COLUMNS FROM customers")->fetchAll(PDO::FETCH_COLUMN); if(!in_array('branch_id',$customerCols,true)){ $pdo->exec("ALTER TABLE customers ADD COLUMN branch_id INT NULL AFTER id"); $pdo->exec("UPDATE customers c JOIN (SELECT customer_id, SUBSTRING_INDEX(GROUP_CONCAT(branch_id ORDER BY paid_at, id), ',', 1) AS branch_id FROM payments WHERE customer_id IS NOT NULL AND branch_id IS NOT NULL GROUP BY customer_id) x ON x.customer_id=c.id SET c.branch_id=CAST(x.branch_id AS UNSIGNED) WHERE c.branch_id IS NULL"); try{$pdo->exec("ALTER TABLE customers ADD INDEX idx_customers_branch (branch_id)");}catch(Throwable $ignored){} } } catch(Throwable $e) {}
$selectedBranchId=is_main_admin()?(int)($_POST['branch_id']??$_GET['branch_id']??0):(int)($_SESSION['branch_id']??0);
login_required();

$msg = '';
$msgType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_customer') {
    check_csrf();

    $deleteId = (int)($_POST['customer_id'] ?? 0);

    if ($deleteId > 0) {
        try {
            if (is_main_admin()) {
                $s = $pdo->prepare('DELETE FROM customers WHERE id=? LIMIT 1');
                $s->execute([$deleteId]);
            } else {
                $s = $pdo->prepare('DELETE FROM customers WHERE id=? AND branch_id=? LIMIT 1');
                $s->execute([$deleteId, $selectedBranchId]);
            }

            if ($s->rowCount() > 0) {
                header('Location:customers.php?deleted=1');
                exit;
            }

            $msg = 'Customer not found.';
            $msgType = 'error';
        } catch (PDOException $e) {
            // Keep billing/payment data safe if the customer is referenced elsewhere.
            $msg = 'This customer cannot be deleted because billing or payment records are linked to this customer.';
            $msgType = 'error';
        }
    } else {
        $msg = 'Invalid customer selected.';
        $msgType = 'error';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') !== 'delete_customer') {
    check_csrf();

    $name    = trim($_POST['name'] ?? '');
    $phone   = trim($_POST['phone'] ?? '');
    $email   = trim($_POST['email'] ?? '');
    $address = trim($_POST['address'] ?? '');

    // Prevent duplicate customer creation.
    // Phone is the primary duplicate key when supplied.
    if ($phone !== '') {
        $normalizedPhone = normalize_customer_phone($phone);
        $s = $pdo->prepare(
            "SELECT id, customer_name, phone
             FROM customers
             WHERE branch_id = ?
             ORDER BY id ASC"
        );
        $s->execute([$selectedBranchId]);
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (normalize_customer_phone($row['phone'] ?? '') === $normalizedPhone) {
                $existing = $row;
                break;
            }
        }
    } else {
        // If phone is unavailable, use the full customer details
        // to avoid creating the exact same customer again.
        $s = $pdo->prepare(
            "SELECT id, customer_name
             FROM customers
             WHERE branch_id = ?
               AND LOWER(TRIM(customer_name)) = LOWER(?)
               AND LOWER(TRIM(COALESCE(email, ''))) = LOWER(?)
               AND LOWER(TRIM(COALESCE(address, ''))) = LOWER(?)
             LIMIT 1"
        );
        $s->execute([$selectedBranchId,$name, $email, $address]);
        $existing = $s->fetch();
    }

    if ($existing) {
        $msg = 'Customer already exists. Customer ID: ' .
               customer_display_code((int)$existing['id']);
        $msgType = 'error';
    } else {
        $code = 'TMP' . bin2hex(random_bytes(8));

        $s = $pdo->prepare(
            'INSERT INTO customers(customer_code,customer_name,phone,email,address,branch_id)
             VALUES(?,?,?,?,?,?)'
        );
        $s->execute([$code, $name, $phone, $email, $address, $selectedBranchId]);

        $newId = (int)$pdo->lastInsertId();

        $s = $pdo->prepare(
            'UPDATE customers SET customer_code=? WHERE id=?'
        );
        $s->execute([customer_display_code($newId), $newId]);

        header('Location:customers.php?added=1');
        exit;
    }
}

$q='%'.trim($_GET['q']??'').'%';
if (is_main_admin() && $selectedBranchId===0) {
    $s=$pdo->prepare("SELECT c.*,b.branch_name,b.branch_code FROM customers c LEFT JOIN branches b ON b.id=c.branch_id
    WHERE (CONVERT(c.customer_name USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci
       OR CONVERT(c.customer_code USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci
       OR CONVERT(CONCAT('AVG',LPAD(c.id+78600000,8,'0')) USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci
       OR CONVERT(c.phone USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci)
    ORDER BY c.id DESC");
    $s->execute([$q,$q,$q,$q]);
} else {
    $s=$pdo->prepare("SELECT c.*,b.branch_name,b.branch_code FROM customers c LEFT JOIN branches b ON b.id=c.branch_id
    WHERE c.branch_id = ? AND (CONVERT(c.customer_name USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci
       OR CONVERT(c.customer_code USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci
       OR CONVERT(CONCAT('AVG',LPAD(c.id+78600000,8,'0')) USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci
       OR CONVERT(c.phone USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci)
    ORDER BY c.id DESC");
    $s->execute([$selectedBranchId,$q,$q,$q,$q]);
}
$rows=$s->fetchAll();$title='Customers';require 'header.php';?><h1>Customers</h1><?php if(isset($_GET['added'])):?><p class="success">Customer added.</p><?php endif?><?php if(isset($_GET['deleted'])):?><p class="success">Customer deleted successfully.</p><?php endif?><?php if($msg!==''):?><p class="<?=e($msgType)?>"><?=e($msg)?></p><?php endif?><div class="grid"><section class="card"><h2>Add customer</h2><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><?php if(is_main_admin()):?><label>Branch<select name="branch_id" required><option value="">Select branch</option><?php foreach($branches as $b):?><option value="<?=$b['id']?>" <?=((int)$selectedBranchId===(int)$b['id'])?'selected':''?>><?=e($b['branch_name'] . ' (' . $b['branch_code'] . ')')?></option><?php endforeach?></select></label><?php else:?><p><b>Branch:</b> <?=e($_SESSION['branch_name']??'')?></p><input type="hidden" name="branch_id" value="<?=e($selectedBranchId)?>"><?php endif?><label>Name<input name="name" required></label><label>Phone<input name="phone" required></label><label>Email<input type="email" name="email"></label><label>Address<textarea name="address"></textarea></label><button>Save customer</button></form></section><section class="card"><h2>Customer list</h2><form method="get" style="display:flex;gap:8px;flex-wrap:wrap"><?php if(is_main_admin()): ?><select name="branch_id"><option value="0">All Active Branches – Total Data</option><?php foreach($branches as $b): ?><option value="<?=$b['id']?>" <?=($selectedBranchId===(int)$b['id'])?'selected':''?>><?=e($b['branch_name'] . ' (' . $b['branch_code'] . ')')?></option><?php endforeach; ?></select><?php endif; ?><input name="q" placeholder="Search name / phone / ID" value="<?=e($_GET['q']??'')?>"><button>Search</button></form><div class="scroll"><table><tr><th>Customer ID</th><th>Name</th><th>Phone</th><?php if(is_main_admin()): ?><th>Branch</th><?php endif; ?><th>Action</th></tr><?php foreach($rows as $r):?><tr><td><?=e(customer_display_code($r['id']))?></td><td><?=e($r['customer_name'])?></td><td><?=e($r['phone'])?></td><?php if(is_main_admin()): ?><td><?=e(($r['branch_name']??'').(($r['branch_code']??'')?' ('.$r['branch_code'].')':''))?></td><?php endif; ?><td><form method="post" style="display:inline" onsubmit="return confirm('Are you sure you want to delete this customer?');"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="delete_customer"><input type="hidden" name="customer_id" value="<?=e($r['id'])?>"><button type="submit" style="background:#dc3545;color:#fff;border:0;padding:6px 10px;border-radius:6px;cursor:pointer">Delete</button></form></td></tr><?php endforeach?></table></div></section></div><?php require 'footer.php';?>
