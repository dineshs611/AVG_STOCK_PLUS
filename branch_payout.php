<?php
require_once __DIR__ . '/config.php';
login_required();

$isAdmin = is_main_admin();
$isBranchHead = is_branch_head();
$isDirector = is_director();

$currentUser = [];
try {
    $stmt = $pdo->prepare('SELECT role, position, branch_id, full_name FROM users WHERE id=? LIMIT 1');
    $stmt->execute([(int)($_SESSION['uid'] ?? 0)]);
    $currentUser = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {}

$role = strtolower(trim((string)($currentUser['role'] ?? ($_SESSION['role'] ?? ''))));
$position = strtoupper(trim((string)($currentUser['position'] ?? ($_SESSION['position'] ?? ''))));
$isBranchAdmin = ($role === 'branch_admin' || $position === 'BM');

if (!$isAdmin && !$isBranchHead && !$isDirector && !$isBranchAdmin) {
    http_response_code(403);
    exit('Branch Payout access is restricted to authorised management users.');
}

$assignedIds = [];
if ($isBranchHead) {
    $assignedIds = array_values(array_unique(array_map('intval', assigned_branch_ids())));
} elseif ($isDirector) {
    $assignedIds = array_values(array_unique(array_map('intval', director_assigned_branch_ids())));
}
$ownBranchId = (int)($currentUser['branch_id'] ?? current_branch_id());

$from = trim((string)($_GET['from'] ?? date('Y-m-01')));
$to   = trim((string)($_GET['to'] ?? date('Y-m-d')));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from = date('Y-m-01');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) $to = date('Y-m-d');
if ($from > $to) { $tmp=$from; $from=$to; $to=$tmp; }

$allowedBranchIds = [];
if ($isAdmin) {
    $allowedBranchIds = array_map('intval', $pdo->query("SELECT id FROM branches WHERE active=1 ORDER BY branch_name")->fetchAll(PDO::FETCH_COLUMN));
} elseif ($isBranchHead || $isDirector) {
    $allowedBranchIds = $assignedIds;
} elseif ($isBranchAdmin) {
    $allowedBranchIds = $ownBranchId > 0 ? [$ownBranchId] : [];
}

$selectedBranch = (int)($_GET['branch_id'] ?? 0);
if ($selectedBranch > 0 && !in_array($selectedBranch, $allowedBranchIds, true)) {
    $selectedBranch = 0;
}
if (!$allowedBranchIds && !$isAdmin) {
    $selectedBranch = 0;
}

$PAYOUT_RATE = 0.30;
$MONTHLY_GOLD_RENEWAL_RATE = 0.15;

// Branch payout rules:
// - Eligible schemes: automatic 30%.
// - Monthly Gold Card Renewal: automatic 15%.
// - Agilan Chit Renewal: excluded.
// - Land Scheme: manual payout only.
// - Land Saving Scheme remains eligible for 30%.
$schemeNameExpr = "LOWER(TRIM(COALESCE(s.scheme_name,'')))";
$eligibleSchemeWhere = "(
    $schemeNameExpr NOT LIKE '%agilan chit renewal%'
    AND $schemeNameExpr NOT LIKE '%monthly gold card renewal%'
    AND $schemeNameExpr NOT LIKE '%land scheme%'
)";
$monthlyGoldRenewalWhere = "($schemeNameExpr LIKE '%monthly gold card renewal%')";
$agilanRenewalWhere = "($schemeNameExpr LIKE '%agilan chit renewal%')";
// Detail rows include 30% eligible schemes and 15% Monthly Gold Card Renewal, but not Agilan Chit Renewal or Land Scheme.
$detailPayoutSchemeWhere = "(
    $schemeNameExpr NOT LIKE '%agilan chit renewal%'
    AND $schemeNameExpr NOT LIKE '%land scheme%'
)";

/* The payout uses the same final-collection rule as the dashboard:
   only approved payment rows are counted. Manual Land Scheme entries are
   also included because the dashboard treats them as collection. */
$paymentApprovedWhere = "COALESCE(p.payment_status, CASE WHEN LOWER(TRIM(p.method))='cash' THEN 'pending' ELSE 'approved' END)='approved'";

$branchSql = "SELECT id, branch_name, branch_code
              FROM branches
              WHERE active=1";
$params = [];
if ($allowedBranchIds) {
    $marks = implode(',', array_fill(0, count($allowedBranchIds), '?'));
    $branchSql .= " AND id IN ($marks)";
    $params = $allowedBranchIds;
} else {
    $branchSql .= " AND 1=0";
}
if ($selectedBranch > 0) {
    $branchSql .= " AND id=?";
    $params[] = $selectedBranch;
}
$branchSql .= " ORDER BY branch_name";
$bs = $pdo->prepare($branchSql);
$bs->execute($params);
$branches = $bs->fetchAll(PDO::FETCH_ASSOC);

