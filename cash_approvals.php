<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/so_commission_helpers.php';
require_once __DIR__ . '/gold_monthly_helpers.php';
require_once __DIR__ . '/land_saving_auto.php';
require_once __DIR__ . '/gold_coin_auto.php';
// Repair the legacy group/customer unique key BEFORE cash-approval transactions start.
// A bulk Gold Coin payment may occupy multiple member slots for the same customer.
try { gold_coin_repair_membership_unique_indexes($pdo); } catch (Throwable $ignoredGoldIndexRepair) {}
login_required();
if (!function_exists('is_land_saving_scheme')) {
    function is_land_saving_scheme(PDO $pdo, int $schemeId): bool {
        if ($schemeId <= 0) return false;
        $q=$pdo->prepare('SELECT scheme_name FROM schemes WHERE id=? LIMIT 1');
        $q->execute([$schemeId]);
        return stripos((string)$q->fetchColumn(), 'land saving') !== false;
    }
}
try { ensure_gold_monthly_table($pdo); ensure_gold_month_count_column($pdo); ensure_gold_card_schema($pdo); } catch (Throwable $e) {}

$role = strtolower(trim((string)($_SESSION['role'] ?? '')));
$normalizedRole = preg_replace('/[^a-z]/', '', $role);
$isCashier = ($normalizedRole === 'cashier' || str_contains($normalizedRole, 'cashier'));
$isMainAdmin = is_main_admin();
// Cash approval queue is requested across all branches for cashier/HO accounts.
// Main Admin and Head Office also retain cross-branch access.
$currentUserForCash = [];
try {
    $currentUserStmtForCash = $pdo->prepare('SELECT role, position, branch_id FROM users WHERE id = ? LIMIT 1');
    $currentUserStmtForCash->execute([(int)($_SESSION['uid'] ?? 0)]);
    $currentUserForCash = $currentUserStmtForCash->fetch(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {}
$positionForCash = strtoupper(trim((string)($currentUserForCash['position'] ?? ($_SESSION['position'] ?? ''))));
$sessionPositionForCash = strtoupper(trim((string)($_SESSION['position'] ?? '')));
$roleForCash = strtolower(trim((string)($currentUserForCash['role'] ?? $role)));
// Support common stored labels such as "Head Office (HO)", "Head Office", and "HO".
$normalisePositionForCash = static function (string $value): string {
    return preg_replace('/[^A-Z]/', '', strtoupper(trim($value))) ?? '';
};
$dbPositionNormal = $normalisePositionForCash($positionForCash);
$sessionPositionNormal = $normalisePositionForCash($sessionPositionForCash);
$isHeadOffice = in_array($dbPositionNormal, ['HO', 'HEADOFFICE', 'HEADOFFICEHO'], true)
    || in_array($sessionPositionNormal, ['HO', 'HEADOFFICE', 'HEADOFFICEHO'], true)
    || str_contains($dbPositionNormal, 'HEADOFFICE')
    || str_contains($sessionPositionNormal, 'HEADOFFICE');
$isBranchHead = in_array($roleForCash, ['branch_head', 'branch-head', 'branch head'], true)
    || in_array($dbPositionNormal, ['BH', 'BRANCHHEAD'], true)
    || in_array($sessionPositionNormal, ['BH', 'BRANCHHEAD'], true);
$branchHeadBranchIds = [];
if ($isBranchHead) {
    try {
        $assignmentStmt = $pdo->prepare('SELECT branch_id FROM branch_head_assignments WHERE user_id=?');
        $assignmentStmt->execute([(int)($_SESSION['uid'] ?? 0)]);
        $branchHeadBranchIds = array_values(array_unique(array_filter(array_map('intval', $assignmentStmt->fetchAll(PDO::FETCH_COLUMN)), static fn($id) => $id > 0)));
    } catch (Throwable $e) { $branchHeadBranchIds = []; }
}
// Explicit page permission grants branch-scoped cash verification only.
// It does NOT grant cross-branch access or Main Admin final approval.
$hasCashApprovalPermission = false;
if (!$isMainAdmin) {
    try {
        $cashPermissionStmt = $pdo->prepare(
            "SELECT 1 FROM user_page_permissions WHERE user_id=? AND page_key='cash_approval' LIMIT 1"
        );
        $cashPermissionStmt->execute([(int)($_SESSION['uid'] ?? 0)]);
        $hasCashApprovalPermission = (bool)$cashPermissionStmt->fetchColumn();
    } catch (Throwable $permissionError) {
        $hasCashApprovalPermission = false;
    }
}
$isPermissionVerifier = $hasCashApprovalPermission
    && !$isCashier && !$isHeadOffice && !$isBranchHead;
$canSeeAllBranches = $isMainAdmin || $isHeadOffice || $isCashier;
if (!$isCashier && !$isMainAdmin && !$isHeadOffice && !$isBranchHead && !$isPermissionVerifier) {
    http_response_code(403);
    exit('Cash Approval permission is required. Ask Main Admin to enable it in Staff Management.');
}
// Keep the saved branch assignment for action validation where applicable.
$branchId = (int)($currentUserForCash['branch_id'] ?? current_branch_id());
if ($isPermissionVerifier && $branchId < 1) {
    http_response_code(403);
    exit('Your user account has no branch assigned. Ask Main Admin to assign a branch.');
}
if ($isCashier && !$canSeeAllBranches && $branchId < 1) {
    http_response_code(403);
    exit('Your Cashier account has no branch assigned. Ask Main Admin.');
}

$ok = ''; $err = '';
try {
    $cols = $pdo->query("SHOW COLUMNS FROM payments")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('payment_status', $cols, true)) {
        $pdo->exec("ALTER TABLE payments ADD COLUMN payment_status ENUM('pending','verified','approved','rejected') NOT NULL DEFAULT 'approved' AFTER method");
    } else {
        $pdo->exec("ALTER TABLE payments MODIFY payment_status ENUM('pending','verified','approved','rejected') NOT NULL DEFAULT 'approved'");
    }
    if (!in_array('approved_by', $cols, true)) $pdo->exec("ALTER TABLE payments ADD COLUMN approved_by INT NULL");
    if (!in_array('approved_at', $cols, true)) $pdo->exec("ALTER TABLE payments ADD COLUMN approved_at DATETIME NULL");
    if (!in_array('verified_by', $cols, true)) $pdo->exec("ALTER TABLE payments ADD COLUMN verified_by INT NULL");
    if (!in_array('verified_at', $cols, true)) $pdo->exec("ALTER TABLE payments ADD COLUMN verified_at DATETIME NULL");
    if (!in_array('total_bill_amount', $cols, true)) $pdo->exec("ALTER TABLE payments ADD COLUMN total_bill_amount DECIMAL(12,2) NULL");
    if (!in_array('cash_pending_amount', $cols, true)) $pdo->exec("ALTER TABLE payments ADD COLUMN cash_pending_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00");
    if (!in_array('cash_component_amount', $cols, true)) $pdo->exec("ALTER TABLE payments ADD COLUMN cash_component_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00");
    if (!in_array('electronic_component_amount', $cols, true)) $pdo->exec("ALTER TABLE payments ADD COLUMN electronic_component_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00");
    if (!in_array('cash_status', $cols, true)) $pdo->exec("ALTER TABLE payments ADD COLUMN cash_status ENUM('none','pending','verified','approved','rejected') NOT NULL DEFAULT 'none'");
    if (!in_array('cash_verified_by', $cols, true)) $pdo->exec("ALTER TABLE payments ADD COLUMN cash_verified_by INT NULL");
    if (!in_array('cash_verified_at', $cols, true)) $pdo->exec("ALTER TABLE payments ADD COLUMN cash_verified_at DATETIME NULL");
    if (!in_array('cash_approved_by', $cols, true)) $pdo->exec("ALTER TABLE payments ADD COLUMN cash_approved_by INT NULL");
    if (!in_array('cash_approved_at', $cols, true)) $pdo->exec("ALTER TABLE payments ADD COLUMN cash_approved_at DATETIME NULL");
    // Legacy cash bills that were never explicitly approved must enter the approval workflow.
    $pdo->exec("UPDATE payments SET payment_status='pending', total_bill_amount=COALESCE(total_bill_amount,amount), cash_pending_amount=CASE WHEN COALESCE(cash_pending_amount,0)=0 THEN amount ELSE cash_pending_amount END, cash_component_amount=CASE WHEN COALESCE(cash_component_amount,0)=0 THEN amount ELSE cash_component_amount END, electronic_component_amount=COALESCE(electronic_component_amount,0), cash_status=CASE WHEN COALESCE(cash_status,'none')='none' THEN 'pending' ELSE cash_status END WHERE method='Cash' AND payment_status='approved' AND approved_by IS NULL AND approved_at IS NULL AND verified_by IS NULL AND verified_at IS NULL");
} catch (Throwable $e) {
    $err = 'Cash approval database migration failed. Import the supplied cashier_workflow_migration.sql in phpMyAdmin.';
}

// Remove obsolete UNIQUE(group_id, customer_id) keys before any payment transaction.
try { land_saving_repair_membership_unique_indexes($pdo); } catch (Throwable $ignoredLandIndexRepair) {}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$err) {
    check_csrf();
    $id = (int)($_POST['payment_id'] ?? 0);
    $action = (string)($_POST['action'] ?? 'verify_or_approve');
    try {
        $pdo->beginTransaction();
        $q = $pdo->prepare("SELECT id,branch_id,customer_id,scheme_id,bill_date,paid_at,method,payment_status,total_bill_amount,cash_pending_amount,cash_status,amount,gold_month_count,gold_card_id FROM payments WHERE id=? FOR UPDATE");
        $q->execute([$id]); $payment = $q->fetch();
        if (!$payment) throw new RuntimeException('Payment record not found.');
        if ($payment['method'] !== 'Cash' && (float)($payment['cash_pending_amount'] ?? 0) <= 0) throw new RuntimeException('This payment has no pending cash portion.');
        $isSplitCash = ((float)($payment['cash_pending_amount'] ?? 0) > 0 && $payment['method'] !== 'Cash');

        if ($isBranchHead) {
            // Branch Head approval is the first approval step for assigned branches.
            // Main Admin still performs the final approval and only then the amount
            // is included in collection / commission totals.
            if ($action !== 'branch_head_approve') throw new RuntimeException('Use Approve for the pending cash request.');
            if (!$branchHeadBranchIds || !in_array((int)$payment['branch_id'], $branchHeadBranchIds, true)) {
                throw new RuntimeException('You can approve cash bills only for your assigned branches.');
            }
            $currentStatus = $isSplitCash ? (string)($payment['cash_status'] ?? 'pending') : (string)$payment['payment_status'];
            if ($currentStatus !== 'pending') throw new RuntimeException('Only pending cash portions can be approved. Refresh and try again.');
            if ($isSplitCash) {
                $q=$pdo->prepare("UPDATE payments SET cash_status='verified', cash_verified_by=?, cash_verified_at=NOW() WHERE id=? AND cash_status='pending' AND branch_id=?");
                $q->execute([(int)$_SESSION['uid'],$id,(int)$payment['branch_id']]);
            } else {
                $q=$pdo->prepare("UPDATE payments SET payment_status='verified', verified_by=?, verified_at=NOW(), cash_status='verified', cash_verified_by=?, cash_verified_at=NOW() WHERE id=? AND payment_status='pending' AND branch_id=?");
                $q->execute([(int)$_SESSION['uid'],(int)$_SESSION['uid'],$id,(int)$payment['branch_id']]);
            }
            if ($q->rowCount() !== 1) throw new RuntimeException('This cash request was already approved or is no longer pending. Refresh and try again.');
            $ok = 'Cash request approved by Branch Head. It is now waiting for Main Admin final approval.';
        } elseif ($isCashier || $isHeadOffice || $isPermissionVerifier) {
            $currentStatus = $isSplitCash ? (string)($payment['cash_status'] ?? 'pending') : (string)$payment['payment_status'];
            if ($currentStatus !== 'pending') throw new RuntimeException('Only pending cash portions can be verified.');
            if (!$canSeeAllBranches && (int)$payment['branch_id'] !== $branchId) throw new RuntimeException('You can verify cash bills from your assigned branch only.');
            if ($isSplitCash) {
                if ($canSeeAllBranches) { $q=$pdo->prepare("UPDATE payments SET cash_status='verified', cash_verified_by=?, cash_verified_at=NOW() WHERE id=? AND cash_status='pending'"); $q->execute([(int)$_SESSION['uid'],$id]); }
                else { $q=$pdo->prepare("UPDATE payments SET cash_status='verified', cash_verified_by=?, cash_verified_at=NOW() WHERE id=? AND cash_status='pending' AND branch_id=?"); $q->execute([(int)$_SESSION['uid'],$id,$branchId]); }
            } else {
                if ($canSeeAllBranches) { $q=$pdo->prepare("UPDATE payments SET payment_status='verified', verified_by=?, verified_at=NOW(), cash_status='verified', cash_verified_by=?, cash_verified_at=NOW() WHERE id=? AND payment_status='pending'"); $q->execute([(int)$_SESSION['uid'],(int)$_SESSION['uid'],$id]); }
                else { $q=$pdo->prepare("UPDATE payments SET payment_status='verified', verified_by=?, verified_at=NOW(), cash_status='verified', cash_verified_by=?, cash_verified_at=NOW() WHERE id=? AND payment_status='pending' AND branch_id=?"); $q->execute([(int)$_SESSION['uid'],(int)$_SESSION['uid'],$id,$branchId]); }
            }
            if ($q->rowCount() !== 1) throw new RuntimeException('This cash portion was already verified. Refresh and try again.');
            $ok = 'Cash portion verified. It is still excluded from collection totals until Main Admin approves it.';
        } else {
            $currentStatus = $isSplitCash ? (string)($payment['cash_status'] ?? 'pending') : (string)$payment['payment_status'];
            if ($action === 'emergency_approve') {
                if ($currentStatus !== 'pending') throw new RuntimeException('Emergency approval is only available for pending cash portions.');
                if ($isSplitCash) {
                    $q=$pdo->prepare("UPDATE payments SET amount=COALESCE(total_bill_amount,amount+cash_pending_amount), cash_pending_amount=0, cash_status='approved', cash_approved_by=?, cash_approved_at=NOW() WHERE id=? AND cash_status='pending'");
                    $q->execute([(int)$_SESSION['uid'],$id]);
                } else {
                    $q=$pdo->prepare("UPDATE payments SET payment_status='approved', approved_by=?, approved_at=NOW(), cash_status='approved', cash_approved_by=?, cash_approved_at=NOW() WHERE id=? AND payment_status='pending'");
                    $q->execute([(int)$_SESSION['uid'],(int)$_SESSION['uid'],$id]);
                }
                if ($q->rowCount() !== 1) throw new RuntimeException('This cash portion was already reviewed. Refresh and try again.');
                try {
                    if (is_land_saving_scheme($pdo,(int)$payment['scheme_id'])) {
                        land_auto_enroll_from_payment($pdo,(int)$payment['branch_id'],(int)$payment['customer_id'],(float)($payment['total_bill_amount'] ?: $payment['amount']),(string)($payment['bill_date'] ?: substr((string)$payment['paid_at'],0,10) ?: date('Y-m-d')),(int)($_SESSION['uid'] ?? 0),(int)$id);
                    }
                } catch(Throwable $landAutoError) { throw new RuntimeException('Land Saving automatic group enrollment failed: '.$landAutoError->getMessage()); }
                try {
                    if (is_gold_coin_scheme($pdo,(int)$payment['scheme_id'])) {
                        gold_coin_auto_enroll_from_payment(
                            $pdo,
                            (int)$payment['branch_id'],
                            (int)$payment['customer_id'],
                            (float)($payment['total_bill_amount'] ?: $payment['amount']),
                            (string)($payment['bill_date'] ?: substr((string)$payment['paid_at'],0,10) ?: date('Y-m-d')),
                            (int)($_SESSION['uid'] ?? 0),
                            (int)$id
                        );
                    }
                } catch(Throwable $goldCoinAutoError) {
                    throw new RuntimeException('Gold Coin Saving automatic group enrollment failed: '.$goldCoinAutoError->getMessage());
                }
                try { if (is_gold_monthly_scheme($pdo,(int)$payment['scheme_id'])) { allocate_gold_months($pdo,$id,(int)$payment['customer_id'],(int)$payment['branch_id'],(int)$payment['scheme_id'],(string)($payment['bill_date'] ?: substr((string)$payment['paid_at'],0,10) ?: date('Y-m-d')),(float)($payment['total_bill_amount'] ?: $payment['amount']),(int)($payment['gold_month_count'] ?: 1)); } } catch(Throwable $goldAllocError) { throw new RuntimeException('Gold Monthly Card month allocation failed: '.$goldAllocError->getMessage()); }
                sync_so_commission_ledger($pdo, $id);
                $ok = 'Emergency approval completed by Main Admin. The cash portion is now included in collection reports and commission totals.';
            } else {
                if ($currentStatus !== 'verified') throw new RuntimeException('Main Admin can finally approve only cash portions verified by a Cashier.');
                if ($isSplitCash) {
                    $q=$pdo->prepare("UPDATE payments SET amount=COALESCE(total_bill_amount,amount+cash_pending_amount), cash_pending_amount=0, cash_status='approved', cash_approved_by=?, cash_approved_at=NOW() WHERE id=? AND cash_status='verified'");
                    $q->execute([(int)$_SESSION['uid'],$id]);
                } else {
                    $q=$pdo->prepare("UPDATE payments SET payment_status='approved', approved_by=?, approved_at=NOW(), cash_status='approved', cash_approved_by=?, cash_approved_at=NOW() WHERE id=? AND payment_status='verified'");
                    $q->execute([(int)$_SESSION['uid'],(int)$_SESSION['uid'],$id]);
                }
                if ($q->rowCount() !== 1) throw new RuntimeException('This cash portion was already reviewed. Refresh and try again.');
                try {
                    if (is_land_saving_scheme($pdo,(int)$payment['scheme_id'])) {
                        land_auto_enroll_from_payment($pdo,(int)$payment['branch_id'],(int)$payment['customer_id'],(float)($payment['total_bill_amount'] ?: $payment['amount']),(string)($payment['bill_date'] ?: substr((string)$payment['paid_at'],0,10) ?: date('Y-m-d')),(int)($_SESSION['uid'] ?? 0),(int)$id);
                    }
                } catch(Throwable $landAutoError) { throw new RuntimeException('Land Saving automatic group enrollment failed: '.$landAutoError->getMessage()); }
                try {
                    if (is_gold_coin_scheme($pdo,(int)$payment['scheme_id'])) {
                        gold_coin_auto_enroll_from_payment(
                            $pdo,
                            (int)$payment['branch_id'],
                            (int)$payment['customer_id'],
                            (float)($payment['total_bill_amount'] ?: $payment['amount']),
                            (string)($payment['bill_date'] ?: substr((string)$payment['paid_at'],0,10) ?: date('Y-m-d')),
                            (int)($_SESSION['uid'] ?? 0),
                            (int)$id
                        );
                    }
                } catch(Throwable $goldCoinAutoError) {
                    throw new RuntimeException('Gold Coin Saving automatic group enrollment failed: '.$goldCoinAutoError->getMessage());
                }
                try { if (is_gold_monthly_scheme($pdo,(int)$payment['scheme_id'])) { allocate_gold_months($pdo,$id,(int)$payment['customer_id'],(int)$payment['branch_id'],(int)$payment['scheme_id'],(string)($payment['bill_date'] ?: substr((string)$payment['paid_at'],0,10) ?: date('Y-m-d')),(float)($payment['total_bill_amount'] ?: $payment['amount']),(int)($payment['gold_month_count'] ?: 1)); } } catch(Throwable $goldAllocError) { throw new RuntimeException('Gold Monthly Card month allocation failed: '.$goldAllocError->getMessage()); }
                sync_so_commission_ledger($pdo, $id);
                $ok = 'Cash portion approved. The full bill amount is now included in collection reports and commission totals.';
            }
        }
        $pdo->commit();
        if ($isCashier || $isHeadOffice || $isBranchHead || $isPermissionVerifier) {
            $cashNotifyAmount = (float)($payment['cash_pending_amount'] ?? $payment['amount'] ?? 0);
            $cashNotifyBody = ($isBranchHead ? 'Branch Head approved cash bill; final approval required' : 'Cash bill verified and waiting for final approval') . ' · Amount '.money($cashNotifyAmount).' · Bill #'.$id;
            agilavetri_notify_main_admins($pdo, 'Cash Approval Required', $cashNotifyBody, 'cash_approvals.php');
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $err = $e->getMessage() ?: 'Could not process cash bill.';
    }
}

$baseSql = "SELECT p.id,p.receipt_no,p.paid_at,p.amount,p.method,p.payment_status,p.notes,p.collection_person_name,p.total_bill_amount,p.cash_pending_amount,p.cash_status,
                   c.customer_name,c.phone AS customer_phone,s.scheme_name,b.branch_name,b.branch_code
            FROM payments p
            LEFT JOIN customers c ON c.id=p.customer_id
            LEFT JOIN schemes s ON s.id=p.scheme_id
            LEFT JOIN branches b ON b.id=p.branch_id
            WHERE (LOWER(TRIM(p.method))='cash' OR COALESCE(p.cash_pending_amount,0)>0)";
if ($isBranchHead) {
    if ($branchHeadBranchIds) {
        $baseSql .= ' AND p.branch_id IN (' . implode(',', array_map('intval', $branchHeadBranchIds)) . ')';
    } else {
        $baseSql .= ' AND 1=0';
    }
}
if ($isCashier || $isHeadOffice || $isPermissionVerifier) {
    if ($canSeeAllBranches) {
        // HO cash-verification screen shows pending, ongoing and approved bills from every branch.
        $pending = $pdo->query($baseSql . " AND (CASE WHEN COALESCE(p.cash_pending_amount,0)>0 THEN LOWER(TRIM(COALESCE(p.cash_status,'pending'))) ELSE LOWER(TRIM(p.payment_status)) END)='pending' ORDER BY p.paid_at ASC")->fetchAll();
        $verified = $pdo->query($baseSql . " AND (CASE WHEN COALESCE(p.cash_pending_amount,0)>0 THEN LOWER(TRIM(COALESCE(p.cash_status,'pending'))) ELSE LOWER(TRIM(p.payment_status)) END)='verified' ORDER BY p.verified_at ASC, p.paid_at ASC")->fetchAll();
        $approved = $pdo->query($baseSql . " AND (CASE WHEN COALESCE(p.cash_pending_amount,0)>0 THEN LOWER(TRIM(COALESCE(p.cash_status,'pending'))) ELSE LOWER(TRIM(p.payment_status)) END)='approved' ORDER BY p.approved_at DESC, p.paid_at DESC")->fetchAll();
    } else {
        // Branch-independent queue: all cashiers can see all branches as requested.
        $pending = $pdo->query($baseSql . " AND (CASE WHEN COALESCE(p.cash_pending_amount,0)>0 THEN LOWER(TRIM(COALESCE(p.cash_status,'pending'))) ELSE LOWER(TRIM(p.payment_status)) END)='pending' ORDER BY p.paid_at ASC")->fetchAll();
        $verified = $pdo->query($baseSql . " AND (CASE WHEN COALESCE(p.cash_pending_amount,0)>0 THEN LOWER(TRIM(COALESCE(p.cash_status,'pending'))) ELSE LOWER(TRIM(p.payment_status)) END)='verified' ORDER BY p.verified_at ASC, p.paid_at ASC")->fetchAll();
        $approved = $pdo->query($baseSql . " AND (CASE WHEN COALESCE(p.cash_pending_amount,0)>0 THEN LOWER(TRIM(COALESCE(p.cash_status,'pending'))) ELSE LOWER(TRIM(p.payment_status)) END)='approved' ORDER BY p.approved_at DESC, p.paid_at DESC")->fetchAll();
    }
} else {
    $pending = $pdo->query($baseSql . " AND (CASE WHEN COALESCE(p.cash_pending_amount,0)>0 THEN LOWER(TRIM(COALESCE(p.cash_status,'pending'))) ELSE LOWER(TRIM(p.payment_status)) END)='pending' ORDER BY p.paid_at ASC")->fetchAll();
    $verified = $pdo->query($baseSql . " AND (CASE WHEN COALESCE(p.cash_pending_amount,0)>0 THEN LOWER(TRIM(COALESCE(p.cash_status,'pending'))) ELSE LOWER(TRIM(p.payment_status)) END)='verified' ORDER BY p.verified_at ASC, p.paid_at ASC")->fetchAll();
    $approved = $pdo->query($baseSql . " AND (CASE WHEN COALESCE(p.cash_pending_amount,0)>0 THEN LOWER(TRIM(COALESCE(p.cash_status,'pending'))) ELSE LOWER(TRIM(p.payment_status)) END)='approved' ORDER BY p.approved_at DESC, p.paid_at DESC")->fetchAll();
}
$title = $isBranchHead ? 'Cash Approval — Assigned Branches' : (($isCashier || $isHeadOffice) ? 'Cash Verification' : 'Cash Approval');
require 'header.php';
?>
<style>
.approval-hero{background:linear-gradient(120deg,#0b3a87,#1266c7,#6b2bd1);color:#fff;padding:22px;border-radius:16px;margin-bottom:18px}
.approval-hero h1{margin:0 0 6px}.approval-hero p{margin:0;opacity:.9}.approval-status{display:inline-block;padding:5px 10px;border-radius:20px;background:#fff0c2;color:#8a4b00;font-weight:800;font-size:12px}.verified-status{background:#dbeafe;color:#1d4ed8}.approve-btn{background:#07864b!important;color:#fff!important}.approval-table td,.approval-table th{vertical-align:middle}
</style>
<section class="approval-hero">
<h1><?=$isBranchHead ? 'Cash Approval — Assigned Branches' : (($isCashier || $isHeadOffice) ? 'Cash Bill Verification' : 'Main Admin — Final Cash Approval')?></h1>
<p><?=$isBranchHead ? 'Approve cash bill requests for your assigned branches. Main Admin retains final approval.' : ($canSeeAllBranches ? 'View cash bill requests from all branches. Verification does not add them to collection totals until Main Admin final approval.' : 'Verify the cash bill and supporting details for your assigned branch. Verification does not add it to collection totals.')?></p>
</section>
<?php if($ok): ?><p class="success"><?=e($ok)?></p><?php endif; ?>
<?php if($err): ?><p class="error"><?=e($err)?></p><?php endif; ?>

<?php if($isMainAdmin): ?>
<section class="card">
<h2>Waiting for Cashier Verification (<?=count($pending)?>)</h2>
<p class="hint">Use Emergency Approve only when the Cashier is unavailable and you have independently checked the bill and supporting details. Approval immediately includes the bill in collection and commission totals.</p>
<div class="scroll"><table class="approval-table">
<tr><th>Receipt</th><th>Date</th><th>Branch</th><th>Customer</th><th>Scheme</th><th>Collected By</th><th>Amount</th><th>Status</th><th>Emergency Approval</th></tr>
<?php foreach($pending as $r): ?><tr>
<td><?=e($r['receipt_no'])?></td><td><?=e($r['paid_at'])?></td><td><?=e($r['branch_name'].' ('.$r['branch_code'].')')?></td>
<td><?=e($r['customer_name'])?><br><small><?=e($r['customer_phone'] ?: '-')?></small></td><td><?=e($r['scheme_name'])?></td>
<td><?=e($r['collection_person_name'] ?: '-')?></td><td><strong><?=money((float)($r['cash_pending_amount'] ?? 0) > 0 ? $r['cash_pending_amount'] : $r['amount'])?></strong></td><td><span class="approval-status">PENDING</span></td>
<td><form method="post" onsubmit="return confirm('EMERGENCY APPROVAL: Have you independently checked this bill? It will be included in collection and commission totals. Continue?');">
<input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="payment_id" value="<?=(int)$r['id']?>"><input type="hidden" name="action" value="emergency_approve">
<button class="approve-btn" type="submit">Emergency Approve</button></form></td>
</tr><?php endforeach; ?>
<?php if(!$pending): ?><tr><td colspan="9" style="text-align:center;padding:24px">No cash bills waiting for verification.</td></tr><?php endif; ?>
</table></div></section>
<?php endif; ?>

<?php if ($isCashier || $isHeadOffice || $isBranchHead || $isPermissionVerifier): ?>
<?php
$branchLabel = $isBranchHead ? 'Assigned Branches' : ($canSeeAllBranches ? 'All Branches' : 'My Branch');
$cashierSections = [
    ['title'=>'Pending Requests — '.$branchLabel, 'rows'=>$pending, 'status'=>'PENDING', 'action'=>$isBranchHead ? 'branch_head_approve' : 'verify'],
    ['title'=>'Ongoing Requests — Waiting for Main Admin', 'rows'=>$verified, 'status'=>'VERIFIED / ONGOING', 'action'=>'ongoing'],
    ['title'=>'Approved Requests — '.$branchLabel, 'rows'=>$approved, 'status'=>'APPROVED', 'action'=>'approved'],
];
foreach ($cashierSections as $section):
?>
<section class="card">
<h2><?=e($section['title'])?> (<?=count($section['rows'])?>)</h2>
<div class="scroll"><table class="approval-table">
<tr><th>Receipt</th><th>Date</th><th>Branch</th><th>Customer</th><th>Scheme</th><th>Collected By</th><th>Amount</th><th>Status</th><th>Action</th></tr>
<?php foreach ($section['rows'] as $r): ?><tr>
<td><?=e($r['receipt_no'] ?: ('#'.$r['id']))?></td><td><?=e($r['paid_at'] ?: '-')?></td>
<td><?=e(trim(($r['branch_name'] ?? '').' ('.($r['branch_code'] ?? '').')'))?></td>
<td><?=e($r['customer_name'] ?: '-')?><br><small><?=e($r['customer_phone'] ?: '-')?></small></td>
<td><?=e($r['scheme_name'] ?: '-')?></td><td><?=e($r['collection_person_name'] ?: '-')?></td>
<td><strong><?=money((float)($r['cash_pending_amount'] ?? 0) > 0 ? $r['cash_pending_amount'] : $r['amount'])?></strong></td>
<td><span class="approval-status <?=$section['action']==='ongoing'?'verified-status':''?>"><?=e($section['status'])?></span></td>
<td><?php if ($section['action']==='branch_head_approve'): ?>
<form method="post" onsubmit="return confirm('Approve this cash request for your assigned branch? It will move to Main Admin for final approval.');">
<input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="payment_id" value="<?=(int)$r['id']?>"><input type="hidden" name="action" value="branch_head_approve">
<button class="approve-btn" type="submit">Approve</button></form>
<?php elseif ($section['action']==='verify'): ?>
<form method="post" onsubmit="return confirm('Confirm you checked this cash bill and mark it Verified?');">
<input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="payment_id" value="<?=(int)$r['id']?>">
<button class="approve-btn" type="submit">Verify Cash Bill</button></form>
<?php elseif ($section['action']==='ongoing'): ?>Waiting for Main Admin
<?php else: ?>Completed<?php endif; ?></td>
</tr><?php endforeach; ?>
<?php if (!$section['rows']): ?><tr><td colspan="9" style="text-align:center;padding:24px">No requests in this section.</td></tr><?php endif; ?>
</table></div></section>
<?php endforeach; ?>
<?php else: ?>
<section class="card">
<h2><?=$isCashier ? 'Pending Cash Bills for My Branch' : 'Cash Bills Verified by Cashier — Awaiting Final Approval'?> (<?=count($isCashier ? $pending : $verified)?>)</h2>
<div class="scroll"><table class="approval-table">
<tr><th>Receipt</th><th>Date</th><th>Branch</th><th>Customer</th><th>Scheme</th><th>Collected By</th><th>Amount</th><th>Status</th><th><?=$isCashier ? 'Verification' : 'Final Approval'?></th></tr>
<?php $rows = $isCashier ? $pending : $verified; foreach($rows as $r): ?><tr>
<td><?=e($r['receipt_no'])?></td><td><?=e($r['paid_at'])?></td><td><?=e($r['branch_name'].' ('.$r['branch_code'].')')?></td>
<td><?=e($r['customer_name'])?><br><small><?=e($r['customer_phone'] ?: '-')?></small></td><td><?=e($r['scheme_name'])?></td>
<td><?=e($r['collection_person_name'] ?: '-')?></td><td><strong><?=money((float)($r['cash_pending_amount'] ?? 0) > 0 ? $r['cash_pending_amount'] : $r['amount'])?></strong></td>
<td><span class="approval-status <?=$isCashier?'':'verified-status'?>"><?=$isCashier?'PENDING':'VERIFIED'?></span></td>
<td><form method="post" onsubmit="return confirm('<?=$isCashier?'Confirm that you checked this cash bill and mark it Verified?':'Confirm the cashier verification and finally approve this cash bill?';?>');">
<input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="payment_id" value="<?=(int)$r['id']?>">
<button class="approve-btn" type="submit"><?=$isCashier?'Verify Cash Bill':'Final Approve'?></button></form></td>
</tr><?php endforeach; ?>
<?php if(!$rows): ?><tr><td colspan="9" style="text-align:center;padding:24px"><?=$isCashier?'No pending cash bills for your branch.':'No verified cash bills waiting for final approval.'?></td></tr><?php endif; ?>
</table></div></section>
<?php endif; ?>
<?php if($isMainAdmin): ?>
<section class="card">
<h2>Approved Cash Bills — Completed (<?=count($approved)?>)</h2>
<p class="hint">These cash bills have received final approval and are included in collection totals.</p>
<div class="scroll"><table class="approval-table">
<tr><th>Receipt</th><th>Date</th><th>Branch</th><th>Customer</th><th>Scheme</th><th>Collected By</th><th>Amount</th><th>Status</th></tr>
<?php foreach($approved as $r): ?><tr>
<td><?=e($r['receipt_no'] ?: ('#'.$r['id']))?></td><td><?=e($r['paid_at'] ?: '-')?></td>
<td><?=e(trim(($r['branch_name'] ?? '').' ('.($r['branch_code'] ?? '').')'))?></td>
<td><?=e($r['customer_name'] ?: '-')?><br><small><?=e($r['customer_phone'] ?: '-')?></small></td>
<td><?=e($r['scheme_name'] ?: '-')?></td><td><?=e($r['collection_person_name'] ?: '-')?></td>
<td><strong><?=money((float)($r['cash_pending_amount'] ?? 0) > 0 ? $r['cash_pending_amount'] : $r['amount'])?></strong></td><td><span class="approval-status" style="background:#dcfce7;color:#166534">APPROVED</span></td>
</tr><?php endforeach; ?>
<?php if(!$approved): ?><tr><td colspan="8" style="text-align:center;padding:24px">No approved cash bills found.</td></tr><?php endif; ?>
</table></div></section>
<?php endif; ?>
<?php require 'footer.php'; ?>
