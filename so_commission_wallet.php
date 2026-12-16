<?php
require_once __DIR__ . '/config.php';
login_required();

// Remove orphan commission rows left behind by bills deleted before the delete handler
// was updated. Only ledger rows whose payment no longer exists are removed.
try {
    $pdo->exec("DELETE l FROM so_commission_ledger l LEFT JOIN payments p ON p.id = l.payment_id WHERE p.id IS NULL");
} catch (Throwable $e) {
    // Keep the wallet usable if this database account does not permit cleanup; the queries below
    // still exclude orphan ledger rows.
    error_log('SO commission orphan cleanup failed: ' . $e->getMessage());
}

$u = $pdo->prepare('SELECT role, position, branch_id, full_name FROM users WHERE id=? LIMIT 1');
$u->execute([(int)($_SESSION['uid'] ?? 0)]);
$current = $u->fetch(PDO::FETCH_ASSOC) ?: [];
$role = strtolower(trim((string)($current['role'] ?? ($_SESSION['role'] ?? ''))));
$position = strtoupper(trim((string)($current['position'] ?? ($_SESSION['position'] ?? ''))));
$isAdmin = is_main_admin();
$isBranchAdmin = $role === 'branch_admin' || $position === 'BM';
$isSO = in_array($position, ['SO','OA'], true);
if (!$isAdmin && !$isBranchAdmin && !$isSO) {
    http_response_code(403);
    exit('SO / OA Commission Wallet is available to Main Admin, Branch Admin, and SO accounts only.');
}
$branchId = (int)($current['branch_id'] ?? current_branch_id());
if (($isBranchAdmin || $isSO) && $branchId < 1) {
    http_response_code(403);
    exit('Your account has no branch assigned. Ask Main Admin to assign a branch.');
}
$branches = $isAdmin ? $pdo->query("SELECT id, branch_name, branch_code FROM branches WHERE active=1 ORDER BY branch_name")->fetchAll() : [];
$selectedBranch = $isAdmin ? (int)($_GET['branch_id'] ?? 0) : $branchId;
$selectedEmployee = ($isAdmin || $isBranchAdmin) ? trim((string)($_GET['employee'] ?? '')) : trim((string)($current['full_name'] ?? $_SESSION['full_name'] ?? ''));
$selectedCategory = trim((string)($_GET['category'] ?? ''));
$categories = [
 'new_business' => 'New Business',
 'monthly_card_renewal' => 'Monthly Card Renewal',
 'monthly_gold_card_renewal' => 'Monthly Gold Card Renewal'
];
$where = ["l.position IN ('SO','OA')"];
$params = [];
if ($isBranchAdmin || $isSO) { $where[]='l.branch_id=?'; $params[]=$branchId; }
if ($isAdmin && $selectedBranch > 0) { $where[]='l.branch_id=?'; $params[]=$selectedBranch; }
if ($selectedEmployee !== '') { $where[]='LOWER(TRIM(l.employee_name))=LOWER(TRIM(?))'; $params[]=$selectedEmployee; }
if ($selectedCategory !== '' && isset($categories[$selectedCategory])) { $where[]='l.commission_category=?'; $params[]=$selectedCategory; }
$whereSql = implode(' AND ', $where);
$summarySql = "SELECT l.employee_name,l.position,l.branch_id,b.branch_name,b.branch_code,
 COALESCE(MAX(t.account_holder),'') AS account_holder, COALESCE(MAX(t.bank_name),'') AS bank_name,
 COALESCE(MAX(t.account_number),'') AS account_number, COALESCE(MAX(t.ifsc_code),'') AS ifsc_code, COALESCE(MAX(t.bank_branch),'') AS bank_branch,
 COUNT(*) AS bill_count,COALESCE(SUM(l.collection_amount),0) AS total_collection,
 COALESCE(SUM(l.commission_amount),0) AS total_commission,
 COALESCE(SUM(CASE WHEN YEAR(l.paid_at)=YEAR(CURDATE()) AND MONTH(l.paid_at)=MONTH(CURDATE()) THEN l.collection_amount ELSE 0 END),0) AS month_collection,
 COALESCE(SUM(CASE WHEN YEAR(l.paid_at)=YEAR(CURDATE()) AND MONTH(l.paid_at)=MONTH(CURDATE()) THEN l.commission_amount ELSE 0 END),0) AS month_commission,
 COALESCE(SUM(CASE WHEN l.commission_category='new_business' THEN l.collection_amount ELSE 0 END),0) AS new_business_collection,
 COALESCE(SUM(CASE WHEN l.commission_category='new_business' THEN l.commission_amount ELSE 0 END),0) AS new_business_commission,
 COALESCE(SUM(CASE WHEN l.commission_category='monthly_card_renewal' THEN l.collection_amount ELSE 0 END),0) AS card_renewal_collection,
 COALESCE(SUM(CASE WHEN l.commission_category='monthly_card_renewal' THEN l.commission_amount ELSE 0 END),0) AS card_renewal_commission,
 COALESCE(SUM(CASE WHEN l.commission_category='monthly_gold_card_renewal' THEN l.collection_amount ELSE 0 END),0) AS gold_renewal_collection,
 COALESCE(SUM(CASE WHEN l.commission_category='monthly_gold_card_renewal' THEN l.commission_amount ELSE 0 END),0) AS gold_renewal_commission
 FROM so_commission_ledger l INNER JOIN payments p_exists ON p_exists.id=l.payment_id LEFT JOIN branches b ON b.id=l.branch_id
 LEFT JOIN collection_team t ON t.branch_id=l.branch_id AND t.position IN ('SO','OA') AND LOWER(TRIM(CONVERT(t.full_name USING utf8mb4))) COLLATE utf8mb4_unicode_ci = LOWER(TRIM(CONVERT(l.employee_name USING utf8mb4))) COLLATE utf8mb4_unicode_ci AND t.active=1
 WHERE $whereSql
 GROUP BY l.employee_name,l.position,l.branch_id,b.branch_name,b.branch_code ORDER BY b.branch_name,l.employee_name";
