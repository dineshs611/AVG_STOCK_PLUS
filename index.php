<?php
require 'config.php'; login_required();
try { $pdo->exec("CREATE TABLE IF NOT EXISTS land_scheme_manual_payouts (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, payment_id BIGINT UNSIGNED NOT NULL, payout_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00, notes VARCHAR(500) NULL, created_by INT NULL, updated_by INT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NULL DEFAULT NULL, UNIQUE KEY uq_land_scheme_payment (payment_id), KEY idx_land_scheme_payment (payment_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"); } catch(Throwable $e) {}
try {
  $legacy=$pdo->query("SELECT branch_id,collection_amount,commission_amount,entry_date,notes,created_by FROM wallet_manual_entries WHERE commission_category='land_scheme' AND commission_amount>0")->fetchAll(PDO::FETCH_ASSOC);
  $find=$pdo->prepare("SELECT p.id FROM payments p JOIN schemes s ON s.id=p.scheme_id WHERE p.branch_id=? AND LOWER(TRIM(COALESCE(s.scheme_name,''))) LIKE '%land scheme%' AND ABS(p.amount-?)<0.005 AND DATE(p.paid_at)=DATE(?) ORDER BY ABS(TIMESTAMPDIFF(SECOND,p.paid_at,?)),p.id LIMIT 1");
  $insP=$pdo->prepare("INSERT IGNORE INTO land_scheme_manual_payouts(payment_id,payout_amount,notes,created_by,created_at) VALUES(?,?,?,?,?)");
  foreach($legacy as $m){ $find->execute([(int)$m['branch_id'],(float)$m['collection_amount'],$m['entry_date'],$m['entry_date']]); $pid=(int)$find->fetchColumn(); if($pid>0) $insP->execute([$pid,(float)$m['commission_amount'],$m['notes']?:null,(int)($m['created_by']??0),$m['entry_date']]); }
} catch(Throwable $e) {}
$isAdmin = is_main_admin(); $isBranchHead = is_branch_head(); $isDirector = is_director(); $branchId = current_branch_id();
$staffRole = strtolower(trim((string)($_SESSION['role'] ?? '')));
$staffPosition = strtoupper(trim((string)($_SESSION['position'] ?? '')));
$canViewPayout = $isAdmin || $isBranchHead || $isDirector || $staffRole === 'branch_admin' || $staffPosition === 'BM';
$assignedIds = $isBranchHead ? assigned_branch_ids() : ($isDirector ? director_assigned_branch_ids() : []);

$isCashier = ($staffRole === 'cashier' || str_contains($staffRole, 'cashier') || $staffPosition === 'CASHIER');

if ($isCashier) {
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
    $cashierAssignmentStmt = $pdo->prepare("SELECT branch_id FROM cashier_branch_assignments WHERE user_id=? ORDER BY branch_id");
    $cashierAssignmentStmt->execute([(int)($_SESSION['uid'] ?? 0)]);
    $assignedIds = array_values(array_unique(array_filter(
      array_map('intval', $cashierAssignmentStmt->fetchAll(PDO::FETCH_COLUMN)),
      static fn($id) => $id > 0
    )));
  } catch (Throwable $e) {
    $assignedIds = [];
  }
}