/* Make sure the manual collection table exists on older installations. */
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS wallet_manual_entries (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
      branch_id INT NOT NULL,
      employee_name VARCHAR(150) NOT NULL,
      position VARCHAR(20) NOT NULL,
      commission_category VARCHAR(40) NOT NULL,
      collection_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
      commission_rate DECIMAL(5,4) NOT NULL DEFAULT 0.2000,
      commission_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
      entry_date DATETIME NOT NULL,
      notes VARCHAR(500) NULL,
      created_by INT NULL,
      created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY idx_wallet_manual_branch (branch_id),
      KEY idx_wallet_manual_date (entry_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
} catch (Throwable $ignored) {}

/* Land Scheme incentive is attached to the real payment row, not stored as a second collection row. */
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS land_scheme_manual_payouts (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
      payment_id BIGINT UNSIGNED NOT NULL,
      payout_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
      notes VARCHAR(500) NULL,
      created_by INT NULL,
      updated_by INT NULL,
      created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      updated_at TIMESTAMP NULL DEFAULT NULL,
      UNIQUE KEY uq_land_scheme_payment (payment_id),
      KEY idx_land_scheme_payment (payment_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    /* Migrate legacy manual Land Scheme records to the matching real payment.
       This preserves existing manual incentive amounts while removing the duplicate collection row from reports. */
    $legacy = $pdo->query("SELECT id,branch_id,collection_amount,commission_amount,entry_date,notes,created_by
                           FROM wallet_manual_entries
                           WHERE commission_category='land_scheme' AND commission_amount > 0")->fetchAll(PDO::FETCH_ASSOC);
    $findPayment = $pdo->prepare("SELECT p.id
        FROM payments p
        JOIN schemes s ON s.id=p.scheme_id
        WHERE p.branch_id=?
          AND LOWER(TRIM(COALESCE(s.scheme_name,''))) LIKE '%land scheme%'
          AND ABS(p.amount-?) < 0.005
          AND COALESCE(p.bill_date, DATE(p.paid_at))=DATE(?)
        ORDER BY ABS(TIMESTAMPDIFF(SECOND,p.paid_at,?)), p.id
        LIMIT 1");
    $migrate = $pdo->prepare("INSERT IGNORE INTO land_scheme_manual_payouts
        (payment_id,payout_amount,notes,created_by,created_at) VALUES (?,?,?,?,?)");
    foreach ($legacy as $m) {
        $findPayment->execute([(int)$m['branch_id'],(float)$m['collection_amount'],$m['entry_date'],$m['entry_date']]);
        $pid = (int)$findPayment->fetchColumn();
        if ($pid > 0) $migrate->execute([$pid,(float)$m['commission_amount'],$m['notes'] ?: null,(int)($m['created_by'] ?? 0),$m['entry_date']]);
    }
} catch (Throwable $ignored) {}

/* Main Admin can update Land Scheme payout without creating a second collection entry. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_land_scheme_payout') {
    if (!$isAdmin) { http_response_code(403); exit('Main Admin access required.'); }
    check_csrf();
    $paymentId = filter_var($_POST['payment_id'] ?? '', FILTER_VALIDATE_INT);
    $payoutAmount = filter_var($_POST['payout_amount'] ?? '', FILTER_VALIDATE_FLOAT);
    $notes = trim((string)($_POST['notes'] ?? ''));
    if (!$paymentId || $paymentId < 1 || $payoutAmount === false || $payoutAmount < 0) {
        header('Location: branch_payout.php?land_payout_error=1'); exit;
    }
    try {
        $chk = $pdo->prepare("SELECT p.id FROM payments p JOIN schemes s ON s.id=p.scheme_id WHERE p.id=? AND LOWER(TRIM(COALESCE(s.scheme_name,''))) LIKE '%land scheme%' LIMIT 1");
        $chk->execute([(int)$paymentId]);
        if (!$chk->fetchColumn()) throw new RuntimeException('Invalid Land Scheme payment.');
        $up = $pdo->prepare("INSERT INTO land_scheme_manual_payouts (payment_id,payout_amount,notes,created_by,updated_by,updated_at)
             VALUES (?,?,?,?,?,NOW())
             ON DUPLICATE KEY UPDATE payout_amount=VALUES(payout_amount), notes=VALUES(notes), updated_by=VALUES(updated_by), updated_at=NOW()");
        $uid=(int)($_SESSION['uid'] ?? 0);
        $up->execute([(int)$paymentId,round((float)$payoutAmount,2),$notes ?: null,$uid,$uid]);
        header('Location: '.($_SERVER['PHP_SELF'] ?? 'branch_payout.php').'?from='.rawurlencode($from).'&to='.rawurlencode($to).'&branch_id='.((int)($_POST['branch_id'] ?? 0)).'&land_payout_saved=1');
        exit;
    } catch (Throwable $ex) {
        header('Location: branch_payout.php?land_payout_error=1'); exit;
    }
}

$summary = [];
foreach ($branches as $b) {
    $bid = (int)$b['id'];

    $q = $pdo->prepare("SELECT
        COALESCE(SUM(CASE WHEN $eligibleSchemeWhere THEN p.amount ELSE 0 END),0) AS eligible_collection,
        COALESCE(SUM(CASE WHEN LOWER(TRIM(COALESCE(s.scheme_name,''))) LIKE '%land scheme%' THEN p.amount ELSE 0 END),0) AS land_collection,
        COALESCE(SUM(CASE WHEN $agilanRenewalWhere THEN p.amount ELSE 0 END),0) AS renewal_collection,
        COALESCE(SUM(CASE WHEN $monthlyGoldRenewalWhere THEN p.amount ELSE 0 END),0) AS monthly_gold_renewal_collection,
        COALESCE(SUM(p.amount),0) AS total_collection,
        COUNT(p.id) AS bill_count,
        COUNT(DISTINCT p.customer_id) AS customer_count
        FROM payments p
        JOIN schemes s ON s.id=p.scheme_id
        WHERE p.branch_id=?
          AND $paymentApprovedWhere
          AND COALESCE(p.bill_date, DATE(p.paid_at)) >= ?
          AND COALESCE(p.bill_date, DATE(p.paid_at)) < DATE_ADD(?, INTERVAL 1 DAY)");
    $q->execute([$bid, $from, $to]);
    $p = $q->fetch(PDO::FETCH_ASSOC) ?: [];

    $q = $pdo->prepare("SELECT COALESCE(SUM(lmp.payout_amount),0)
                        FROM land_scheme_manual_payouts lmp
                        JOIN payments lp ON lp.id=lmp.payment_id
                        JOIN schemes ls ON ls.id=lp.scheme_id
                        WHERE lp.branch_id=?
                          AND LOWER(TRIM(COALESCE(ls.scheme_name,''))) LIKE '%land scheme%'
                          AND COALESCE(lp.bill_date, DATE(lp.paid_at)) >= ? AND COALESCE(lp.bill_date, DATE(lp.paid_at)) < DATE_ADD(?, INTERVAL 1 DAY)");
    $q->execute([$bid, $from, $to]);
    $manualPayout = (float)$q->fetchColumn();

    $eligiblePaymentCollection = (float)($p['eligible_collection'] ?? 0);
    $landCollection = (float)($p['land_collection'] ?? 0);
    $collection = (float)($p['total_collection'] ?? 0);
    $monthlyGoldRenewalCollection = (float)($p['monthly_gold_renewal_collection'] ?? 0);
    $payout = round($eligiblePaymentCollection * $PAYOUT_RATE + $monthlyGoldRenewalCollection * $MONTHLY_GOLD_RENEWAL_RATE + $manualPayout, 2);

    $summary[] = [
        'id' => $bid,
        'branch_name' => (string)$b['branch_name'],
        'branch_code' => (string)$b['branch_code'],
        'customer_count' => (int)($p['customer_count'] ?? 0),
        'bill_count' => (int)($p['bill_count'] ?? 0),
        'payment_collection' => $eligiblePaymentCollection,
        'land_collection' => $landCollection,
        'renewal_collection' => (float)($p['renewal_collection'] ?? 0),
        'monthly_gold_renewal_collection' => $monthlyGoldRenewalCollection,
        'manual_collection' => 0.0,
        'manual_payout' => $manualPayout,
        'collection' => $collection,
        'payout' => $payout
    ];
}

$totalCustomers = array_sum(array_column($summary, 'customer_count'));
$totalBills = array_sum(array_column($summary, 'bill_count'));
$totalPaymentCollection = array_sum(array_column($summary, 'payment_collection'));
$totalManualCollection = 0.0;
$totalRenewalCollection = array_sum(array_column($summary, 'renewal_collection'));
$totalMonthlyGoldRenewalCollection = array_sum(array_column($summary, 'monthly_gold_renewal_collection'));
$totalCollection = array_sum(array_column($summary, 'collection'));
$totalManualPayout = array_sum(array_column($summary, 'manual_payout'));
$totalPayout = round($totalPaymentCollection * $PAYOUT_RATE + $totalMonthlyGoldRenewalCollection * $MONTHLY_GOLD_RENEWAL_RATE + $totalManualPayout, 2);

$excelEscape = static function ($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_XML1, 'UTF-8');
};

if (isset($_GET['download']) && $_GET['download'] === 'excel') {
    /*
     * Excel export:
     * - Real Excel-compatible .xls download (HTML Spreadsheet format).
     * - Branch-wise summary.
     * - Scheme-wise summary in the same workbook-style sheet.
     * - Land Scheme collection is included in collection totals, but its payout
     *   comes only from Main Admin manual payout.
     * - Monthly Gold Card Renewal earns 15%; Agilan Chit Renewal remains excluded.
     */
    $filename = 'Branch_Wise_Incentive_Payout_' . str_replace('-', '', $from) . '_to_' . str_replace('-', '', $to) . '.xls';

    $selectedLabel = 'All Allowed Branches';
    if ($selectedBranch > 0 && $summary) {
        $selectedLabel = $summary[0]['branch_name'] . ' (' . $summary[0]['branch_code'] . ')';
    }

    // Build scheme-wise rows using the exact same approved/date/branch scope as the payout summary.
    $schemeRows = [];
    $schemeSql = "SELECT
                    p.branch_id,
                    p.scheme_id,
                    b.branch_name,
                    b.branch_code,
                    s.scheme_name,
                    COUNT(p.id) AS bill_count,
                    COUNT(DISTINCT p.customer_id) AS customer_count,
                    COALESCE(SUM(p.amount),0) AS collection,
                    CASE
                      WHEN LOWER(TRIM(COALESCE(s.scheme_name,''))) LIKE '%agilan chit renewal%'
                        OR LOWER(TRIM(COALESCE(s.scheme_name,''))) LIKE '%monthly gold card renewal%'
                        THEN 'Excluded - Renewal'
                      WHEN LOWER(TRIM(COALESCE(s.scheme_name,''))) LIKE '%land scheme%'
                        THEN 'Manual - Land Scheme'
                      ELSE 'Eligible - 20%'
                    END AS eligibility
                  FROM payments p
                  JOIN branches b ON b.id=p.branch_id
                  JOIN schemes s ON s.id=p.scheme_id
                  WHERE $paymentApprovedWhere
                    AND COALESCE(p.bill_date, DATE(p.paid_at)) >= ?
                    AND COALESCE(p.bill_date, DATE(p.paid_at)) < DATE_ADD(?, INTERVAL 1 DAY)";
    $schemeParams = [$from, $to];

    if ($allowedBranchIds) {
        $marks = implode(',', array_fill(0, count($allowedBranchIds), '?'));
        $schemeSql .= " AND p.branch_id IN ($marks)";
        $schemeParams = array_merge($schemeParams, $allowedBranchIds);
    } else {
        $schemeSql .= " AND 1=0";
    }
    if ($selectedBranch > 0) {
        $schemeSql .= " AND p.branch_id=?";
        $schemeParams[] = $selectedBranch;
    }

    $schemeSql .= " GROUP BY p.branch_id, p.scheme_id, b.branch_name, b.branch_code, s.scheme_name
                    ORDER BY b.branch_name, s.scheme_name";
    try {
        $sq = $pdo->prepare($schemeSql);
        $sq->execute($schemeParams);
        $schemeRows = $sq->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $schemeRows = [];
    }

    // Manual Land Scheme payout by branch + scheme.
    $manualByBranch = [];
    try {
        $mq = $pdo->prepare("SELECT lp.branch_id, lp.scheme_id, COALESCE(SUM(lmp.payout_amount),0) AS manual_payout
                             FROM land_scheme_manual_payouts lmp
                             JOIN payments lp ON lp.id=lmp.payment_id
                             JOIN schemes ls ON ls.id=lp.scheme_id
                             WHERE $paymentApprovedWhere
                               AND LOWER(TRIM(COALESCE(ls.scheme_name,''))) LIKE '%land scheme%'
                               AND COALESCE(lp.bill_date, DATE(lp.paid_at)) >= ?
                               AND COALESCE(lp.bill_date, DATE(lp.paid_at)) < DATE_ADD(?, INTERVAL 1 DAY)
                             GROUP BY lp.branch_id, lp.scheme_id");
        $mq->execute([$from, $to]);
        foreach ($mq->fetchAll(PDO::FETCH_ASSOC) as $mr) {
            $manualByBranch[(int)$mr['branch_id'].':'.(int)$mr['scheme_id']] = (float)$mr['manual_payout'];
        }
    } catch (Throwable $e) {}

    // Add calculated payout fields to scheme rows.
    foreach ($schemeRows as &$sr) {
        $schemeName = strtolower(trim((string)$sr['scheme_name']));
        $isAgilanRenewal = str_contains($schemeName, 'agilan chit renewal');
        $isMonthlyGoldRenewal = str_contains($schemeName, 'monthly gold card renewal');
        $isLand = str_contains($schemeName, 'land scheme');

        if ($isMonthlyGoldRenewal && !$isLand) {
            $sr['auto_rate'] = $MONTHLY_GOLD_RENEWAL_RATE;
            $sr['auto_payout'] = round((float)$sr['collection'] * $MONTHLY_GOLD_RENEWAL_RATE, 2);
        } elseif (!$isAgilanRenewal && !$isLand) {
            $sr['auto_rate'] = $PAYOUT_RATE;
            $sr['auto_payout'] = round((float)$sr['collection'] * $PAYOUT_RATE, 2);
        } else {
            $sr['auto_rate'] = 0.0;
            $sr['auto_payout'] = 0.0;
        }
        $sr['manual_payout'] = $isLand
            ? ($manualByBranch[(int)$sr['branch_id'].':'.(int)$sr['scheme_id']] ?? 0.0)
            : 0.0;
        $sr['total_payout'] = round((float)$sr['auto_payout'] + (float)$sr['manual_payout'], 2);
    }
    unset($sr);

    $schemeCollectionTotal = array_sum(array_map(static fn($r) => (float)$r['collection'], $schemeRows));
    $schemeAutoPayoutTotal = array_sum(array_map(static fn($r) => (float)$r['auto_payout'], $schemeRows));
    $schemeManualPayoutTotal = array_sum(array_map(static fn($r) => (float)$r['manual_payout'], $schemeRows));
    $schemeTotalPayout = array_sum(array_map(static fn($r) => (float)$r['total_payout'], $schemeRows));

    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: max-age=0');
    echo "\xEF\xBB\xBF";
    ?>
<html>
<head>
<meta charset="UTF-8">
<style>
body{font-family:Calibri,Arial,sans-serif;color:#1f2937}
h1{font-size:18pt;color:#123b7a;margin-bottom:6px}
h2{font-size:14pt;color:#174ea6;margin-top:22px}
.meta{font-size:11pt;margin:3px 0}
table{border-collapse:collapse;width:100%;margin-bottom:18px}
th{background:#174ea6;color:#fff;border:1px solid #b8c7df;padding:8px;font-weight:bold}
td{border:1px solid #d7deea;padding:7px}
.total{font-weight:bold;background:#dce9ff}
.scheme-land{background:#fff7ed}
.scheme-renewal{background:#fef2f2}
.scheme-eligible{background:#f0fdf4}
.money{mso-number-format:"₹#,##0.00"}
.pct{mso-number-format:"0.00%"}
.note{background:#eef4ff;border:1px solid #c7d8f5;padding:8px}
</style>
</head>
<body>
<h1>AVG STOCK PLUS — Branch Wise Incentive / Payout</h1>
<div class="meta"><b>Period:</b> <?= $excelEscape($from) ?> to <?= $excelEscape($to) ?></div>
<div class="meta"><b>Branch:</b> <?= $excelEscape($selectedLabel) ?></div>
<div class="meta"><b>Automatic Payout:</b> 30% of approved eligible collection &nbsp; | &nbsp; <b>Monthly Gold Card Renewal:</b> 15% &nbsp; | &nbsp; <b>Land Scheme:</b> Manual payout</div>
<div class="meta"><b>Generated:</b> <?= $excelEscape(date('d-m-Y h:i A')) ?></div>

<h2>1. Branch Wise Summary</h2>
<table>
<tr>
<th>S.No</th><th>Branch</th><th>Customers</th><th>Bills</th>
<th>Eligible Collection</th><th>Land Scheme Collection</th><th>Renewal / Excluded</th>
<th>Total Collection</th><th>Auto Payout %</th><th>Land Manual Payout</th><th>Total Payout</th>
</tr>
<?php foreach ($summary as $i => $r): ?>
<tr>
<td><?= $i+1 ?></td>
<td><?= $excelEscape($r['branch_name'].' ('.$r['branch_code'].')') ?></td>
<td><?= $r['customer_count'] ?></td>
<td><?= $r['bill_count'] ?></td>
<td class="money"><?= number_format($r['payment_collection'],2,'.','') ?></td>
<td class="money"><?= number_format($r['land_collection'],2,'.','') ?></td>
<td class="money"><?= number_format($r['renewal_collection'],2,'.','') ?></td>
<td class="money"><?= number_format($r['collection'],2,'.','') ?></td>
<td class="pct">30.00%</td>
<td class="money"><?= number_format($r['manual_payout'],2,'.','') ?></td>
<td class="money"><?= number_format($r['payout'],2,'.','') ?></td>
</tr>
<?php endforeach; ?>
<tr class="total">
<td colspan="2">TOTAL</td>
<td><?= $totalCustomers ?></td>
<td><?= $totalBills ?></td>
<td class="money"><?= number_format($totalPaymentCollection,2,'.','') ?></td>
<td class="money"><?= number_format(array_sum(array_column($summary, 'land_collection')),2,'.','') ?></td>
<td class="money"><?= number_format($totalRenewalCollection,2,'.','') ?></td>
<td class="money"><?= number_format($totalCollection,2,'.','') ?></td>
<td class="pct">30.00%</td>
<td class="money"><?= number_format($totalManualPayout,2,'.','') ?></td>
<td class="money"><?= number_format($totalPayout,2,'.','') ?></td>
</tr>
</table>

<h2>2. Scheme Wise Summary</h2>
<div class="note"><b>Scheme-wise calculation:</b> Eligible schemes = 30% automatic payout; Monthly Gold Card Renewal = 15% automatic payout; Agilan Chit Renewal = excluded; Land Scheme = manual payout by Main Admin.</div>
<table>
<tr>
<th>S.No</th><th>Branch</th><th>Scheme</th><th>Customers</th><th>Bills</th>
<th>Collection</th><th>Eligibility</th><th>Auto %</th><th>Auto Payout</th><th>Land Manual Payout</th><th>Total Payout</th>
</tr>
<?php foreach ($schemeRows as $i => $r):
    $rowClass = str_contains(strtolower((string)$r['eligibility']), 'land') ? 'scheme-land'
              : (str_contains(strtolower((string)$r['eligibility']), 'renewal') ? 'scheme-renewal' : 'scheme-eligible');
?>
<tr class="<?= $rowClass ?>">
<td><?= $i+1 ?></td>
<td><?= $excelEscape($r['branch_name'].' ('.$r['branch_code'].')') ?></td>
<td><?= $excelEscape($r['scheme_name']) ?></td>
<td><?= (int)$r['customer_count'] ?></td>
<td><?= (int)$r['bill_count'] ?></td>
<td class="money"><?= number_format((float)$r['collection'],2,'.','') ?></td>
<td><?= $excelEscape($r['eligibility']) ?></td>
<td class="pct"><?= number_format((float)$r['auto_rate']*100,2,'.','') ?>%</td>
<td class="money"><?= number_format((float)$r['auto_payout'],2,'.','') ?></td>
<td class="money"><?= number_format((float)$r['manual_payout'],2,'.','') ?></td>
<td class="money"><?= number_format((float)$r['total_payout'],2,'.','') ?></td>
</tr>
<?php endforeach; ?>
<tr class="total">
<td colspan="5">TOTAL</td>
<td class="money"><?= number_format($schemeCollectionTotal,2,'.','') ?></td>
<td></td>
<td></td>
<td class="money"><?= number_format($schemeAutoPayoutTotal,2,'.','') ?></td>
<td class="money"><?= number_format($schemeManualPayoutTotal,2,'.','') ?></td>
<td class="money"><?= number_format($schemeTotalPayout,2,'.','') ?></td>
</tr>
</table>

<h2>3. Calculation Rules</h2>
<table>
<tr><th>Rule</th><th>Condition</th></tr>
<tr><td>Automatic Incentive</td><td>30% of approved eligible collection</td></tr>
<tr><td>Agilan Chit Renewal</td><td>Excluded from automatic incentive</td></tr>
<tr><td>Monthly Gold Card Renewal</td><td>15% automatic incentive</td></tr>
<tr><td>Land Scheme</td><td>Collection included in branch total; payout entered manually by Main Admin</td></tr>
<tr><td>Land Saving Scheme</td><td>Eligible for automatic 30%</td></tr>
<tr><td>Approval</td><td>Only approved payment rows are included</td></tr>
</table>
</body>
</html>
<?php
    exit;
}

$detailBranch = $selectedBranch;
$paymentDetails = [];
$landSchemeDetails = [];
if ($detailBranch > 0) {
    $q = $pdo->prepare("SELECT p.id,p.receipt_no,p.paid_at,p.bill_date,p.amount,p.method,
                               c.customer_name, s.scheme_name,
                               COALESCE(lmp.payout_amount,0) AS manual_payout,
                               lmp.notes AS manual_payout_notes
                        FROM payments p
                        LEFT JOIN customers c ON c.id=p.customer_id
                        LEFT JOIN schemes s ON s.id=p.scheme_id
                        LEFT JOIN land_scheme_manual_payouts lmp ON lmp.payment_id=p.id
                        WHERE p.branch_id=?
                          AND $paymentApprovedWhere
                          AND $eligibleSchemeWhere
                          AND p.paid_at >= ?
                          AND p.paid_at < DATE_ADD(?, INTERVAL 1 DAY)
                        ORDER BY p.paid_at DESC,p.id DESC");
    $q->execute([$detailBranch, $from, $to]);
    $paymentDetails = $q->fetchAll(PDO::FETCH_ASSOC);

    $q = $pdo->prepare("SELECT p.id,p.receipt_no,p.paid_at,p.bill_date,p.amount,p.method,c.customer_name,s.scheme_name,
                               COALESCE(lmp.payout_amount,0) AS manual_payout,lmp.notes AS manual_payout_notes
                        FROM payments p
                        LEFT JOIN customers c ON c.id=p.customer_id
                        JOIN schemes s ON s.id=p.scheme_id
                        LEFT JOIN land_scheme_manual_payouts lmp ON lmp.payment_id=p.id
                        WHERE p.branch_id=?
                          AND $paymentApprovedWhere
                          AND LOWER(TRIM(COALESCE(s.scheme_name,''))) LIKE '%land scheme%'
                          AND p.paid_at >= ? AND p.paid_at < DATE_ADD(?, INTERVAL 1 DAY)
                        ORDER BY p.paid_at DESC,p.id DESC");
    $q->execute([$detailBranch, $from, $to]);
    $landSchemeDetails = $q->fetchAll(PDO::FETCH_ASSOC);
}

$detailPaymentCollection = 0.0;
$detailMonthlyGoldRenewalCollection = 0.0;
$detailLandCollection = 0.0;
$detailManualPayout = 0.0;
foreach ($paymentDetails as $r) {
    $amt = (float)$r['amount'];
    $detailPaymentCollection += $amt;
    if (str_contains(strtolower(trim((string)($r['scheme_name'] ?? ''))), 'monthly gold card renewal')) {
        $detailMonthlyGoldRenewalCollection += $amt;
    }
}
foreach ($landSchemeDetails as $r) {
    $detailLandCollection += (float)$r['amount'];
    $detailManualPayout += (float)$r['manual_payout'];
}
$detailCollection = $detailPaymentCollection + $detailLandCollection;
$detailEligible20Collection = max(0.0, $detailPaymentCollection - $detailMonthlyGoldRenewalCollection);
$detailPayout = round($detailEligible20Collection * $PAYOUT_RATE + $detailMonthlyGoldRenewalCollection * $MONTHLY_GOLD_RENEWAL_RATE + $detailManualPayout, 2);

$title = 'Branch Wise Incentive / Payout';
require 'header.php';
?>
<style>
.payout-hero{background:linear-gradient(135deg,#0d4b9e,#6333d5);color:#fff;border-radius:16px;padding:22px 24px;margin-bottom:18px}
.payout-hero h1{margin:0 0 7px;font-size:25px}.payout-hero p{margin:0;opacity:.92}
.payout-filters{display:flex;gap:12px;align-items:end;flex-wrap:wrap}
.payout-filters label{display:flex;flex-direction:column;gap:6px;font-weight:700;color:#253858}
.payout-filters input,.payout-filters select{min-width:170px;padding:10px 12px;border:1px solid #cbd7eb;border-radius:9px;background:#fff}
.payout-actions{display:flex;gap:9px;flex-wrap:wrap}
.payout-btn{display:inline-block;padding:10px 15px;border-radius:9px;border:0;text-decoration:none;font-weight:700;cursor:pointer;background:#0b73d1;color:#fff}
.payout-btn.excel{background:#118849}.payout-btn.secondary{background:#eef4ff;color:#174ea6}
.payout-cards{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:18px 0}
.payout-card{background:#fff;border:1px solid #dbe4f2;border-radius:14px;padding:16px;box-shadow:0 4px 15px rgba(30,60,100,.05)}
.payout-card small{display:block;color:#667085;font-weight:700}.payout-card strong{display:block;margin-top:5px;font-size:21px;color:#14284b}
.payout-table-wrap{overflow:auto;background:#fff;border:1px solid #dbe4f2;border-radius:14px}
.payout-table{width:100%;border-collapse:collapse;min-width:850px}.payout-table th{background:#eef4fc;color:#203657;text-align:left;padding:11px}.payout-table td{padding:11px;border-top:1px solid #edf1f7}.payout-table tr:hover{background:#f8fbff}
.payout-amount{font-weight:800;color:#087443}.collection-amount{font-weight:800;color:#1755a3}
.payout-detail{margin-top:20px}.tag{display:inline-block;padding:4px 8px;border-radius:20px;background:#e8f2ff;color:#1755a3;font-size:12px;font-weight:800}
@media(max-width:900px){.payout-cards{grid-template-columns:repeat(2,minmax(0,1fr))}}@media(max-width:600px){.payout-cards{grid-template-columns:1fr}}
</style>

<section class="payout-hero">
  <h1>Branch Wise Incentive / Payout</h1>
  <p>Final approved collection is calculated branch-wise. Eligible schemes earn 30%, Monthly Gold Card Renewal earns 15%, Agilan Chit Renewal is excluded, and Land Scheme is manual-only.</p>
</section>
<?php if(isset($_GET['land_payout_saved'])): ?><div class="card" style="margin-bottom:14px;color:#166534;background:#ecfdf3;border:1px solid #86efac;font-weight:700">Land Scheme manual incentive updated successfully.</div><?php elseif(isset($_GET['land_payout_error'])): ?><div class="card" style="margin-bottom:14px;color:#991b1b;background:#fef2f2;border:1px solid #fca5a5;font-weight:700">Could not update Land Scheme manual incentive.</div><?php endif; ?>

<section class="card">
  <form method="get" class="payout-filters">
    <label>From Date<input type="date" name="from" value="<?=e($from)?>"></label>
    <label>To Date<input type="date" name="to" value="<?=e($to)?>"></label>
    <label>Branch
      <select name="branch_id">
        <option value="0">All Allowed Branches</option>
        <?php foreach ($pdo->query("SELECT id,branch_name,branch_code FROM branches WHERE active=1 ORDER BY branch_name")->fetchAll(PDO::FETCH_ASSOC) as $b): ?>
          <?php if (in_array((int)$b['id'],$allowedBranchIds,true)): ?>
            <option value="<?=$b['id']?>" <?=$selectedBranch===(int)$b['id']?'selected':''?>><?=e($b['branch_name'].' ('.$b['branch_code'].')')?></option>
          <?php endif; ?>
        <?php endforeach; ?>
      </select>
    </label>
    <div class="payout-actions">
      <button class="payout-btn" type="submit">View Payout</button>
      <a class="payout-btn excel" href="?from=<?=e(rawurlencode($from))?>&to=<?=e(rawurlencode($to))?>&branch_id=<?=$selectedBranch?>&download=excel">Download Excel</a>
    </div>
  </form>
</section>

<div class="payout-cards">
  <div class="payout-card"><small>Monthly Gold Card Renewal (15%)</small><strong style="color:#b45309"><?=money($totalMonthlyGoldRenewalCollection)?></strong></div>
  <div class="payout-card"><small>Agilan Renewal / Excluded</small><strong style="color:#b45309"><?=money($totalRenewalCollection)?></strong></div>
  <div class="payout-card"><small>Total Customers</small><strong><?=number_format($totalCustomers)?></strong></div>
  <div class="payout-card"><small>Total Bills</small><strong><?=number_format($totalBills)?></strong></div>
  <div class="payout-card"><small>Total Collection</small><strong><?=money($totalCollection)?></strong></div>
  <div class="payout-card"><small>Total Payout</small><strong class="payout-amount"><?=money($totalPayout)?></strong></div>
</div>

<section class="card">
  <div class="panel-heading">
    <h2>Branch Wise Payout Summary</h2>
    <span class="tag"><?=e($from)?> → <?=e($to)?></span>
  </div>
  <div class="payout-table-wrap">
    <table class="payout-table">
      <thead><tr><th>S.No</th><th>Branch</th><th>Customers</th><th>Bills</th><th>Total Collection</th><th>Eligible for 20%</th><th>Monthly Gold Renewal 15%</th><th>Agilan Renewal / Excluded</th><th>Auto %</th><th>Land Manual Payout</th><th>Total Payout</th><th>Action</th></tr></thead>
      <tbody>
      <?php if (!$summary): ?>
        <tr><td colspan="12" style="text-align:center;padding:28px">No collection found for the selected period.</td></tr>
      <?php else: foreach ($summary as $i=>$r): ?>
        <tr>
          <td><?= $i+1 ?></td>
          <td><b><?=e($r['branch_name'])?></b><br><small><?=e($r['branch_code'])?></small></td>
          <td><?=number_format($r['customer_count'])?></td>
          <td><?=number_format($r['bill_count'])?></td>
          <td class="collection-amount"><?=money($r['collection'])?></td>
          <td><?=money($r['payment_collection'])?></td>
          <td><?=money($r['renewal_collection'])?></td>
          <td><b>20%</b></td>
          <td><?=money($r['manual_payout'])?></td>
          <td class="payout-amount"><?=money($r['payout'])?></td>
          <td><a class="payout-btn secondary" href="?from=<?=e(rawurlencode($from))?>&to=<?=e(rawurlencode($to))?>&branch_id=<?=$r['id']?>">Open Branch</a></td>
        </tr>
      <?php endforeach; endif; ?>
      <?php if ($summary): ?>
        <tr style="background:#dce9ff;font-weight:800">
          <td colspan="2">TOTAL</td><td><?=number_format($totalCustomers)?></td><td><?=number_format($totalBills)?></td>
          <td><?=money($totalCollection)?></td><td><?=money($totalPaymentCollection)?></td><td><?=money($totalMonthlyGoldRenewalCollection)?></td><td><?=money($totalRenewalCollection)?></td><td>20% / 15%</td><td><?=money($totalManualPayout)?></td><td class="payout-amount"><?=money($totalPayout)?></td><td></td>
        </tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>

<?php if ($detailBranch > 0 && $summary): ?>
<section class="card payout-detail">
  <div class="panel-heading">
    <h2><?=e($summary[0]['branch_name'].' ('.$summary[0]['branch_code'].')')?> — Collection Details</h2>
    <a class="payout-btn excel" href="?from=<?=e(rawurlencode($from))?>&to=<?=e(rawurlencode($to))?>&branch_id=<?=$detailBranch?>&download=excel">Download Branch Excel</a>
  </div>
  <p><b>Eligible 20% Collection:</b> <?=money($detailEligible20Collection)?> &nbsp; | &nbsp; <b>Monthly Gold Renewal (15%):</b> <?=money($detailMonthlyGoldRenewalCollection)?> &nbsp; | &nbsp; <b>Land Scheme Collection:</b> <?=money($detailLandCollection)?> &nbsp; | &nbsp; <b>Land Scheme Manual Payout:</b> <?=money($detailManualPayout)?> &nbsp; | &nbsp; <b>Total Payout:</b> <span class="payout-amount"><?=money($detailPayout)?></span></p>

  <div class="payout-table-wrap">
    <table class="payout-table">
      <thead><tr><th>Receipt</th><th>Date</th><th>Customer</th><th>Scheme</th><th>Method</th><th>Collection</th><th>Payout</th><?php if($isAdmin): ?><th>Manual Incentive</th><?php endif; ?></tr></thead>
      <tbody>
      <?php foreach ($paymentDetails as $r): ?>
        <tr>
          <td><?=e($r['receipt_no'])?></td>
          <td><?=e(($r['bill_date'] ? date('d-m-Y', strtotime($r['bill_date'])) : date('d-m-Y h:i A', strtotime($r['paid_at']))))?></td>
          <td><?=e($r['customer_name'] ?? '-')?></td>
          <td><?=e($r['scheme_name'] ?? '-')?></td>
          <td><?=e($r['method'] ?? '-')?></td>
          <td class="collection-amount"><?=money($r['amount'])?></td>
          <?php $rowScheme=strtolower(trim((string)($r['scheme_name'] ?? ''))); $rowRate=str_contains($rowScheme,'monthly gold card renewal') ? $MONTHLY_GOLD_RENEWAL_RATE : $PAYOUT_RATE; ?>
           <td class="payout-amount"><?=money((float)$r['amount']*$rowRate)?></td>
          <?php if($isAdmin): ?><td>—</td><?php endif; ?>
        </tr>
      <?php endforeach; ?>
      <?php foreach ($landSchemeDetails as $r): ?>
        <tr>
          <td><?=e($r['receipt_no'])?></td>
          <td><?=e(($r['bill_date'] ? date('d-m-Y', strtotime($r['bill_date'])) : date('d-m-Y h:i A', strtotime($r['paid_at']))))?></td>
          <td><?=e($r['customer_name'] ?? '-')?></td>
          <td><b><?=e($r['scheme_name'] ?? 'Land Scheme')?></b></td>
          <td><?=e($r['method'] ?? '-')?></td>
          <td class="collection-amount"><?=money($r['amount'])?></td>
          <td class="payout-amount"><?=money((float)$r['manual_payout'])?></td>
          <?php if($isAdmin): ?>
          <td>
            <form method="post" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
              <input type="hidden" name="csrf" value="<?=e(csrf())?>">
              <input type="hidden" name="action" value="update_land_scheme_payout">
              <input type="hidden" name="payment_id" value="<?=((int)$r['id'])?>">
              <input type="hidden" name="branch_id" value="<?=((int)$detailBranch)?>">
              <input type="number" name="payout_amount" min="0" step="0.01" value="<?=e(number_format((float)$r['manual_payout'],2,'.',''))?>" style="width:120px;padding:7px;border:1px solid #cbd7eb;border-radius:7px">
              <button class="payout-btn" type="submit">Update</button>
            </form>
          </td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      <?php if (!$paymentDetails && !$landSchemeDetails): ?>
        <tr><td colspan="<?= $isAdmin ? 8 : 7 ?>" style="text-align:center;padding:25px">No eligible collection details for this branch in the selected period.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>
<?php endif; ?>

<?php require 'footer.php'; ?>
