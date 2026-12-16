<?php
require 'config.php';
login_required();

$isMainAdmin = is_main_admin();
$isBranchAdmin = (($_SESSION['role'] ?? '') === 'branch_admin');
if (!$isMainAdmin && !$isBranchAdmin) {
    http_response_code(403);
    exit('Admin access required.');
}
$myBranchId = current_branch_id();
if ($isBranchAdmin && $myBranchId < 1) {
    http_response_code(403);
    exit('Your account has no branch assigned. Ask Main Admin to assign a branch.');
}

$msg = '';

// Main Admin can choose exactly which application pages this user may access.
// Existing billing/cashier logic is unchanged; this only adds per-user page access.
$permissionOptions = [
    'dashboard' => 'Dashboard',
    'billing' => 'New Payment / Bill',
    'old_bills' => 'Old Bills / Reprint',
    'customers' => 'Customers',
    'cash_approval' => 'Cash Approval / Verification',
    'wallet' => 'Wallet',
    'so_wallet' => 'SO Commission Wallet',
    'reports' => 'Reports',
    'branches' => 'Branches',
    'staff' => 'Staff Management',
    'directory' => 'ABM / SO Directory',
    'product_sales' => 'Product Sales',
    'product_management' => 'Product Management',
    'land_saving' => 'Land Saving Scheme',
    'gold_coin' => 'Gold Coin Saving',
    'gold_monthly' => 'Gold Monthly Card',
    'branch_incentive' => 'Branch Incentive / Payout',
    'branch_head_setup' => 'Branch Head Setup',
    'director_setup' => 'Director Setup',
    'approval_requests' => 'Approval Requests',
];

// Create the permission table automatically if it is missing.
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS user_page_permissions (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        user_id INT NOT NULL,
        page_key VARCHAR(60) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_user_page_permission (user_id, page_key),
        KEY idx_user_page_permissions_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
} catch (Throwable $e) {
    // Keep the existing user-management page working even if the migration cannot run.
}

$editId = (int)($_GET['edit'] ?? 0);
$edit = null;
$editPermissions = [];

if ($isMainAdmin) {
    $branches = $pdo->query('SELECT * FROM branches ORDER BY active DESC, branch_name')->fetchAll();
} else {
    $s = $pdo->prepare('SELECT * FROM branches WHERE id=? AND active=1');
    $s->execute([$myBranchId]);
    $branches = $s->fetchAll();
}