if ($isBranchHead && !$assignedIds && $branchId > 0) $assignedIds = [$branchId];
// Initialize totals for both Main Admin and branch users.
$today = 0.0;
$month = 0.0;
if ($isAdmin) {
  $customers = (int)$pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn();
  $today = (float)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM payments WHERE COALESCE(payment_status, CASE WHEN method='Cash' THEN 'pending' ELSE 'approved' END)='approved' AND DATE(paid_at)=CURDATE()")->fetchColumn();
  $month = (float)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM payments WHERE COALESCE(payment_status, CASE WHEN method='Cash' THEN 'pending' ELSE 'approved' END)='approved' AND YEAR(paid_at)=YEAR(CURDATE()) AND MONTH(paid_at)=MONTH(CURDATE())")->fetchColumn();
  $recent = $pdo->query("SELECT p.*, c.customer_name, s.scheme_name, b.branch_code FROM payments p JOIN customers c ON c.id=p.customer_id JOIN schemes s ON s.id=p.scheme_id LEFT JOIN branches b ON b.id=p.branch_id WHERE COALESCE(p.payment_status, CASE WHEN p.method='Cash' THEN 'pending' ELSE 'approved' END)='approved' ORDER BY p.id DESC LIMIT 8")->fetchAll();
  $branchRows = $pdo->query("SELECT b.id,b.branch_name,b.branch_code,COUNT(DISTINCT p.customer_id) customer_count,COALESCE(SUM(CASE WHEN YEAR(COALESCE(p.bill_date, DATE(p.paid_at)))=YEAR(CURDATE()) AND MONTH(COALESCE(p.bill_date, DATE(p.paid_at)))=MONTH(CURDATE()) AND COALESCE(p.payment_status, CASE WHEN p.method='Cash' THEN 'pending' ELSE 'approved' END)='approved' THEN p.amount ELSE 0 END),0) collection FROM branches b LEFT JOIN payments p ON p.branch_id=b.id WHERE b.active=1 GROUP BY b.id,b.branch_name,b.branch_code ORDER BY b.branch_name")->fetchAll();
} elseif (($isBranchHead || $isDirector || $isCashier) && $assignedIds) {
  // Branch Heads see collection totals for every branch assigned to them.
  $marks = implode(',', array_fill(0, count($assignedIds), '?'));
  $q = $pdo->prepare("SELECT COUNT(DISTINCT customer_id) FROM payments WHERE branch_id IN ($marks)");
  $q->execute($assignedIds); $customers = (int)$q->fetchColumn();
  $q = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM payments WHERE branch_id IN ($marks) AND COALESCE(payment_status, CASE WHEN method='Cash' THEN 'pending' ELSE 'approved' END)='approved' AND DATE(paid_at)=CURDATE()");
  $q->execute($assignedIds); $today = (float)$q->fetchColumn();
  $q = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM payments WHERE branch_id IN ($marks) AND COALESCE(payment_status, CASE WHEN method='Cash' THEN 'pending' ELSE 'approved' END)='approved' AND YEAR(paid_at)=YEAR(CURDATE()) AND MONTH(paid_at)=MONTH(CURDATE())");
  $q->execute($assignedIds); $month = (float)$q->fetchColumn();
  $q = $pdo->prepare("SELECT p.*,c.customer_name,s.scheme_name,b.branch_code FROM payments p JOIN customers c ON c.id=p.customer_id JOIN schemes s ON s.id=p.scheme_id LEFT JOIN branches b ON b.id=p.branch_id WHERE p.branch_id IN ($marks) AND COALESCE(p.payment_status, CASE WHEN p.method='Cash' THEN 'pending' ELSE 'approved' END)='approved' ORDER BY p.id DESC LIMIT 8");
  $q->execute($assignedIds); $recent = $q->fetchAll();
  $q = $pdo->prepare("SELECT b.id,b.branch_name,b.branch_code,COUNT(DISTINCT CASE WHEN COALESCE(p.payment_status, CASE WHEN p.method='Cash' THEN 'pending' ELSE 'approved' END)='approved' THEN p.customer_id END) customer_count,COALESCE(SUM(CASE WHEN YEAR(COALESCE(p.bill_date, DATE(p.paid_at)))=YEAR(CURDATE()) AND MONTH(COALESCE(p.bill_date, DATE(p.paid_at)))=MONTH(CURDATE()) AND COALESCE(p.payment_status, CASE WHEN p.method='Cash' THEN 'pending' ELSE 'approved' END)='approved' THEN p.amount ELSE 0 END),0) collection FROM branches b LEFT JOIN payments p ON p.branch_id=b.id WHERE b.id IN ($marks) GROUP BY b.id,b.branch_name,b.branch_code ORDER BY b.branch_name");
  $q->execute($assignedIds); $branchRows = $q->fetchAll();
} else {
  $q=$pdo->prepare('SELECT COUNT(DISTINCT customer_id) FROM payments WHERE branch_id=?');$q->execute([$branchId]);$customers=(int)$q->fetchColumn();
  $q=$pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM payments WHERE branch_id=? AND COALESCE(payment_status, CASE WHEN method='Cash' THEN 'pending' ELSE 'approved' END)='approved' AND DATE(paid_at)=CURDATE()");$q->execute([$branchId]);$today=(float)$q->fetchColumn();
  $q=$pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM payments WHERE branch_id=? AND COALESCE(payment_status, CASE WHEN method='Cash' THEN 'pending' ELSE 'approved' END)='approved' AND YEAR(paid_at)=YEAR(CURDATE()) AND MONTH(paid_at)=MONTH(CURDATE())");$q->execute([$branchId]);$month=(float)$q->fetchColumn();
  $q=$pdo->prepare("SELECT p.*,c.customer_name,s.scheme_name,b.branch_code FROM payments p JOIN customers c ON c.id=p.customer_id JOIN schemes s ON s.id=p.scheme_id LEFT JOIN branches b ON b.id=p.branch_id WHERE p.branch_id=? AND COALESCE(p.payment_status, CASE WHEN p.method='Cash' THEN 'pending' ELSE 'approved' END)='approved' ORDER BY p.id DESC LIMIT 8");$q->execute([$branchId]);$recent=$q->fetchAll();
  $q=$pdo->prepare("SELECT b.id,b.branch_name,b.branch_code,COUNT(DISTINCT CASE WHEN COALESCE(p.payment_status, CASE WHEN p.method='Cash' THEN 'pending' ELSE 'approved' END)='approved' THEN p.customer_id END) customer_count,COALESCE(SUM(CASE WHEN YEAR(COALESCE(p.bill_date, DATE(p.paid_at)))=YEAR(CURDATE()) AND MONTH(COALESCE(p.bill_date, DATE(p.paid_at)))=MONTH(CURDATE()) AND COALESCE(p.payment_status, CASE WHEN p.method='Cash' THEN 'pending' ELSE 'approved' END)='approved' THEN p.amount ELSE 0 END),0) collection FROM branches b LEFT JOIN payments p ON p.branch_id=b.id WHERE b.id=? GROUP BY b.id,b.branch_name,b.branch_code");$q->execute([$branchId]);$branchRows=$q->fetchAll();
}
// Calculate branch incentive/payout using the same rules as Employee Wallet:
// - Monthly Gold Card New (and other eligible schemes): 30%
// - Monthly Gold Card Renewal: 15%
// - Agilan Chit Renewal: excluded
// - Land Scheme: manual payout only
$branchPayoutMap = [];
$branchManualPayoutMap = [];
$branchIdsForPayout = array_values(array_filter(array_map(fn($r)=>(int)$r['id'], $branchRows)));
if ($branchIdsForPayout) {
  $marksP = implode(',', array_fill(0, count($branchIdsForPayout), '?'));
  $payoutSql = "SELECT p.branch_id,
                       COALESCE(SUM(CASE
                         WHEN LOWER(TRIM(COALESCE(s.scheme_name,''))) LIKE '%monthly gold card renewal%' THEN 0
                         WHEN LOWER(TRIM(COALESCE(s.scheme_name,''))) LIKE '%agilan chit renewal%' THEN 0
                         WHEN LOWER(TRIM(COALESCE(s.scheme_name,''))) LIKE '%land scheme%' THEN 0
                         ELSE p.amount
                       END),0) AS eligible_collection,
                       COALESCE(SUM(CASE
                         WHEN LOWER(TRIM(COALESCE(s.scheme_name,''))) LIKE '%monthly gold card renewal%' THEN p.amount
                         ELSE 0
                       END),0) AS monthly_gold_renewal_collection
                FROM payments p JOIN schemes s ON s.id=p.scheme_id
                WHERE p.branch_id IN ($marksP)
                  AND COALESCE(p.payment_status, CASE WHEN p.method='Cash' THEN 'pending' ELSE 'approved' END)='approved'
                  AND YEAR(COALESCE(p.bill_date, DATE(p.paid_at)))=YEAR(CURDATE()) AND MONTH(COALESCE(p.bill_date, DATE(p.paid_at)))=MONTH(CURDATE())
                GROUP BY p.branch_id";
  $qP=$pdo->prepare($payoutSql); $qP->execute($branchIdsForPayout);
  foreach($qP->fetchAll(PDO::FETCH_ASSOC) as $rowP) {
    $eligible = (float)$rowP['eligible_collection'];
    $renewal = (float)$rowP['monthly_gold_renewal_collection'];
    $branchPayoutMap[(int)$rowP['branch_id']] = round(($eligible * 0.30) + ($renewal * 0.15), 2);
  }
  $qM=$pdo->prepare("SELECT p.branch_id, COALESCE(SUM(lmp.payout_amount),0) AS manual_payout
                         FROM land_scheme_manual_payouts lmp
                         JOIN payments p ON p.id=lmp.payment_id
                         JOIN schemes s ON s.id=p.scheme_id
                         WHERE p.branch_id IN ($marksP)
                           AND LOWER(TRIM(COALESCE(s.scheme_name,''))) LIKE '%land scheme%'
                           AND YEAR(COALESCE(p.bill_date, DATE(p.paid_at)))=YEAR(CURDATE()) AND MONTH(COALESCE(p.bill_date, DATE(p.paid_at)))=MONTH(CURDATE())
                         GROUP BY p.branch_id");
  $qM->execute($branchIdsForPayout);
  foreach($qM->fetchAll(PDO::FETCH_ASSOC) as $rowM) $branchManualPayoutMap[(int)$rowM['branch_id']]=(float)$rowM['manual_payout'];
}
$branchPayoutTotal = 0.0;
foreach($branchRows as &$br) { $br['payout'] = round(($branchPayoutMap[(int)$br['id']] ?? 0) + ($branchManualPayoutMap[(int)$br['id']] ?? 0), 2); $branchPayoutTotal += $br['payout']; } unset($br);
$branchTotal=array_sum(array_map(fn($r)=>(float)$r['collection'],$branchRows));
$title='Dashboard'; require 'header.php';
?>
<div class="welcome-row"><div><h1>Welcome, <?=e($_SESSION['full_name']??'User')?></h1><p><?= $isAdmin ? 'Main Admin · All Branches' : ($isBranchHead ? 'Branch Head · Assigned Branches' : ($isDirector ? 'Director · Assigned Branches' : e(($_SESSION['branch_name']??'Branch').' ('.($_SESSION['branch_code']??'').')')) ) ?></p></div><div class="hero-banner"><img src="assets/agilavetri-logo.png" alt=""><div><b>AVG STOCK PLUS</b><small>PEOPLE&nbsp; | &nbsp;GROWTH&nbsp; | &nbsp;TRUST</small></div></div></div>
<div class="stats colorful-stats">
  <div class="stat-card stat-blue"><span class="stat-icon">♟</span><div><label>Total Customers</label><strong><?=$customers?></strong></div><span class="stat-chart">↗</span></div>
  <div class="stat-card stat-green"><span class="stat-icon">₹</span><div><label>Today's Collection</label><strong><?=money($today)?></strong></div><span class="stat-chart">▥</span></div>
  <div class="stat-card stat-orange"><span class="stat-icon">▦</span><div><label>This Month's Collection</label><strong><?=money($month)?></strong></div><span class="stat-chart">▥</span></div>
</div>
<!-- Dashboard quick-action cards removed; use the left sidebar navigation. -->
<div class="dashboard-panels">
<section class="panel recent-panel"><div class="panel-heading"><h2><span>◷</span> Recent Payments</h2><a href="old_bills.php" class="view-link">Old Bills / View All</a></div>
<?php if(!$recent): ?><div class="empty-state"><div class="empty-icon">▤<b>＋</b></div><strong>No payments found</strong><p>Start by creating a new payment.</p><a class="button" href="payment.php">New Payment / Bill</a></div><?php else: ?><div class="scroll"><table><tr><th># / Receipt</th><th>Date</th><th>Customer</th><th>Branch</th><th>Scheme</th><th>Amount</th><th>Action</th></tr><?php foreach($recent as $r): ?><tr><td><?=e($r['receipt_no'])?></td><td><?=e(($r['bill_date'] ? date('d M Y',strtotime($r['bill_date'])) : date('d M Y',strtotime($r['paid_at']))))?></td><td><?=e($r['customer_name'])?></td><td><?=e($r['branch_code']??'HO')?></td><td><?=e($r['scheme_name'])?></td><td><b><?=money($r['amount'])?></b></td><td><a href="receipt.php?id=<?=$r['id']?>">View</a><?php if(is_main_admin()): ?> <a href="edit_payment.php?id=<?=$r['id']?>">Edit</a> <form method="post" action="delete_payment.php" class="inline-form" onsubmit="return confirm('Delete receipt <?=e($r['receipt_no'])?> permanently? This cannot be undone.');"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="id" value="<?=$r['id']?>"><button type="submit" style="background:#d92343">Delete</button></form><?php endif; ?></td></tr><?php endforeach; ?></table></div><?php endif; ?>
</section>
<section class="panel branch-panel"><div class="panel-heading"><h2><span>▥</span> Branch Collection <small>(This Month)</small></h2><?php if($isAdmin): ?><a href="reports.php" class="view-link">View Report</a><?php endif; ?></div>
<div class="branch-table"><div class="branch-table-head"><span>Branch</span><span>Total Customers</span><span>Total Collection</span><?php if($canViewPayout): ?><span>Incentive / Payout</span><?php endif; ?></div>
<?php $branchColors=['branch-row-blue','branch-row-green','branch-row-orange','branch-row-purple']; foreach($branchRows as $i=>$br): $branchPayout=(float)($br['payout']??0); ?><div class="branch-row <?= $branchColors[$i%4] ?>"><span><i><?=e(strtoupper(substr($br['branch_code'],0,2)))?></i><?=e($br['branch_name'].' ('.$br['branch_code'].')')?></span><b><?=$br['customer_count']?></b><strong><?=money($br['collection'])?></strong><?php if($canViewPayout): ?><strong style="color:#087443"><?=money($branchPayout)?></strong><?php endif; ?></div><?php endforeach; ?>
<div class="branch-row branch-total"><b>Total</b><b><?=array_sum(array_map(fn($r)=>(int)$r['customer_count'],$branchRows))?></b><strong><?=money($branchTotal)?></strong><?php if($canViewPayout): ?><strong style="color:#087443"><?=money($branchPayoutTotal)?></strong><?php endif; ?></div></div>
<?php if($canViewPayout): ?><div style="margin-top:12px;text-align:right"><a href="branch_payout.php" class="view-link">Open Branch Incentive / Payout →</a></div><?php endif; ?>
</section>
</div>
<?php require 'footer.php'; ?>