$stmt=$pdo->prepare($summarySql); $stmt->execute($params); $rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
$totals=['collection'=>0,'commission'=>0,'month_collection'=>0,'month_commission'=>0];
foreach($rows as $r){$totals['collection']+=(float)$r['total_collection'];$totals['commission']+=(float)$r['total_commission'];$totals['month_collection']+=(float)$r['month_collection'];$totals['month_commission']+=(float)$r['month_commission'];}
$detailSql = "SELECT l.*,b.branch_name,b.branch_code,c.customer_name,p.method FROM so_commission_ledger l
 INNER JOIN payments p ON p.id=l.payment_id LEFT JOIN branches b ON b.id=l.branch_id LEFT JOIN customers c ON c.id=p.customer_id
 WHERE $whereSql ORDER BY l.paid_at DESC,l.id DESC";
$detailStmt=$pdo->prepare($detailSql); $detailStmt->execute($params); $details=$detailStmt->fetchAll(PDO::FETCH_ASSOC);
if (($_GET['export'] ?? '') === 'excel') {
 $filename='so_commission_wallet_'.date('Ymd_His').'.csv';
 header('Content-Type: text/csv; charset=UTF-8'); header('Content-Disposition: attachment; filename="'.$filename.'"'); header('Cache-Control: no-store, no-cache, must-revalidate');
 $out=fopen('php://output','w'); fwrite($out,"\xEF\xBB\xBF");
 fputcsv($out,['AVG STOCK PLUS - SO COMMISSION WALLET']);
 fputcsv($out,['Employee','Position','Branch','Account Holder','Bank Name','Account Number','IFSC','Bank Branch','Bills','Total Collection','New Business Collection','New Business Commission (20%)','Monthly Card Renewal Collection','Monthly Card Renewal Commission (15%)','Monthly Gold Card Renewal Collection','Monthly Gold Card Renewal Commission (15%)','Total Commission','This Month Collection','This Month Commission']);
 foreach($rows as $r) fputcsv($out,[$r['employee_name'],$r['position'],($r['branch_name']??''). ' ('.($r['branch_code']??'').')',$r['account_holder'],$r['bank_name'],$r['account_number'],$r['ifsc_code'],$r['bank_branch'],$r['bill_count'],$r['total_collection'],$r['new_business_collection'],$r['new_business_commission'],$r['card_renewal_collection'],$r['card_renewal_commission'],$r['gold_renewal_collection'],$r['gold_renewal_commission'],$r['total_commission'],$r['month_collection'],$r['month_commission']]);
 fputcsv($out,[]); fputcsv($out,['Date / Time','Receipt','Customer','SO','Branch','Category','Collection','Rate','Commission','Payment Method']);
 foreach($details as $d) fputcsv($out,[date('d M Y h:i A',strtotime($d['paid_at'])),preg_replace('/^AGV\//i','AVG/',$d['receipt_no']),$d['customer_name']??'—',$d['employee_name'],($d['branch_name']??'').' ('.($d['branch_code']??'').')',$categories[$d['commission_category']]??$d['commission_category'],$d['collection_amount'],number_format((float)$d['commission_rate']*100,2).'%',$d['commission_amount'],$d['method']??'—']);
 fclose($out); exit;
}
$title='SO / OA Commission Wallet'; require 'header.php';
?>
<style>
.scw-hero{background:linear-gradient(120deg,#0b3a87,#1768cf,#642bd1);color:#fff;border-radius:16px;padding:22px;margin-bottom:18px}.scw-hero h1{margin:0 0 6px;font-size:25px}.scw-hero p{margin:0;opacity:.9}.scw-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:16px 0}.scw-stat,.scw-panel{background:#fff;border:1px solid #dbe7f8;border-radius:14px;padding:16px;margin:14px 0;box-shadow:0 3px 12px #12366c0a}.scw-stat label{display:block;color:#63718a;font-size:13px;margin-bottom:8px}.scw-stat strong{font-size:21px;color:#0b3474}.scw-filters{display:flex;gap:12px;align-items:end;flex-wrap:wrap}.scw-filters label{display:block;font-size:13px;font-weight:700;margin-bottom:6px}.scw-filters input,.scw-filters select{min-width:165px;padding:10px;border:1px solid #cbd8ed;border-radius:8px;background:#fff}.scw-scroll{overflow-x:auto}.scw-table{width:100%;border-collapse:collapse;font-size:12px}.scw-table th,.scw-table td{padding:10px;border-bottom:1px solid #e7edf7;text-align:left;white-space:nowrap}.scw-table th{background:#f0f5ff;color:#243d65}.scw-money{font-weight:800;color:#087b43}.scw-note{padding:12px;background:#fff8e8;border:1px solid #f4d48b;border-radius:10px;color:#765411;font-size:13px;line-height:1.5}@media(max-width:900px){.scw-stats{grid-template-columns:repeat(2,minmax(0,1fr))}}@media(max-width:520px){.scw-stats{grid-template-columns:1fr}.scw-hero h1{font-size:21px}.scw-panel{padding:12px}}
</style>
<section class="scw-hero"><h1>₹ SO / OA Commission Wallet</h1><p>Automatic employee-wise commission calculated from saved SO collections.</p></section>
<div class="scw-stats">
 <div class="scw-stat"><label>Total SO Collection</label><strong><?=money($totals['collection'])?></strong></div>
 <div class="scw-stat"><label>Total Commission Wallet</label><strong><?=money($totals['commission'])?></strong></div>
 <div class="scw-stat"><label>This Month Collection</label><strong><?=money($totals['month_collection'])?></strong></div>
 <div class="scw-stat"><label>This Month Commission</label><strong><?=money($totals['month_commission'])?></strong></div>
</div>
<section class="scw-panel"><h2 style="margin-top:0">Filter SO Wallets</h2><form method="get" class="scw-filters">
<?php if($isAdmin): ?><div><label>Branch</label><select name="branch_id"><option value="0">All Branches</option><?php foreach($branches as $b): ?><option value="<?=$b['id']?>" <?=$selectedBranch===(int)$b['id']?'selected':''?>><?=e($b['branch_name'].' ('.$b['branch_code'].')')?></option><?php endforeach; ?></select></div><?php elseif($isBranchAdmin): ?><div><label>Branch</label><input readonly value="<?=e($_SESSION['branch_name']??('Branch #'.$branchId))?>"></div><?php endif; ?>
<?php if($isAdmin||$isBranchAdmin): ?><div><label>SO name</label><input name="employee" value="<?=e($selectedEmployee)?>" placeholder="All SOs"></div><?php endif; ?>
<div><label>Payment category</label><select name="category"><option value="">All categories</option><?php foreach($categories as $key=>$label): ?><option value="<?=e($key)?>" <?=$selectedCategory===$key?'selected':''?>><?=e($label)?></option><?php endforeach; ?></select></div><button class="button" type="submit">Apply Filter</button><button class="button" type="submit" name="export" value="excel">Download Excel</button><a class="button secondary" href="so_commission_wallet.php">Reset</a></form></section>
<section class="scw-panel"><h2 style="margin-top:0">Individual SO Commission Summary</h2><div class="scw-scroll"><table class="scw-table"><thead><tr><?php if($isAdmin||$isBranchAdmin): ?><th>SO Employee</th><th>Branch</th><th>Bank Account Details</th><?php endif; ?><th>Bills</th><th>Total Collection</th><th>New Business (20%)</th><th>Monthly Card Renewal (15%)</th><th>Gold Card Renewal (15%)</th><th>Total Commission</th><th>This Month Commission</th></tr></thead><tbody>
<?php if(!$rows): ?><tr><td colspan="9" style="padding:24px;text-align:center;color:#68778f">No SO commission records found for this filter.</td></tr><?php else: foreach($rows as $r): ?><tr><?php if($isAdmin||$isBranchAdmin): ?><td><strong><?=e($r['employee_name'])?></strong></td><td><?=e(($r['branch_name']??'Unknown').' ('.($r['branch_code']??'').')')?></td><td><?php if(trim((string)$r['account_number'])!==''): ?><strong><?=e($r['account_holder'])?></strong><br><?=e($r['bank_name'])?><br>Account: <?=e($r['account_number'])?><br>IFSC: <?=e($r['ifsc_code'])?><br>Branch: <?=e($r['bank_branch'])?><?php else: ?><span style="color:#8b95a7">Bank details not added</span><?php endif; ?></td><?php endif; ?><td><?=number_format((int)$r['bill_count'])?></td><td><?=money($r['total_collection'])?></td><td><?=money($r['new_business_commission'])?><br><small>Collection: <?=money($r['new_business_collection'])?></small></td><td><?=money($r['card_renewal_commission'])?><br><small>Collection: <?=money($r['card_renewal_collection'])?></small></td><td><?=money($r['gold_renewal_commission'])?><br><small>Collection: <?=money($r['gold_renewal_collection'])?></small></td><td class="scw-money"><?=money($r['total_commission'])?></td><td class="scw-money"><?=money($r['month_commission'])?></td></tr><?php endforeach; endif; ?>
</tbody></table></div></section>
<section class="scw-panel"><h2 style="margin-top:0">SO Collection & Commission Details</h2><p style="color:#66758d;font-size:13px">All matching payment records are shown; no 200-record limit.</p><div class="scw-scroll"><table class="scw-table"><thead><tr><th>Date / Time</th><th>Receipt</th><th>Customer</th><th>SO Employee</th><th>Branch</th><th>Category</th><th>Collection</th><th>Rate</th><th>Commission</th><th>Method</th></tr></thead><tbody>
<?php if(!$details): ?><tr><td colspan="10" style="padding:24px;text-align:center;color:#68778f">No payment details found.</td></tr><?php else: foreach($details as $d): ?><tr><td><?=e(date('d M Y h:i A',strtotime($d['paid_at'])))?></td><td><?=e(preg_replace('/^AGV\//i','AVG/',$d['receipt_no']))?></td><td><?=e($d['customer_name']??'—')?></td><td><?=e($d['employee_name'])?></td><td><?=e(($d['branch_name']??'Unknown').' ('.($d['branch_code']??'').')')?></td><td><?=e($categories[$d['commission_category']]??$d['commission_category'])?></td><td><?=money($d['collection_amount'])?></td><td><?=number_format((float)$d['commission_rate']*100,2)?>%</td><td class="scw-money"><?=money($d['commission_amount'])?></td><td><?=e($d['method']??'—')?></td></tr><?php endforeach; endif; ?>
</tbody></table></div></section>
<div class="scw-note"><strong>Commission rules:</strong> New Business = 20%; Monthly Card Renewal = 15%; Monthly Gold Card Renewal = 15%. Example: ₹20,000 New Business gives ₹4,000 commission; ₹20,000 renewal gives ₹3,000. Commission records are recalculated when a bill is edited and removed when a bill is deleted. This is an internal calculated wallet balance, not an automatic bank payout. Older bills are initially categorized as New Business because the previous billing form did not store a category; edit an older bill to correct its category if it was a renewal.</div>
<?php require 'footer.php'; ?>