// Cashier branch assignments are managed by Main Admin and have no fixed count limit.
$cashierAssignedBranchIds = [];
if ($editId > 0) {
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS cashier_branch_assignments (
            user_id INT NOT NULL,
            branch_id INT NOT NULL,
            assigned_by INT NULL,
            assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, branch_id),
            KEY idx_cba_user (user_id),
            KEY idx_cba_branch (branch_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $ca = $pdo->prepare('SELECT branch_id FROM cashier_branch_assignments WHERE user_id=? ORDER BY branch_id');
        $ca->execute([$editId]);
        $cashierAssignedBranchIds = array_map('intval', $ca->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) {
        $cashierAssignedBranchIds = [];
    }
}

function saveCashierBranches(PDO $pdo, int $userId, array $rawBranchIds, int $assignedBy): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS cashier_branch_assignments (
        user_id INT NOT NULL,
        branch_id INT NOT NULL,
        assigned_by INT NULL,
        assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, branch_id),
        UNIQUE KEY uq_cashier_branch (branch_id),
        KEY idx_cba_user (user_id),
        KEY idx_cba_branch (branch_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    try { $pdo->exec("ALTER TABLE cashier_branch_assignments DROP INDEX uq_cashier_branch"); } catch (Throwable $ignored) {}
    $ids = array_values(array_unique(array_filter(array_map('intval', $rawBranchIds), static fn($v) => $v > 0)));
    if ($ids) {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $q = $pdo->prepare("SELECT id FROM branches WHERE active=1 AND id IN ($ph) ORDER BY id");
        $q->execute($ids);
        $ids = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    }
    $pdo->beginTransaction();
    try {
        $del = $pdo->prepare('DELETE FROM cashier_branch_assignments WHERE user_id=?');
        $del->execute([$userId]);
        if ($ids) {
            $ins = $pdo->prepare('INSERT INTO cashier_branch_assignments (user_id,branch_id,assigned_by) VALUES(?,?,?)');
            foreach ($ids as $branchId) {
                // Multiple cashiers may be assigned to the same branch.
                $ins->execute([$userId, $branchId, $assignedBy]);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $action = $_POST['action'] ?? 'save';
    if ($action === 'save') {
        $id = (int)($_POST['id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        $requestedRole = strtolower(trim((string)($_POST['role'] ?? 'staff')));
        $allowedRoles = ['staff','cashier','branch_admin','branch_head','director','warehouse_stock'];
        $role = $isMainAdmin && in_array($requestedRole, $allowedRoles, true) ? $requestedRole : 'staff';
        $requestedPermissions = $isMainAdmin
            ? array_values(array_unique(array_intersect(array_keys($permissionOptions), array_map('strval', $_POST['permissions'] ?? []))))
            : [];
        $branchId = $isMainAdmin ? (int)($_POST['branch_id'] ?? 0) : $myBranchId;
        $active = isset($_POST['active']) ? 1 : 0;
        $position = trim($_POST['position'] ?? '');
        $allowedPositions = ['SO','ABM','BM','GM','RM','CMO','Director','Cashier'];
        if (!in_array($position, $allowedPositions, true)) $position = '';
        $reportingAbmId = $position === 'SO' ? (int)($_POST['reporting_abm_user_id'] ?? 0) : 0;

        if (!$name || !$username || !$branchId || ($position === 'SO' && !$reportingAbmId) ||
            ($id === 0 && strlen($password) < 6) ||
            ($password !== '' && strlen($password) < 6)) {
            $msg = 'Enter name, username, branch, position, an ABM for SO staff, and a password of at least 6 characters when creating/changing password.';
        } else {
            try {
                // A username is unique across users, but when editing an existing account
                // its own row must be excluded from the duplicate check.
                $duplicate = $pdo->prepare('SELECT id FROM users WHERE username=? AND id<>? LIMIT 1');
                $duplicate->execute([$username, $id]);
                if ($duplicate->fetchColumn()) {
                    $msg = 'This username is already used by another account. Enter a different username.';
                }

                $check = $pdo->prepare('SELECT id FROM branches WHERE id=?' . ($isBranchAdmin ? ' AND active=1' : ''));
                $check->execute([$branchId]);
                if ($msg !== '') {
                    // Keep the form open and do not write any data.
                } elseif (!$check->fetch()) {
                    $msg = 'Selected branch was not found or is inactive.';
                } elseif ($position === 'SO' && (function() use ($pdo, $reportingAbmId, $branchId, $isBranchAdmin) {
                    $abmCheck = $pdo->prepare("SELECT id FROM users WHERE id=? AND active=1 AND position='ABM' AND role NOT IN ('admin','main_admin')" . ($isBranchAdmin ? ' AND branch_id=?' : ''));
                    $params = [$reportingAbmId]; if ($isBranchAdmin) $params[] = $branchId;
                    $abmCheck->execute($params); return !$abmCheck->fetchColumn();
                })()) {
                    $msg = 'Select an active ABM account' . ($isBranchAdmin ? ' from your branch.' : '.') ;
                } else {
                    if ($id) {
                        $owner = $pdo->prepare('SELECT id, role, branch_id FROM users WHERE id=?');
                        $owner->execute([$id]);
                        $target = $owner->fetch();
                        if (!$target ||
                            in_array(($target['role'] ?? ''), ['admin', 'main_admin'], true) ||
                            ($isBranchAdmin && ((int)$target['branch_id'] !== $myBranchId || ($target['role'] ?? '') !== 'staff'))) {
                            $msg = 'You do not have permission to edit this account.';
                        } else {
                            if ($password !== '') {
                                $stmt = $pdo->prepare('UPDATE users SET full_name=?, username=?, password_hash=?, role=?, branch_id=?, active=?, position=?, reporting_abm_user_id=? WHERE id=?');
                                $stmt->execute([$name, $username, password_hash($password, PASSWORD_DEFAULT), $role, $branchId, $active, $position ?: null, $reportingAbmId ?: null, $id]);
                            } else {
                                $stmt = $pdo->prepare('UPDATE users SET full_name=?, username=?, role=?, branch_id=?, active=?, position=?, reporting_abm_user_id=? WHERE id=?');
                                $stmt->execute([$name, $username, $role, $branchId, $active, $position ?: null, $reportingAbmId ?: null, $id]);
                            }
                            saveCashierBranches($pdo, $id, $role === 'cashier' ? ($_POST['cashier_branch_ids'] ?? []) : [], (int)$_SESSION['uid']);
                            if ($isMainAdmin) {
                                $pdo->prepare('DELETE FROM user_page_permissions WHERE user_id=?')->execute([$id]);
                                if ($requestedPermissions) {
                                    $permInsert = $pdo->prepare('INSERT INTO user_page_permissions (user_id,page_key) VALUES(?,?)');
                                    foreach ($requestedPermissions as $pageKey) $permInsert->execute([$id, $pageKey]);
                                }
                            }
                            if (function_exists('audit_log')) {
                                audit_log('Staff Management', 'USER_UPDATED', 'User', (string)$id, [
                                    'full_name' => $target['full_name'] ?? null,
                                    'role' => $target['role'] ?? null,
                                    'branch_id' => $target['branch_id'] ?? null
                                ], [
                                    'full_name' => $name,
                                    'role' => $role,
                                    'branch_id' => $branchId,
                                    'position' => $position ?: null,
                                    'reporting_abm_user_id' => $reportingAbmId ?: null,
                                    'active' => $active
                                ], 'Staff account updated by authorized user.');
                            }
                            $msg = $role === 'cashier' ? 'Cashier updated and branch access saved.' : 'User details updated.';
                        }
                    } else {
                        $stmt = $pdo->prepare('INSERT INTO users(username,password_hash,full_name,role,branch_id,active,position,reporting_abm_user_id) VALUES(?,?,?,?,?,?,?,?)');
                        $stmt->execute([$username, password_hash($password, PASSWORD_DEFAULT), $name, $role, $branchId, $active, $position ?: null, $reportingAbmId ?: null]);
                        $newUserId = (int)$pdo->lastInsertId();
                        saveCashierBranches($pdo, $newUserId, $role === 'cashier' ? ($_POST['cashier_branch_ids'] ?? []) : [], (int)$_SESSION['uid']);
                        if ($isMainAdmin && $requestedPermissions) {
                            $permInsert = $pdo->prepare('INSERT INTO user_page_permissions (user_id,page_key) VALUES(?,?)');
                            foreach ($requestedPermissions as $pageKey) $permInsert->execute([$newUserId, $pageKey]);
                        }
                        if (function_exists('audit_log')) {
                            audit_log('Staff Management', 'USER_CREATED', 'User', (string)$newUserId, null, [
                                'full_name' => $name,
                                'username' => $username,
                                'role' => $role,
                                'branch_id' => $branchId,
                                'position' => $position ?: null,
                                'reporting_abm_user_id' => $reportingAbmId ?: null,
                                'active' => $active
                            ], 'Staff account created by authorized user.');
                        }
                        $msg = $role === 'cashier' ? 'Cashier created and branch access saved.' : 'User created successfully for ' . ($branches[0]['branch_name'] ?? 'selected branch') . '.';
                    }
                }
            } catch (Throwable $e) {
                // The real SQL error is written to the server log for diagnosis.
                // Do not expose SQL details, credentials, or schema information to browser users.
                error_log('AVG STOCK PLUS staff.php save failed for user ID ' . (int)$id . ': ' . $e->getMessage());
                $msg = 'Could not save user. Please check the PHP error log for the exact database error. No password or database credentials are displayed here.';
            }
        }
    }

    if ($action === 'assign_team') {
        $teamBranchId = $isMainAdmin ? (int)($_POST['team_branch_id'] ?? 0) : $myBranchId;
        $abmId = (int)($_POST['team_abm_id'] ?? 0);
        $soIds = array_values(array_unique(array_filter(array_map('intval', $_POST['so_ids'] ?? []))));
        try {
            $branchCheck = $pdo->prepare('SELECT id FROM branches WHERE id=? AND active=1');
            $branchCheck->execute([$teamBranchId]);
            $abmCheck = $pdo->prepare("SELECT id FROM users WHERE id=? AND active=1 AND position='ABM' AND branch_id=? AND role NOT IN ('admin','main_admin')");
            $abmCheck->execute([$abmId, $teamBranchId]);
            if (!$branchCheck->fetchColumn() || !$abmCheck->fetchColumn()) {
                $msg = 'Select an active ABM from the selected branch.';
            } else {
                $pdo->beginTransaction();
                // Remove this ABM's previous assignments in this branch, then save the checked SO team.
                $clear = $pdo->prepare("UPDATE users SET reporting_abm_user_id=NULL WHERE position='SO' AND branch_id=? AND reporting_abm_user_id=?");
                $clear->execute([$teamBranchId, $abmId]);
                $validSo = $pdo->prepare("SELECT id FROM users WHERE id=? AND active=1 AND position='SO' AND branch_id=? AND role NOT IN ('admin','main_admin')");
                $assign = $pdo->prepare("UPDATE users SET reporting_abm_user_id=? WHERE id=? AND position='SO' AND branch_id=?");
                foreach ($soIds as $soId) {
                    $validSo->execute([$soId, $teamBranchId]);
                    if ($validSo->fetchColumn()) $assign->execute([$abmId, $soId, $teamBranchId]);
                }
                $pdo->commit();
                $msg = 'ABM team assignments saved successfully.';
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $msg = 'Could not save ABM team. Check the database migration and try again.';
        }
    }

    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT id, role, branch_id, full_name FROM users WHERE id=?');
        $stmt->execute([$id]);
        $target = $stmt->fetch();

        if (!$target ||
            $id === (int)($_SESSION['uid'] ?? 0) ||
            in_array(($target['role'] ?? ''), ['admin', 'main_admin'], true) ||
            ($isBranchAdmin && ((int)$target['branch_id'] !== $myBranchId || ($target['role'] ?? '') !== 'staff'))) {
            $msg = 'You do not have permission to delete this account.';
        } else {
            try {
                // Keep billing history intact: do not permanently delete a user referenced by a payment.
                $paymentCheck = $pdo->prepare(
                    'SELECT COUNT(*) FROM payments
                     WHERE received_by=? OR collection_person_id=? OR reporting_abm_user_id=?'
                );
                $paymentCheck->execute([$id, $id, $id]);
                $hasPayments = (int)$paymentCheck->fetchColumn() > 0;

                $teamCheck = $pdo->prepare(
                    "SELECT COUNT(*) FROM users WHERE reporting_abm_user_id=? AND id<>?"
                );
                $teamCheck->execute([$id, $id]);
                $hasReports = (int)$teamCheck->fetchColumn() > 0;

                if ($hasPayments) {
                    $msg = 'Cannot permanently delete ' . $target['full_name'] . ' because billing history refers to this account. Use Deactivate to preserve old receipts and reports.';
                } elseif ($hasReports) {
                    $msg = 'Cannot delete this account while SO employees report to it. Reassign those employees first.';
                } else {
                    $delete = $pdo->prepare('DELETE FROM users WHERE id=?');
                    $delete->execute([$id]);
                    try { $pdo->prepare('DELETE FROM user_page_permissions WHERE user_id=?')->execute([$id]); } catch (Throwable $ignoredPermissionsDelete) {}
                    $msg = $delete->rowCount() ? 'Staff account permanently deleted.' : 'Staff account was not deleted.';
                }
            } catch (Throwable $e) {
                $msg = 'Could not delete this account. If it has billing history, use Deactivate to preserve receipts and reports.';
            }
        }
    }

    if ($action === 'toggle') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT id, role, branch_id FROM users WHERE id=?');
        $stmt->execute([$id]);
        $target = $stmt->fetch();
        if (!$target ||
            $id === (int)($_SESSION['uid'] ?? 0) ||
            in_array(($target['role'] ?? ''), ['admin', 'main_admin'], true) ||
            ($isBranchAdmin && ((int)$target['branch_id'] !== $myBranchId || ($target['role'] ?? '') !== 'staff'))) {
            $msg = 'You do not have permission to change this account status.';
        } else {
            $stmt = $pdo->prepare('UPDATE users SET active=IF(active=1,0,1) WHERE id=?');
            $stmt->execute([$id]);
            $msg = 'User status updated.';
        }
    }
}

if ($editId) {
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id=?');
    $stmt->execute([$editId]);
    $edit = $stmt->fetch();
    if ($edit && $isMainAdmin) {
        try {
            $permStmt = $pdo->prepare('SELECT page_key FROM user_page_permissions WHERE user_id=?');
            $permStmt->execute([$editId]);
            $editPermissions = $permStmt->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            $editPermissions = [];
        }
    }
    if (!$edit ||
        in_array(($edit['role'] ?? ''), ['admin', 'main_admin'], true) ||
        ($isBranchAdmin && ((int)$edit['branch_id'] !== $myBranchId || ($edit['role'] ?? '') !== 'staff'))) {
        $msg = 'User not found or you do not have permission to edit this account.';
        $edit = null;
    }
}

if ($edit && ($edit['role'] ?? '') === 'cashier') {
    try {
        $ca = $pdo->prepare('SELECT branch_id FROM cashier_branch_assignments WHERE user_id=? ORDER BY branch_id');
        $ca->execute([(int)$edit['id']]);
        $cashierAssignedBranchIds = array_map('intval', $ca->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) { $cashierAssignedBranchIds = []; }
}

if ($isMainAdmin) {
    $users = $pdo->query('SELECT u.id,u.full_name,u.username,u.role,u.position,u.reporting_abm_user_id,u.active,u.branch_id,b.branch_name,b.branch_code,abm.full_name AS abm_name FROM users u LEFT JOIN branches b ON b.id=u.branch_id LEFT JOIN users abm ON abm.id=u.reporting_abm_user_id ORDER BY u.id DESC')->fetchAll();
} else {
    $stmt = $pdo->prepare("SELECT u.id,u.full_name,u.username,u.role,u.position,u.reporting_abm_user_id,u.active,u.branch_id,b.branch_name,b.branch_code,abm.full_name AS abm_name FROM users u LEFT JOIN branches b ON b.id=u.branch_id LEFT JOIN users abm ON abm.id=u.reporting_abm_user_id WHERE u.branch_id=? AND u.role NOT IN ('admin','main_admin') ORDER BY u.id DESC");
    $stmt->execute([$myBranchId]);
    $users = $stmt->fetchAll();
}

$abmStmt = $pdo->prepare("SELECT id,full_name,username FROM users WHERE active=1 AND position='ABM' AND role NOT IN ('admin','main_admin') AND (?=1 OR branch_id=?) ORDER BY full_name");
$abmStmt->execute([$isMainAdmin ? 1 : 0, $myBranchId]);
$abmUsers = $abmStmt->fetchAll();
$teamBranchId = $isMainAdmin ? (int)($_GET['team_branch_id'] ?? ($branches[0]['id'] ?? 0)) : $myBranchId;
$teamBranchId = $isMainAdmin ? $teamBranchId : $myBranchId;
$teamAbmStmt = $pdo->prepare("SELECT id,full_name,username FROM users WHERE active=1 AND position='ABM' AND branch_id=? AND role NOT IN ('admin','main_admin') ORDER BY full_name");
$teamAbmStmt->execute([$teamBranchId]);
$teamAbms = $teamAbmStmt->fetchAll();
$teamSoStmt = $pdo->prepare("SELECT id,full_name,username,reporting_abm_user_id FROM users WHERE active=1 AND position='SO' AND branch_id=? AND role NOT IN ('admin','main_admin') ORDER BY full_name");
$teamSoStmt->execute([$teamBranchId]);
$teamSos = $teamSoStmt->fetchAll();
$title = $isBranchAdmin ? 'Branch Staff' : 'Branch Users';
require 'header.php';
?>
<style>.inline-form{display:inline-block;margin:0 0 0 4px}.inline-form button.danger{background:#c62828;color:#fff;border:0;border-radius:5px;padding:6px 9px;cursor:pointer}.inline-form button.danger:hover{background:#9f1d1d}</style>
<div class="grid">
<section class="card">
<h1><?=$edit ? 'Edit Staff User' : ($isBranchAdmin ? 'Create Staff User' : 'Create Branch User')?></h1>
<p><?=e($msg)?></p>
<?php if ($isBranchAdmin): ?><p class="hint">Branch: <?=e($_SESSION['branch_name'] ?? 'Your Branch')?> (<?=e($_SESSION['branch_code'] ?? '')?>). New staff will be assigned to this branch automatically.</p><?php endif; ?>
<form method="post">
<input type="hidden" name="csrf" value="<?=e(csrf())?>">
<input type="hidden" name="action" value="save">
<input type="hidden" name="id" value="<?=e($edit['id'] ?? 0)?>">
<label>Employee / user name<input name="name" value="<?=e($edit['full_name'] ?? '')?>" required></label>
<label>Username (unique)<input name="username" value="<?=e($edit['username'] ?? '')?>" required autocomplete="off"></label>
<label>Password <?=$edit ? '(leave blank to keep current password)' : '(minimum 6 characters)'?><input type="password" name="password" <?=$edit ? '' : 'required minlength="6"'?> minlength="6" autocomplete="new-password"></label>
<?php if ($isMainAdmin): ?>
<label>Primary branch<select name="branch_id" id="primary_branch_id" required><option value="">Select branch</option><?php foreach ($branches as $b): ?><option value="<?=$b['id']?>" <?=((int)($edit['branch_id'] ?? 0)===(int)$b['id'])?'selected':''?>><?=e($b['branch_name'].' ('.$b['branch_code'].')'.(!$b['active']?' - Inactive':''))?></option><?php endforeach; ?></select></label>
<label>Access type<select name="role" id="access_role"><option value="staff" <?=($edit['role'] ?? 'staff')==='staff'?'selected':''?>>Branch Staff — billing only</option><option value="cashier" <?=($edit['role'] ?? '')==='cashier'?'selected':''?>>Cashier — Cash Approval for assigned branches</option><option value="branch_admin" <?=($edit['role'] ?? '')==='branch_admin'?'selected':''?>>Branch Admin — branch operations</option><option value="branch_head" <?=($edit['role'] ?? '')==='branch_head'?'selected':''?>>Branch Head — assigned branches</option><option value="director" <?=($edit['role'] ?? '')==='director'?'selected':''?>>Director — assigned branches only</option><option value="warehouse_stock" <?=($edit['role'] ?? '')==='warehouse_stock'?'selected':''?>>Warehouse Stock — Central Godown & branch transfers</option></select></label>

<div class="card" style="margin:12px 0;padding:14px;background:#f7faff;border:1px solid #d7def0">
  <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:10px">
    <div>
      <h3 style="margin:0 0 4px">User Page Access Permissions</h3>
      <p class="hint" style="margin:0">Main Admin can select exactly which pages this user can access.</p>
    </div>
    <div style="display:flex;gap:6px;flex-wrap:wrap">
      <button type="button" id="permission-select-all" style="padding:6px 10px;border:0;border-radius:6px;background:#1976d2;color:#fff;cursor:pointer">Select All</button>
      <button type="button" id="permission-clear-all" style="padding:6px 10px;border:0;border-radius:6px;background:#e53935;color:#fff;cursor:pointer">Clear All</button>
    </div>
  </div>
  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:8px">
  <?php foreach ($permissionOptions as $pageKey => $pageLabel): ?>
    <label style="display:flex;align-items:center;gap:8px;padding:9px 10px;border:1px solid #e2e8f0;border-radius:7px;background:#fff;cursor:pointer">
      <input type="checkbox" class="user-permission-check" name="permissions[]" value="<?=e($pageKey)?>" <?=in_array($pageKey, $editPermissions, true)?'checked':''?> style="width:17px;height:17px">
      <span><?=e($pageLabel)?></span>
    </label>
  <?php endforeach; ?>
  </div>
</div>

<div id="cashier-branch-access" style="display:<?=($edit['role'] ?? '')==='cashier'?'block':'none'?>;margin:10px 0;padding:14px;border:1px solid #d7def0;border-radius:10px;background:#f8fbff">
<div style="display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:10px">
  <b>Cashier Branch Access</b>
  <span id="cashier-selected-count" style="font-size:12px;font-weight:700;color:#1769aa">0 branches selected</span>
</div>
<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:10px">
  <button type="button" id="cashier-select-all" style="padding:6px 10px;border:0;border-radius:6px;background:#1976d2;color:#fff;cursor:pointer">Select All</button>
  <button type="button" id="cashier-clear-all" style="padding:6px 10px;border:0;border-radius:6px;background:#e53935;color:#fff;cursor:pointer">Clear All</button>
  <input type="text" id="cashier-branch-search" placeholder="Search branch name / code..." style="flex:1;min-width:220px;padding:7px 10px;border:1px solid #cbd5e1;border-radius:6px">
</div>
<div id="cashier-branch-list" style="max-height:320px;overflow:auto;border:1px solid #d7def0;border-radius:8px;background:#fff;padding:8px">
<?php foreach ($branches as $b): ?>
  <label class="cashier-branch-item" data-search="<?=e(strtolower($b['branch_name'].' '.$b['branch_code']))?>" style="display:flex;align-items:center;gap:9px;padding:8px 10px;border-bottom:1px solid #eef2f7;cursor:pointer">
    <input type="checkbox" class="cashier-branch-check" name="cashier_branch_ids[]" value="<?=$b['id']?>" <?=in_array((int)$b['id'],$cashierAssignedBranchIds,true)?'checked':''?> style="width:17px;height:17px">
    <span><?=e($b['branch_name'].' ('.$b['branch_code'].')')?></span>
  </label>
<?php endforeach; ?>
</div>
<p class="hint" style="margin-bottom:0">Main Admin can select <b>any number of branches</b> for this Cashier. There is <b>no 20-branch limit</b>. Click the checkbox beside each branch; no Ctrl key is required. Only selected branches will appear in Cash Approval.</p>
</div>
<?php else: ?>
<input type="hidden" name="branch_id" value="<?=$myBranchId?>">
<input type="hidden" name="role" value="staff">
<p><b>Access type:</b> Branch Staff — billing only</p>
<?php endif; ?>
<label>Position<select name="position" id="position" required><option value="">Select position</option><?php foreach (['SO','ABM','BM','GM','RM','CMO','Director','Cashier'] as $pos): ?><option value="<?=e($pos)?>" <?=($edit['position'] ?? '')===$pos?'selected':''?>><?=e($pos)?></option><?php endforeach; ?></select></label>
<label id="abm-assignment">Reporting ABM (required for SO)<select name="reporting_abm_user_id" id="reporting_abm_user_id"><option value="">Select ABM</option><?php foreach ($abmUsers as $abm): ?><option value="<?=$abm['id']?>" <?=((int)($edit['reporting_abm_user_id'] ?? 0)===(int)$abm['id'])?'selected':''?>><?=e($abm['full_name'].' ('.$abm['username'].')')?></option><?php endforeach; ?></select></label>
<label class="checkbox-label"><input type="checkbox" name="active" value="1" <?=!$edit || !empty($edit['active']) ? 'checked' : ''?>> Account active</label>
<button type="submit"><?=$edit ? 'Update User' : ($isBranchAdmin ? 'Create Staff User' : 'Create Branch User')?></button>
<?php if ($edit): ?> <a class="button" href="staff.php">Cancel</a><?php endif; ?>
</form>
</section>
<section class="card">
<h2>ABM Team Assignment</h2>
<p class="hint">Choose an ABM and manually tick the SO employees reporting to that ABM. Main Admin can manage any active branch; Branch Admin can manage only their own branch.</p>
<form method="get" class="inline-form" style="margin-bottom:12px">
<?php if ($isMainAdmin): ?><label>Branch<select name="team_branch_id" onchange="this.form.submit()" required><?php foreach ($branches as $b): ?><option value="<?=$b['id']?>" <?=((int)$teamBranchId===(int)$b['id'])?'selected':''?>><?=e($b['branch_name'].' ('.$b['branch_code'].')')?></option><?php endforeach; ?></select></label><?php endif; ?>
</form>
<form method="post">
<input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="assign_team">
<input type="hidden" name="team_branch_id" value="<?=$teamBranchId?>">
<label>ABM<select name="team_abm_id" required><option value="">Select ABM</option><?php foreach ($teamAbms as $abm): ?><option value="<?=$abm['id']?>"><?=e($abm['full_name'].' ('.$abm['username'].')')?></option><?php endforeach; ?></select></label>
<p><b>SO employees</b></p>
<?php if (!$teamAbms): ?><p class="error">No active ABM found in this branch. Create an ABM account first and set Position = ABM.</p><?php elseif (!$teamSos): ?><p class="hint">No active SO accounts in this branch yet. Create SO accounts first.</p><?php else: ?>
<div class="scroll"><table><tr><th>Select</th><th>SO Name</th><th>Username</th><th>Currently assigned ABM</th></tr>
<?php foreach ($teamSos as $so): ?><tr><td><input type="checkbox" class="team-so-check" name="so_ids[]" value="<?=$so['id']?>" data-current-abm="<?=e($so['reporting_abm_user_id'] ?? 0)?>"></td><td><?=e($so['full_name'])?></td><td><?=e($so['username'])?></td><td><?php $currentAbm = ''; foreach ($teamAbms as $a) { if ((int)$a['id']===(int)($so['reporting_abm_user_id'] ?? 0)) { $currentAbm=$a['full_name']; break; } } ?><?=e($currentAbm ?: 'Not assigned / another ABM')?></td></tr><?php endforeach; ?></table></div>
<p class="hint">Saving replaces the selected ABM's current SO list in this branch with the checked employees. SOs assigned to another ABM are moved only when checked here.</p>
<?php endif; ?>
<button type="submit" <?=!$teamAbms || !$teamSos ? 'disabled' : ''?>>Save ABM Team</button>
</form>
<script>const teamAbmSelect=document.querySelector('select[name=team_abm_id]');function syncTeamChecks(){if(!teamAbmSelect)return;document.querySelectorAll('.team-so-check').forEach(cb=>{cb.checked=cb.dataset.currentAbm===teamAbmSelect.value&&teamAbmSelect.value!=='';});}if(teamAbmSelect){teamAbmSelect.addEventListener('change',syncTeamChecks);syncTeamChecks();}</script>
</section>
<section class="card">
<h2><?=$isBranchAdmin ? 'Staff in my branch' : 'All branch accounts'?></h2>
<div class="scroll staff-accounts-horizontal"><table><tr><th>Name</th><th>Username</th><th>Position</th><th>Reporting ABM</th><th>Role</th><th>Branch</th><th>Status</th><th>Actions</th></tr>
<?php foreach ($users as $u): ?><tr>
<td><?=e($u['full_name'] ?? '')?></td><td><?=e($u['username'])?></td><td><?=e($u['position'] ?? '-')?></td><td><?=e($u['abm_name'] ?? '-')?></td><td><?=e($u['role'])?></td>
<td>
<?php if (in_array(($u['role'] ?? ''), ['admin','main_admin'], true)): ?>
  All Branches
<?php elseif (($u['role'] ?? '') === 'cashier'): ?>
  <?php
    $cashierDisplayBranches = [];
    try {
      $ds = $pdo->prepare("SELECT b.branch_name,b.branch_code FROM cashier_branch_assignments cba INNER JOIN branches b ON b.id=cba.branch_id WHERE cba.user_id=? ORDER BY b.branch_name");
      $ds->execute([(int)$u['id']]);
      $cashierDisplayBranches = $ds->fetchAll();
    } catch (Throwable $e) {}
  ?>
  <?=e($cashierDisplayBranches ? implode(', ', array_map(static fn($b) => $b['branch_name'].' ('.$b['branch_code'].')', $cashierDisplayBranches)) : (($u['branch_name'] ?? 'Unassigned').' ('.($u['branch_code'] ?? '-').')'))?>
<?php else: ?>
  <?=e(($u['branch_name'] ?? 'Unassigned').' ('.($u['branch_code'] ?? '-').')')?>
<?php endif; ?>
</td>
<td><?=!empty($u['active']) ? 'Active' : 'Inactive'?></td><td>
<?php if (!in_array($u['role'], ['admin','main_admin'], true) && (!$isBranchAdmin || (($u['role'] ?? '') === 'staff' && (int)$u['branch_id'] === $myBranchId))): ?>
<a href="staff.php?edit=<?=$u['id']?>">Edit</a>
<form method="post" class="inline-form" onsubmit="return confirm('Change account active status?')"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?=$u['id']?>"><button type="submit"><?=!empty($u['active']) ? 'Deactivate' : 'Activate'?></button></form>
<form method="post" class="inline-form" onsubmit="return confirm('Permanently delete this staff account? Accounts linked to bills or reporting teams cannot be deleted, to protect billing history.')"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?=$u['id']?>"><button type="submit" class="danger">Delete</button></form>
<?php else: ?>Main Admin<?php endif; ?>
</td></tr><?php endforeach; ?>
</table></div>
</section>
</div>
<script>function toggleAbm(){const isSO=document.getElementById('position').value==='SO';const wrap=document.getElementById('abm-assignment');const sel=document.getElementById('reporting_abm_user_id');wrap.style.display=isSO?'block':'none';sel.required=isSO;if(!isSO)sel.value='';}document.getElementById('position').addEventListener('change',toggleAbm);toggleAbm();
const accessRole=document.getElementById('access_role'),cashierBox=document.getElementById('cashier-branch-access'),primaryBranch=document.getElementById('primary_branch_id');
const cashierChecks=[...document.querySelectorAll('.cashier-branch-check')],cashierCount=document.getElementById('cashier-selected-count');
const cashierSearch=document.getElementById('cashier-branch-search'),cashierSelectAll=document.getElementById('cashier-select-all'),cashierClearAll=document.getElementById('cashier-clear-all');
function updateCashierCount(){
  if(cashierCount) cashierCount.textContent=cashierChecks.filter(c=>c.checked).length+' branches selected';
  const first=cashierChecks.find(c=>c.checked);
  if(first && primaryBranch && !primaryBranch.value) primaryBranch.value=first.value;
}
function toggleCashierBranches(){if(!accessRole)return; const on=accessRole.value==='cashier'; cashierBox.style.display=on?'block':'none'; updateCashierCount();}
cashierChecks.forEach(c=>c.addEventListener('change',updateCashierCount));
if(cashierSelectAll)cashierSelectAll.addEventListener('click',()=>{cashierChecks.forEach(c=>{if(c.closest('.cashier-branch-item').style.display!=='none')c.checked=true;});updateCashierCount();});
if(cashierClearAll)cashierClearAll.addEventListener('click',()=>{cashierChecks.forEach(c=>c.checked=false);updateCashierCount();});
if(cashierSearch)cashierSearch.addEventListener('input',()=>{const q=cashierSearch.value.trim().toLowerCase();document.querySelectorAll('.cashier-branch-item').forEach(item=>{item.style.display=!q||item.dataset.search.includes(q)?'flex':'none';});});
if(accessRole){accessRole.addEventListener('change',toggleCashierBranches);toggleCashierBranches();}else{updateCashierCount();}</script>

<style>
/* Staff details: keep the page within the phone width and scroll this table independently. */
.staff-accounts-horizontal {
    display: block !important;
    width: 100% !important;
    max-width: 100% !important;
    min-width: 0 !important;
    overflow-x: auto !important;
    overflow-y: hidden !important;
    -webkit-overflow-scrolling: touch;
    overscroll-behavior-x: contain;
    touch-action: pan-x pan-y;
    scrollbar-width: thin;
}
.staff-accounts-horizontal table {
    width: max-content !important;
    min-width: 1120px !important;
    table-layout: auto;
}
.staff-accounts-horizontal th,
.staff-accounts-horizontal td {
    white-space: nowrap;
}
@media (max-width: 768px) {
    .card:has(> .staff-accounts-horizontal) {
        min-width: 0 !important;
        max-width: 100% !important;
        overflow: hidden;
        box-sizing: border-box;
    }
    .staff-accounts-horizontal {
        margin: 0;
        padding-bottom: 8px;
    }
    .staff-accounts-horizontal table {
        min-width: 1120px !important;
    }
}
</style>

<?php require 'footer.php'; ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
  const checks = () => Array.from(document.querySelectorAll('.user-permission-check'));
  const selectAll = document.getElementById('permission-select-all');
  const clearAll = document.getElementById('permission-clear-all');
  if (selectAll) selectAll.addEventListener('click', () => checks().forEach(c => c.checked = true));
  if (clearAll) clearAll.addEventListener('click', () => checks().forEach(c => c.checked = false));
});
</script>
