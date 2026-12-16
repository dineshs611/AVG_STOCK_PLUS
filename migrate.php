<?php
require_once __DIR__ . '/config.php';
login_required();
if (!is_main_admin()) { http_response_code(403); exit('Main Admin access required.'); }

$messages = [];
function table_columns(PDO $pdo, string $table): array {
    $stmt = $pdo->query("SHOW COLUMNS FROM `$table`");
    return array_column($stmt->fetchAll(), 'Field');
}
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS branches (
        id INT AUTO_INCREMENT PRIMARY KEY,
        branch_name VARCHAR(100) NOT NULL,
        branch_code VARCHAR(12) NOT NULL UNIQUE,
        address TEXT NULL,
        phone VARCHAR(20) NULL,
        active TINYINT NOT NULL DEFAULT 1
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $messages[] = 'branches table is ready.';

    $pdo->exec("CREATE TABLE IF NOT EXISTS branch_receipt_counters (
        branch_id INT PRIMARY KEY,
        last_number INT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $messages[] = 'branch receipt counter table is ready.';

    $bcols = table_columns($pdo, 'branches');
    $stmt = $pdo->prepare("SELECT id FROM branches WHERE branch_code='HO' LIMIT 1");
    $stmt->execute();
    $head = $stmt->fetchColumn();
    if (!$head) {
        $stmt = $pdo->prepare("INSERT INTO branches(branch_name, branch_code) VALUES('Head Office','HO')");
        $stmt->execute();
        $head = (int)$pdo->lastInsertId();
        $messages[] = 'Created default Head Office branch (HO).';
    } else {
        $messages[] = 'Head Office branch (HO) already exists.';
    }

    $pcols = table_columns($pdo, 'payments');
    if (!in_array('branch_id', $pcols, true)) {
        $pdo->exec("ALTER TABLE payments ADD COLUMN branch_id INT NULL");
        $messages[] = 'Added payments.branch_id.';
    } else {
        $messages[] = 'payments.branch_id already exists.';
    }
    $pdo->exec("UPDATE payments SET branch_id=".(int)$head." WHERE branch_id IS NULL");
    $messages[] = 'Assigned old payment records to Head Office (HO).';

    $ucols = table_columns($pdo, 'users');
    if (!in_array('branch_id', $ucols, true)) {
        $pdo->exec("ALTER TABLE users ADD COLUMN branch_id INT NULL");
        $messages[] = 'Added users.branch_id.';
    } else {
        $messages[] = 'users.branch_id already exists.';
    }
    $ucols = table_columns($pdo, 'users');

    // Add full_name if this legacy schema uses a different set of user fields.
    if (!in_array('full_name', $ucols, true)) {
        $pdo->exec("ALTER TABLE users ADD COLUMN full_name VARCHAR(150) NULL");
        if (in_array('username', $ucols, true)) {
            $pdo->exec("UPDATE users SET full_name=username WHERE full_name IS NULL");
        }
        $messages[] = 'Added users.full_name (filled from username where possible).';
    }
    $ucols = table_columns($pdo, 'users');

    if (in_array('role', $ucols, true)) {
        $roleInfo = $pdo->query("SHOW COLUMNS FROM users LIKE 'role'")->fetch();
        if ($roleInfo && stripos((string)$roleInfo['Type'], 'enum(') === 0) {
            // Preserve common legacy roles while adding branch roles.
            $type = $roleInfo['Type'];
            preg_match_all("/'((?:\\\\'|[^'])*)'/", $type, $matches);
            $values = array_map(fn($v) => str_replace("\\\\'", "'", $v), $matches[1] ?? []);
            foreach (['admin','main_admin','branch_admin','staff'] as $role) {
                if (!in_array($role, $values, true)) $values[] = $role;
            }
            $enum = implode(',', array_map(fn($v) => $pdo->quote($v), $values));
            $pdo->exec("ALTER TABLE users MODIFY role ENUM($enum) NOT NULL DEFAULT 'staff'");
            $messages[] = 'Updated users.role options to support main_admin, branch_admin and staff.';
        } else {
            $messages[] = 'users.role exists and is not an ENUM; left it unchanged.';
        }
    } else {
        $pdo->exec("ALTER TABLE users ADD COLUMN role VARCHAR(30) NOT NULL DEFAULT 'staff'");
        $messages[] = 'Added users.role.';
    }

    $ucols = table_columns($pdo, 'users');
    if (in_array('active', $ucols, true)) {
        $messages[] = 'users.active already exists.';
    } else {
        $pdo->exec("ALTER TABLE users ADD COLUMN active TINYINT NOT NULL DEFAULT 1");
        $messages[] = 'Added users.active.';
    }

    // Collection hierarchy fields (idempotent: safe to open migrate.php more than once).
    $ucols = table_columns($pdo, 'users');
    if (!in_array('position', $ucols, true)) { $pdo->exec("ALTER TABLE users ADD COLUMN position VARCHAR(20) NULL DEFAULT NULL AFTER role"); $messages[] = 'Added users.position.'; }
    $ucols = table_columns($pdo, 'users');
    if (!in_array('reporting_abm_user_id', $ucols, true)) { $pdo->exec("ALTER TABLE users ADD COLUMN reporting_abm_user_id INT NULL DEFAULT NULL AFTER position"); $messages[] = 'Added users.reporting_abm_user_id.'; }

    $pcols = table_columns($pdo, 'payments');
    $paymentFields = [
        'collection_person_id' => "INT NULL DEFAULT NULL AFTER received_by",
        'collection_person_name' => "VARCHAR(150) NULL DEFAULT NULL AFTER collection_person_id",
        'collection_position' => "VARCHAR(20) NULL DEFAULT NULL AFTER collection_person_name",
        'reporting_abm_user_id' => "INT NULL DEFAULT NULL AFTER collection_position",
        'collection_reference' => "VARCHAR(120) NULL DEFAULT NULL AFTER reporting_abm_user_id"
    ];
    foreach ($paymentFields as $field => $definition) {
        if (!in_array($field, $pcols, true)) {
            $pdo->exec("ALTER TABLE payments ADD COLUMN `$field` $definition");
            $messages[] = "Added payments.$field.";
            $pcols[] = $field;
        }
    }

    $pdo->exec("INSERT IGNORE INTO branch_receipt_counters(branch_id,last_number) SELECT id,0 FROM branches");
    $messages[] = 'Receipt counters initialized.';

} catch (Throwable $e) {
    $messages[] = 'Migration stopped: '.$e->getMessage();
}
$title = 'Database Migration';
require 'header.php';
?>
<section class="card">
<h1>Branch Billing Database Check</h1>
<p>Review the result below. Existing payment rows are not deleted.</p>
<ul><?php foreach ($messages as $message): ?><li><?=e($message)?></li><?php endforeach; ?></ul>
<p><b>Security:</b> after successful migration, remove <code>migrate.php</code> from the project folder.</p>
<p><a class="button" href="staff.php">Create Branch Users</a> <a class="button" href="branches.php">Manage Branches</a></p>
</section>
<?php require 'footer.php'; ?>
