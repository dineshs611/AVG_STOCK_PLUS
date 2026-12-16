<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/gold_monthly_helpers.php';
login_required();

$isAdmin = is_main_admin();

/*
 * Gold Monthly tracking exclusions.
 * This only hides selected customer/branch records from this tracking page.
 * It does NOT delete customers, bills, payments, OCR, UTR, wallet or commission data.
 */
$pdo->exec("CREATE TABLE IF NOT EXISTS gold_monthly_tracking_hidden (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    customer_id INT NOT NULL,
    branch_id INT NOT NULL,
    hidden_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hidden_customer_branch (customer_id, branch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

if ($isAdmin && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'hide_current_gold_monthly') {
    $pdo->beginTransaction();
    try {
        $rowsToHide = $pdo->query("SELECT DISTINCT p.customer_id, p.branch_id
            FROM payments p
            INNER JOIN schemes s ON s.id=p.scheme_id
            WHERE LOWER(TRIM(COALESCE(s.scheme_name,''))) LIKE '%monthly gold card%'
              AND COALESCE(p.payment_status, CASE WHEN p.method='Cash' THEN 'pending' ELSE 'approved' END)='approved'")->fetchAll();
        $ins = $pdo->prepare("INSERT IGNORE INTO gold_monthly_tracking_hidden (customer_id, branch_id) VALUES (?, ?)");
        foreach ($rowsToHide as $rh) $ins->execute([(int)$rh['customer_id'], (int)$rh['branch_id']]);
        $pdo->commit();
        header('Location: gold_monthly_tracking.php?hidden=1');
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
    }
}
$hiddenNotice = isset($_GET['hidden']);
// Repair any older Gold Monthly bills that were stored as one row (e.g. ₹10,000)
// so the tracker always shows one ₹5,000 slot per renewal month.
reconcile_all_gold_monthly_allocations($pdo);

$isBranchHead = is_branch_head();
$isDirector = is_director();
$branchId = current_branch_id();
$assignedIds = $isBranchHead ? assigned_branch_ids() : ($isDirector ? director_assigned_branch_ids() : []);
if (($isBranchHead || $isDirector) && !$assignedIds && $branchId > 0) $assignedIds = [$branchId];

$branches = $pdo->query("SELECT id,branch_name,branch_code FROM branches WHERE active=1 ORDER BY branch_name")->fetchAll();
$selectedBranch = $isAdmin ? (int)($_GET['branch_id'] ?? 0) : 0;
$customerSearch = trim((string)($_GET['q'] ?? ''));
$statusFilter = strtolower(trim((string)($_GET['status'] ?? 'all')));
if (!in_array($statusFilter, ['all','active','completed'], true)) $statusFilter = 'all';

// Monthly Gold Card payments are read from the existing payment records.
// No OCR/payment validation logic is changed by this page.
$where = ["LOWER(TRIM(COALESCE(s.scheme_name,''))) LIKE '%monthly gold card%'", "COALESCE(p.payment_status, CASE WHEN p.method='Cash' THEN 'pending' ELSE 'approved' END)='approved'"];
$params = [];
$where[] = "NOT EXISTS (SELECT 1 FROM gold_monthly_tracking_hidden hgm WHERE hgm.customer_id=p.customer_id AND hgm.branch_id=p.branch_id)";
if ($isAdmin) {
    if ($selectedBranch > 0) { $where[] = 'p.branch_id=?'; $params[] = $selectedBranch; }
} elseif (($isBranchHead || $isDirector) && $assignedIds) {
    $marks = implode(',', array_fill(0, count($assignedIds), '?'));
    $where[] = "p.branch_id IN ($marks)";
    foreach ($assignedIds as $id) $params[] = $id;
} else {
    $where[] = 'p.branch_id=?'; $params[] = $branchId;
}

$sql = "SELECT p.id,p.customer_id,p.branch_id,p.amount,p.bill_date,p.paid_at,
               c.customer_name,c.customer_code,c.phone,
               b.branch_name,b.branch_code,s.scheme_name
        FROM payments p
        INNER JOIN customers c ON c.id=p.customer_id
        INNER JOIN schemes s ON s.id=p.scheme_id
        LEFT JOIN branches b ON b.id=p.branch_id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY c.customer_name, COALESCE(p.bill_date,DATE(p.paid_at)), p.id";
$stmt = $pdo->prepare($sql); $stmt->execute($params); $payments = $stmt->fetchAll();

// Advance-paid Gold Monthly Card months are stored as individual month slots.
try {
    $aw=[]; $ap=[];
    if($isAdmin){ if($selectedBranch>0){$aw[]='g.branch_id=?';$ap[]=$selectedBranch;} }
    elseif(($isBranchHead||$isDirector)&&$assignedIds){$marks=implode(',',array_fill(0,count($assignedIds),'?'));$aw[]="g.branch_id IN ($marks)";foreach($assignedIds as $id)$ap[]=$id;}
    else{$aw[]='g.branch_id=?';$ap[]=$branchId;}
    $aw[]="COALESCE(p.payment_status,'approved')='approved'";
    if ($customerSearch !== '') { $aw[] = '(c.customer_name LIKE ? OR c.customer_code LIKE ? OR c.phone LIKE ?)'; $alike = '%' . $customerSearch . '%'; array_push($ap, $alike, $alike, $alike); }
    $allocSql="SELECT g.payment_id,g.customer_id,g.branch_id,g.amount,g.month_start,c.customer_name,c.customer_code,c.phone,b.branch_name,b.branch_code,s.scheme_name,p.amount AS payment_amount,COALESCE(p.gold_month_count,1) AS gold_month_count FROM gold_monthly_payment_months g INNER JOIN payments p ON p.id=g.payment_id INNER JOIN customers c ON c.id=g.customer_id INNER JOIN schemes s ON s.id=g.scheme_id LEFT JOIN branches b ON b.id=g.branch_id WHERE ".implode(' AND ',$aw)." ORDER BY c.customer_name,g.month_start,g.id";
    $as=$pdo->prepare($allocSql);$as->execute($ap);$allocRows=$as->fetchAll();
    if($allocRows){
        $goldAllocations=$allocRows;
        // Keep all payment rows so customers/total collection are still visible.
        // Allocation rows are used separately for the month slots below.
    } else { $goldAllocations=[]; }
} catch(Throwable $e) { $goldAllocations = []; }

// Historical Excel-imported Gold Monthly months are kept separately from real
// payment transactions so importing the manual register never changes billing,
// wallet, OCR or UTR reports. They are merged into the tracking calendar only.
$excelGoldRows = [];
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS gold_monthly_excel_imports (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, import_batch VARCHAR(40) NOT NULL, customer_id INT NOT NULL, branch_id INT NOT NULL, scheme_id INT NOT NULL, source_date DATE NOT NULL, month_start DATE NOT NULL, amount DECIMAL(12,2) NOT NULL DEFAULT 0, months_count INT NOT NULL DEFAULT 1, collector_name VARCHAR(190) NULL, source_row INT NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_excel_customer_month (customer_id,branch_id,month_start), KEY idx_excel_batch(import_batch), KEY idx_excel_customer(customer_id,branch_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $ew=[]; $ep=[];
    if($isAdmin){ if($selectedBranch>0){$ew[]='g.branch_id=?';$ep[]=$selectedBranch;} }
    elseif(($isBranchHead||$isDirector)&&$assignedIds){$marks=implode(',',array_fill(0,count($assignedIds),'?'));$ew[]="g.branch_id IN ($marks)";foreach($assignedIds as $id)$ep[]=$id;}
    else{$ew[]='g.branch_id=?';$ep[]=$branchId;}
    $ew[] = "NOT EXISTS (SELECT 1 FROM gold_monthly_tracking_hidden hgm WHERE hgm.customer_id=g.customer_id AND hgm.branch_id=g.branch_id)";
    if($customerSearch!==''){ $ew[]='(c.customer_name LIKE ? OR c.customer_code LIKE ? OR c.phone LIKE ?)'; $like='%'.$customerSearch.'%'; array_push($ep,$like,$like,$like); }
    $eq="SELECT g.id AS excel_id,g.customer_id,g.branch_id,g.amount,g.month_start,g.source_date,g.months_count,c.customer_name,c.customer_code,c.phone,b.branch_name,b.branch_code,s.scheme_name FROM gold_monthly_excel_imports g INNER JOIN customers c ON c.id=g.customer_id INNER JOIN schemes s ON s.id=g.scheme_id LEFT JOIN branches b ON b.id=g.branch_id WHERE ".($ew?implode(' AND ',$ew):'1=1')." ORDER BY c.customer_name,g.month_start,g.id";
    $es=$pdo->prepare($eq);$es->execute($ep);$excelGoldRows=$es->fetchAll();
} catch(Throwable $e) { $excelGoldRows=[]; }

function ym_from_row($r) {
    $d = !empty($r['bill_date']) ? $r['bill_date'] : substr((string)$r['paid_at'], 0, 10);
    return substr($d,0,7);
}
function month_label($ym) {
    $t = DateTime::createFromFormat('!Y-m-d', $ym . '-01');
    return $t ? $t->format('M Y') : $ym;
}
function month_add($ym, $n) {
    $t = DateTime::createFromFormat('!Y-m-d', $ym . '-01');
    if (!$t) return $ym;
    $t->modify(($n >= 0 ? '+' : '') . $n . ' month');
    return $t->format('Y-m');
}
function month_diff($from, $to) {
    $a = DateTime::createFromFormat('!Y-m-d', $from . '-01');
    $b = DateTime::createFromFormat('!Y-m-d', $to . '-01');
    if (!$a || !$b) return 0;
    return ((int)$b->format('Y') - (int)$a->format('Y')) * 12 + ((int)$b->format('n') - (int)$a->format('n'));
}

$groups = [];
$allocationMap = [];
foreach (($goldAllocations ?? []) as $a) {
    $key = (int)$a['customer_id'] . ':' . (int)$a['branch_id'];
    $allocationMap[$key][] = $a;
}
foreach ($payments as $p) {
    // Keep customer tracking branch-specific so one branch's monthly data never merges into another branch.
    $key = (int)$p['customer_id'] . ':' . (int)$p['branch_id'];
    if (!isset($groups[$key])) {
        $groups[$key] = [
            'customer_id'=>$key,
            'customer_name'=>$p['customer_name'],
            'customer_code'=>$p['customer_code'] ?: customer_display_code($key),
            'phone'=>$p['phone'],
            'branch_id'=>(int)$p['branch_id'],
            'branch_name'=>$p['branch_name'] ?: 'Unknown Branch',
            'branch_code'=>$p['branch_code'] ?: '',
            'start_month'=>ym_from_row($p),
            'months'=>[],
            'total_paid'=>0.0,
            'last_payment'=>null,
            'advance_payments'=>[],
        ];
    }
    $ym = ym_from_row($p);
    $groups[$key]['total_paid'] += (float)$p['amount'];
    $groups[$key]['last_payment'] = $ym;
    if ($ym < $groups[$key]['start_month']) $groups[$key]['start_month'] = $ym;
    $gmCount = max(1, min(11, (int)($p['gold_month_count'] ?? 1)));
    if ($gmCount > 1) {
        $groups[$key]['advance_payments'][] = ['amount'=>(float)$p['amount'], 'months'=>$gmCount, 'date'=>$ym];
    }
    // If an allocation row exists it will be applied below. Otherwise the
    // tracker must still be able to display an existing approved payment.
    // Use the same sequential next-unpaid-month rule as the Gold Monthly
    // payment logic, so older payments and advance payments are visible even
    // when their allocation rows were not created.
    if ($ym < $groups[$key]['start_month']) $groups[$key]['start_month'] = $ym;
}
foreach (($goldAllocations ?? []) as $a) {
    $key = (int)$a['customer_id'] . ':' . (int)$a['branch_id'];
    if (!isset($groups[$key])) continue;
    $ym = substr((string)$a['month_start'], 0, 7);
    $groups[$key]['months'][$ym] = (float)$a['amount'];
    if ($ym < $groups[$key]['start_month']) $groups[$key]['start_month'] = $ym;
}

// Fallback allocation for approved payments that do not have allocation rows.
// This is display-only: it never writes to the database and does not change
// billing, OCR, UTR, wallet or approval logic. It guarantees that existing
// Gold Monthly payments always appear in the 11-month tracker.
$allocatedPaymentIds = [];
foreach (($goldAllocations ?? []) as $a) {
    $allocatedPaymentIds[(int)$a['payment_id']] = true;
}
foreach ($payments as $p) {
    $pid = (int)$p['id'];
    if (isset($allocatedPaymentIds[$pid])) continue;
    $key = (int)$p['customer_id'] . ':' . (int)$p['branch_id'];
    if (!isset($groups[$key])) continue;
    $count = max(1, min(11, (int)($p['gold_month_count'] ?? 0)));
    if ($count <= 1) {
        $derived = gold_month_count_from_amount((float)$p['amount']);
        if ($derived > 0) $count = $derived;
    }
    $count = max(1, min(11, $count));
    $cursor = new DateTime(substr($groups[$key]['start_month'], 0, 7) . '-01');
    $guard = 0;
    $amountPerMonth = GOLD_MONTHLY_INSTALLMENT;
    while ($guard < 240 && isset($groups[$key]['months'][$cursor->format('Y-m')])) {
        $cursor->modify('+1 month');
        $guard++;
    }
    for ($m = 0; $m < $count && $guard < 240; $m++) {
        while (isset($groups[$key]['months'][$cursor->format('Y-m')])) {
            $cursor->modify('+1 month');
            $guard++;
        }
        if ($guard >= 240) break;
        $slotYm = $cursor->format('Y-m');
        $remaining = max(0, (float)$p['amount'] - ($m * $amountPerMonth));
        $slotAmount = ($m === $count - 1 && $remaining > 0) ? $remaining : $amountPerMonth;
        if ($slotAmount <= 0) $slotAmount = $amountPerMonth;
        $groups[$key]['months'][$slotYm] = (float)$slotAmount;
        $cursor->modify('+1 month');
        $guard++;
    }
}

foreach (($excelGoldRows ?? []) as $x) {
    $key = (int)$x['customer_id'] . ':' . (int)$x['branch_id'];
    if (!isset($groups[$key])) {
        $groups[$key] = [
            'customer_id'=>$key,
            'customer_name'=>$x['customer_name'],
            'customer_code'=>$x['customer_code'] ?: customer_display_code((int)$x['customer_id']),
            'phone'=>$x['phone'],
            'branch_id'=>(int)$x['branch_id'],
            'branch_name'=>$x['branch_name'] ?: 'Unknown Branch',
            'branch_code'=>$x['branch_code'] ?: '',
            'start_month'=>substr((string)$x['month_start'],0,7),
            'months'=>[],
            'total_paid'=>0.0,
            'last_payment'=>null,
            'advance_payments'=>[],
        ];
    }
    $ym=substr((string)$x['month_start'],0,7);
    $groups[$key]['months'][$ym]=(float)$x['amount'];
    $groups[$key]['total_paid'] += (float)$x['amount'];
    if($ym < $groups[$key]['start_month']) $groups[$key]['start_month']=$ym;
    $groups[$key]['last_payment']=$ym;
}

// Apply the search to the final combined set so imported-only customers are searchable too.
if($customerSearch!==''){
    $needleSearch=mb_strtolower($customerSearch);
    $groups=array_filter($groups,function($g)use($needleSearch){
        return str_contains(mb_strtolower((string)$g['customer_name']),$needleSearch)
            || str_contains(mb_strtolower((string)$g['customer_code']),$needleSearch)
            || str_contains((string)$g['phone'],$needleSearch);
    });
}

$currentMonth = date('Y-m');
$rows = [];
foreach ($groups as $g) {
    // A Gold Monthly customer can finish one 11-month cycle and later renew.
    // Build the display from consecutive paid slots in groups of 11 so a new
    // payment after completion starts a fresh cycle instead of being hidden.
    $paidMonthsSorted = array_keys($g['months']);
    usort($paidMonthsSorted, function($a,$b){ return strcmp($a,$b); });
    $cycles = [];
    if ($paidMonthsSorted) {
        foreach ($paidMonthsSorted as $idx => $ym) {
            $cycleNo = intdiv($idx, 11);
            if (!isset($cycles[$cycleNo])) {
                $cycles[$cycleNo] = [
                    'start_month' => $ym,
                    'months' => [],
                    'paid_count' => 0,
                ];
            }
            $cycles[$cycleNo]['months'][$ym] = (float)$g['months'][$ym];
            $cycles[$cycleNo]['paid_count']++;
        }
    } else {
        $cycles[] = ['start_month'=>$g['start_month'],'months'=>[],'paid_count'=>0];
    }
    $currentCycleIndex = max(0, count($cycles)-1);
    $cycle = $cycles[$currentCycleIndex];
    $cycleStart = $cycle['start_month'];

    $paidCount = (int)$cycle['paid_count'];
    $elapsedPending = 0; $slots = [];
    for ($i=0; $i<11; $i++) {
        $ym = month_add($cycleStart, $i);
        $paid = isset($cycle['months'][$ym]);
        $isFuture = $i > month_diff($cycleStart, $currentMonth);
        if (!$isFuture && !$paid) $elapsedPending++;
        $slots[] = ['ym'=>$ym,'label'=>month_label($ym),'paid'=>$paid,'amount'=>$cycle['months'][$ym] ?? 0,'future'=>$isFuture];
    }
    $completed = $paidCount >= 11;
    $completedCycles = max(0, count($cycles)-1) + ($completed ? 1 : 0);
    $rows[] = $g + [
        'cycle_start'=>$cycleStart,
        'cycle_number'=>$currentCycleIndex + 1,
        'previous_cycles'=>$currentCycleIndex,
        'completed_cycles'=>$completedCycles,
        'paid_count'=>$paidCount,
        'pending_count'=>$elapsedPending,
        'completed'=>$completed,
        'slots'=>$slots,
        'current_index'=>month_diff($cycleStart, $currentMonth),
    ];
}
if ($statusFilter === 'active') {
    $rows = array_values(array_filter($rows, fn($r) => !$r['completed']));
} elseif ($statusFilter === 'completed') {
    $rows = array_values(array_filter($rows, fn($r) => $r['completed']));
}
usort($rows, fn($a,$b)=>strtolower($a['customer_name']) <=> strtolower($b['customer_name']));

$totalCustomers=count($rows); $completedCount=0; $pendingCount=0; $activeCount=0; $totalCollection=0.0;
foreach($rows as $r){$completedCount += $r['completed']?1:0; $pendingCount += $r['pending_count']; $activeCount += $r['completed']?0:1; $totalCollection += $r['total_paid'];}
$title='Gold Monthly Card Tracking';
require 'header.php';
?>
<style>
.gm-hero{background:linear-gradient(120deg,#0b3a87,#1768cf,#6a28d9);color:#fff;border-radius:16px;padding:22px;margin-bottom:16px}.gm-hero h1{margin:0 0 5px;font-size:25px}.gm-hero p{margin:0;opacity:.9}.gm-filter{display:flex;gap:10px;align-items:end;flex-wrap:wrap}.gm-filter label{min-width:260px}.gm-filter select{width:100%}.gm-filter input{width:100%;padding:10px 12px;border:1px solid #cbd5e1;border-radius:8px;background:#fff}.gm-search{min-width:320px}.gm-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:16px 0}.gm-stat{background:#fff;border:1px solid #dce7f6;border-radius:14px;padding:16px}.gm-stat small{display:block;color:#6b7b92}.gm-stat strong{font-size:24px;display:block;margin-top:5px}.gm-table{overflow:auto}.gm-table table{min-width:1150px}.gm-months{display:flex;gap:5px;flex-wrap:wrap}.gm-month{min-width:72px;border-radius:9px;padding:7px 6px;text-align:center;font-size:11px;font-weight:700;border:1px solid #dbe4ef;background:#f8fafc}.gm-month.paid{background:#dcfce7;border-color:#86efac;color:#166534}.gm-month.pending{background:#fee2e2;border-color:#fca5a5;color:#991b1b}.gm-month.future{background:#f1f5f9;color:#94a3b8}.gm-badge{display:inline-block;padding:5px 9px;border-radius:999px;font-size:11px;font-weight:800}.gm-badge.done{background:#dcfce7;color:#166534}.gm-badge.active{background:#dbeafe;color:#1d4ed8}.gm-badge.pending{background:#fee2e2;color:#991b1b}.gm-detail{margin-top:7px;color:#64748b;font-size:11px}.gm-advance{margin-top:5px;color:#92400e;font-size:11px;font-weight:700}.gm-advance span{display:inline-block;margin-right:6px;padding:3px 6px;border-radius:6px;background:#fff7ed;border:1px solid #fed7aa}.gm-progress{height:7px;background:#e5e7eb;border-radius:999px;overflow:hidden;margin-top:7px}.gm-progress span{display:block;height:100%;background:#16a34a}.gm-note{color:#64748b;font-size:12px;margin-top:10px}@media(max-width:800px){.gm-stats{grid-template-columns:repeat(2,minmax(0,1fr))}}
</style>
<div class="gm-hero"><h1>Gold Monthly Card – 11 Month Tracking</h1><p>Branch-wise monthly payment tracking. Main Admin can view all branches; branch users can view only their permitted branch data.</p></div>
<section class="card">
  <form class="gm-filter" method="get">
    <label class="gm-search"><b>Customer Search</b><input type="search" name="q" value="<?=e($customerSearch)?>" placeholder="Search customer name, customer code or mobile..."></label>
    <label><b>Status</b><select name="status"><option value="all" <?=($statusFilter==='all')?'selected':''?>>All</option><option value="active" <?=($statusFilter==='active')?'selected':''?>>Active</option><option value="completed" <?=($statusFilter==='completed')?'selected':''?>>Completed</option></select></label>
    <?php if($isAdmin): ?><label><b>Branch</b><select name="branch_id"><option value="0">All Active Branches – Total Data</option><?php foreach($branches as $b): ?><option value="<?=$b['id']?>" <?=($selectedBranch===(int)$b['id'])?'selected':''?>><?=e($b['branch_name'].' ('.$b['branch_code'].')')?></option><?php endforeach; ?></select></label><button type="submit">View</button><a href="gold_monthly_tracking.php" style="padding:10px 14px;border-radius:8px;background:#eef2ff;color:#1e3a8a;text-decoration:none;font-weight:700">Clear</a><a href="gold_monthly_import.php" style="padding:10px 14px;border-radius:8px;background:#16a34a;color:#fff;text-decoration:none;font-weight:800">📥 Excel Import</a><?php else: ?><div><b>Branch:</b> <?=e($_SESSION['branch_name']??'Assigned Branch')?></div><?php endif; ?>
  </form>
  <?php if($hiddenNotice): ?><div style="margin-top:10px;padding:10px 12px;border-radius:8px;background:#dcfce7;color:#166534;font-weight:700">Current Gold Monthly customer details were removed from this tracking screen. Customer master and normal payment data were not deleted.</div><?php endif; ?>
  <?php if($isAdmin): ?>
    <form method="post" onsubmit="return confirm('Remove all currently available Gold Monthly customers from this tracking screen? Customer master, bills, payments, OCR, UTR, wallet and commission data will NOT be deleted.');" style="margin-top:10px">
      <input type="hidden" name="action" value="hide_current_gold_monthly">
      <button type="submit" style="background:#dc2626;color:#fff;border:0;padding:10px 14px;border-radius:8px;font-weight:800">🗑️ Remove Current Gold Monthly Customer Details</button>
      <span style="margin-left:8px;color:#64748b;font-size:12px">This only hides the current Gold Monthly records from this tracking page.</span>
    </form>
  <?php endif; ?>
  <div class="gm-note">Each customer's first Monthly Gold Card payment is treated as Month 1. ₹5,000 completes one month; ₹10,000 completes the next two unpaid months; ₹15,000 completes the next three. Every distinct paid calendar month is counted once. A customer becomes <b style="color:#15803d">GREEN / COMPLETED</b> after all 11 months of the current cycle are paid. A later payment starts the next renewal cycle automatically.</div>
</section>
<div class="gm-stats">
  <div class="gm-stat"><small>Total Gold Card Customers</small><strong><?=$totalCustomers?></strong></div>
  <div class="gm-stat"><small>11 Month Completed</small><strong style="color:#15803d"><?=$completedCount?></strong></div>
  <div class="gm-stat"><small>Active / Pending Customers</small><strong style="color:#b45309"><?=$activeCount?></strong></div>
  <div class="gm-stat" style="display:none"><small>Pending</small><strong><?=$pendingCount?></strong></div>
  <div class="gm-stat"><small>Total Gold Card Collection</small><strong><?=money($totalCollection)?></strong></div>
</div>
<section class="card">
  <h2>Customer-wise 11 Month Status</h2>
  <div class="gm-table"><table><thead><tr><th>Customer</th><?php if($isAdmin): ?><th>Branch</th><?php endif; ?><th>Payment Total</th><th>Start Month</th><th>Paid</th><th>Pending</th><th>Status</th><th>11 Month Calendar</th></tr></thead><tbody>
  <?php if(!$rows): ?><tr><td colspan="<?=($isAdmin?8:7)?>">No Monthly Gold Card payments found for this branch/filter.</td></tr><?php endif; ?>
  <?php foreach($rows as $r): ?>
  <tr>
    <td><b><?=e($r['customer_name'])?></b><div class="gm-detail"><?=e($r['customer_code'])?><?= $r['phone']?' • '.e($r['phone']):'' ?></div><div class="gm-detail"><b>Cycle <?=$r['cycle_number']?></b> • Start <?=e(month_label($r['cycle_start']))?><?php if($r['previous_cycles']>0): ?> • <?=$r['previous_cycles']?> previous cycle(s) completed<?php endif; ?></div><?php if(!empty($r['advance_payments'])): ?><div class="gm-advance">Advance payment: <?php foreach($r['advance_payments'] as $apx): ?><span><?=money($apx['amount'])?> / <?=$apx['months']?> months</span><?php endforeach; ?></div><?php endif; ?><div class="gm-progress"><span style="width:<?=min(100,round($r['paid_count']/11*100))?>%"></span></div></td>
    <?php if($isAdmin): ?><td><?=e($r['branch_name'])?> <small>(<?=e($r['branch_code'])?>)</small></td><?php endif; ?>
    <td><b><?=money($r['total_paid'])?></b></td><td><?=e(month_label($r['cycle_start']))?></td><td><b><?=$r['paid_count']?> / 11</b></td><td><?=($r['pending_count']>0?'<b style="color:#b91c1c">'.$r['pending_count'].'</b>':'0')?></td>
    <td><?php if($r['completed']): ?><span class="gm-badge done">🟢 11 MONTHS COMPLETED</span><?php if($r['previous_cycles']>0): ?><div class="gm-detail">Renewal cycle in progress</div><?php endif; ?><?php elseif($r['pending_count']>0): ?><span class="gm-badge pending">PENDING <?=$r['pending_count']?> MONTH(S)</span><?php else: ?><span class="gm-badge active">ACTIVE</span><?php endif; ?></td>
    <td><div class="gm-months"><?php foreach($r['slots'] as $slot): ?><div class="gm-month <?= $slot['paid']?'paid':($slot['future']?'future':'pending') ?>"><div><?=e($slot['label'])?></div><div><?= $slot['paid']?'✓ Paid':($slot['future']?'Future':'✕ Pending') ?></div><?php if($slot['paid']): ?><div><?=money($slot['amount'])?></div><?php endif; ?></div><?php endforeach; ?></div></td>
  </tr>
  <?php endforeach; ?></tbody></table></div>
</section>
<?php require 'footer.php'; ?>
