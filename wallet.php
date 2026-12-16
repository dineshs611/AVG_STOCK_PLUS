<?php
require_once __DIR__ . '/config.php';
login_required();

$isAdmin = is_main_admin();
$isBranchHead = is_branch_head();
$isDirector = is_director();
$assignedIds = $isBranchHead ? assigned_branch_ids() : ($isDirector ? director_assigned_branch_ids() : []);
$currentUserStmt = $pdo->prepare('SELECT role, position, branch_id, full_name FROM users WHERE id=? LIMIT 1');
$currentUserStmt->execute([(int)($_SESSION['uid'] ?? 0)]);
$currentUser = $currentUserStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$currentRole = strtolower(trim((string)($currentUser['role'] ?? ($_SESSION['role'] ?? ''))));
$currentPosition = strtoupper(trim((string)($currentUser['position'] ?? ($_SESSION['position'] ?? ''))));
$isBranchAdmin = ($currentRole === 'branch_admin') || ($currentPosition === 'BM');
$canManageManual = $isAdmin; // Land Scheme manual entries can be created only by Main Admin.
$canManageWallet = $isAdmin || $isBranchAdmin || $isBranchHead || $isDirector;
$branchId = (int)($currentUser['branch_id'] ?? current_branch_id());
if ($isBranchAdmin && $branchId < 1) {
    http_response_code(403);
    exit('Your account has no branch assigned. Ask Main Admin to assign a branch.');
}

/* Separate manual entries are stored independently; payment/customer data is not changed. */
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
  KEY idx_wallet_manual_employee (employee_name),
  KEY idx_wallet_manual_date (entry_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$categories = [
  'new_business' => 'New Business — 20%',
  'monthly_card_renewal' => 'Monthly Card Renewal — 20%',
  'monthly_gold_card_renewal' => 'Monthly Gold Card Renewal — 15%',
  'other' => 'Other eligible collection — 20%',
  'land_scheme' => 'Land Scheme — manual record only (0% incentive)'
];
$manualCategories = ['land_scheme' => 'Land Scheme — manual record only (0% incentive)'];
function wallet_rate(string $category, string $schemeName = ''): float {
    $scheme = mb_strtolower(trim($schemeName));
    // Agilan Chit Renewal is eligible collection, but earns no employee incentive.
    if (str_contains($scheme, 'agilan chit renewal')) return 0.0;
    if ($category === 'land_scheme') return 0.0;
    if ($category === 'monthly_gold_card_renewal' || str_contains($scheme, 'monthly gold card renewal') || str_contains($scheme, 'gold card renewal')) return 0.15;
    return 0.20;
}
$branches = $isAdmin ? $pdo->query("SELECT id, branch_name, branch_code FROM branches WHERE active=1 ORDER BY branch_name")->fetchAll(PDO::FETCH_ASSOC) : (($isBranchHead || $isDirector) && $assignedIds ? $pdo->query('SELECT id,branch_name,branch_code FROM branches WHERE active=1 AND id IN ('.implode(',',array_map('intval',$assignedIds)).') ORDER BY branch_name')->fetchAll(PDO::FETCH_ASSOC) : []);
$selectedBranch = ($isAdmin || $isBranchHead || $isDirector) ? (int)($_GET['branch_id'] ?? 0) : $branchId;
if ($isBranchAdmin) $selectedBranch = $branchId;
if (($isBranchHead || $isDirector) && $selectedBranch && !in_array($selectedBranch,$assignedIds,true)) $selectedBranch=0;
$selectedName = $canManageWallet ? trim((string)($_GET['employee'] ?? '')) : trim((string)($currentUser['full_name'] ?? $_SESSION['full_name'] ?? ''));
$selectedPosition = $canManageWallet ? trim((string)($_GET['position'] ?? '')) : $currentPosition;
$notice = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_manual_entry') {
    // Deleting manual wallet entries is restricted to Main Admin only.
    if (!$isAdmin) {
        http_response_code(403);
        exit('Main Admin access required to delete a manual wallet entry.');
    }
    check_csrf();
    $manualId = filter_var($_POST['manual_id'] ?? '', FILTER_VALIDATE_INT);
    if (!$manualId || $manualId < 1) {
        header('Location: wallet.php?manual_delete_error=1');
        exit;
    }
    try {
        // Delete only the standalone manual entry; never touch bills/payments.
        $del = $pdo->prepare("DELETE FROM wallet_manual_entries WHERE id=? LIMIT 1");
        $del->execute([(int)$manualId]);
        header('Location: wallet.php?manual_deleted=' . ($del->rowCount() ? '1' : '0'));
        exit;
    } catch (Throwable $ex) {
        header('Location: wallet.php?manual_delete_error=1');
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_manual_entry') {
    if (!$isAdmin) {
        http_response_code(403);
        exit('Main Admin access required.');
    }
    /* Land Scheme collection must never be entered as a second manual collection row.
       Its incentive is updated against the original Land Scheme payment from Branch Incentive / Payout. */
    header('Location: branch_payout.php?land_payout_required=1');
    exit;
    check_csrf();
    $entryBranch = $isAdmin ? (int)($_POST['branch_id'] ?? 0) : $branchId;
    if ($isBranchHead || $isDirector) { http_response_code(403); exit($isDirector ? 'Director wallet is read-only.' : 'Branch Head wallet is read-only.'); }
    $employee = trim((string)($_POST['employee_name'] ?? ''));
    $entryPosition = strtoupper(trim((string)($_POST['position'] ?? 'SO')));
    $category = trim((string)($_POST['commission_category'] ?? 'new_business'));
    $amount = filter_var($_POST['collection_amount'] ?? '', FILTER_VALIDATE_FLOAT);
    $manualIncentive = filter_var($_POST['manual_incentive'] ?? '', FILTER_VALIDATE_FLOAT);
    $dateInput = trim((string)($_POST['entry_date'] ?? date('Y-m-d')));
    $notes = trim((string)($_POST['notes'] ?? ''));
    $allowedPositions = ['SO','ABM','BM','GM','RM','CMO','DIRECTOR','STAFF'];
    if (!$entryBranch || $employee === '' || !in_array($entryPosition, $allowedPositions, true)
        || !isset($manualCategories[$category]) || $amount === false || $amount <= 0
        || $manualIncentive === false || $manualIncentive < 0
        || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateInput)) {
        $error = 'Branch, employee, position, collection amount, manual incentive amount and date are required.';
    } else {
        // Land Scheme collection is manual-only; incentive is also entered manually.
        try {
            $b = $pdo->prepare('SELECT id FROM branches WHERE id=? AND active=1 LIMIT 1');
            $b->execute([$entryBranch]);
            if (!$b->fetchColumn()) throw new RuntimeException('Invalid branch selected.');
            $rate = 0.0;
            $commission = round((float)$manualIncentive, 2);
            $ins = $pdo->prepare("INSERT INTO wallet_manual_entries
              (branch_id,employee_name,position,commission_category,collection_amount,commission_rate,commission_amount,entry_date,notes,created_by)
              VALUES (?,?,?,?,?,?,?,?,?,?)");
            $ins->execute([$entryBranch,$employee,$entryPosition,$category,(float)$amount,$rate,$commission,$dateInput.' '.date('H:i:s'),$notes ?: null,(int)($_SESSION['uid'] ?? 0)]);
            header('Location: wallet.php?manual_added=1');
            exit;
        } catch (Throwable $ex) {
            $error = 'Could not save the manual wallet entry. Please run wallet_manual_entries_migration.sql and try again.';
        }
    }
}
if (isset($_GET['manual_added'])) $notice = 'Manual wallet entry added successfully.';
if (isset($_GET['manual_deleted']) && $_GET['manual_deleted'] === '1') $notice = 'Manual wallet entry deleted successfully.';
if (isset($_GET['manual_deleted']) && $_GET['manual_deleted'] === '0') $error = 'Manual wallet entry was not found or was already deleted.';
if (isset($_GET['manual_delete_error'])) $error = 'Could not delete the manual wallet entry. Please try again.';

$branchesById = [];
foreach ($pdo->query("SELECT id,branch_name,branch_code FROM branches")->fetchAll(PDO::FETCH_ASSOC) as $br) {
    $branchesById[(int)$br['id']] = $br;
}
$monthStart = date('Y-m-01');
$monthEnd = date('Y-m-01', strtotime('+1 month'));
$records = [];

/* Bill-based records. Land Scheme is excluded by scheme name even if its category says New Business. */
$paymentSql = "SELECT p.id,p.receipt_no,p.paid_at AS entry_date,p.collection_person_name AS employee_name,
  COALESCE(NULLIF(p.collection_position,''),'Staff') AS position,p.branch_id,p.amount AS collection_amount,
  COALESCE(p.commission_category,'new_business') AS commission_category,p.method,
  c.customer_name,s.scheme_name,b.branch_name,b.branch_code,'bill' AS source_type
  FROM payments p
  LEFT JOIN customers c ON c.id=p.customer_id
  LEFT JOIN schemes s ON s.id=p.scheme_id
  LEFT JOIN branches b ON b.id=p.branch_id
  WHERE TRIM(COALESCE(p.collection_person_name,''))<>'' 
    AND LOWER(COALESCE(s.scheme_name,'')) NOT LIKE '%land scheme%'
    AND COALESCE(p.payment_status, CASE WHEN p.method='Cash' THEN 'pending' ELSE 'approved' END)='approved'";
$paymentRows = $pdo->query($paymentSql)->fetchAll(PDO::FETCH_ASSOC);
foreach ($paymentRows as $r) {
    $r['commission_rate'] = wallet_rate((string)$r['commission_category'], (string)($r['scheme_name'] ?? ''));
    $r['commission_amount'] = round((float)$r['collection_amount'] * $r['commission_rate'], 2);
    $r['category_label'] = $categories[$r['commission_category']] ?? 'Other eligible collection — 20%';
    $records[] = $r;
}

/* Manual wallet entries are independent records and never modify payments. */
$manualRows = $pdo->query("SELECT m.id,m.entry_date,m.employee_name,m.position,m.branch_id,m.collection_amount,
  m.commission_category,m.commission_rate,m.commission_amount,m.notes,b.branch_name,b.branch_code,
  NULL AS receipt_no,NULL AS customer_name,NULL AS method,NULL AS scheme_name,'manual' AS source_type
  FROM wallet_manual_entries m LEFT JOIN branches b ON b.id=m.branch_id")->fetchAll(PDO::FETCH_ASSOC);
foreach ($manualRows as $r) {
    $r['paid_at'] = $r['entry_date'];
    $r['category_label'] = $categories[$r['commission_category']] ?? 'Other eligible collection — 20%';
    $records[] = $r;
}

$filtered = [];
foreach ($records as $r) {
    $rb = (int)($r['branch_id'] ?? 0);
    $rn = trim((string)($r['employee_name'] ?? ''));
    $rp = strtoupper(trim((string)($r['position'] ?? 'STAFF')));
    if ($isBranchHead && !in_array($rb,$assignedIds,true)) continue;
    if (!$isAdmin && !$isBranchHead && $rb !== $branchId) continue;
    if (($isAdmin || $isBranchHead) && $selectedBranch > 0 && $rb !== $selectedBranch) continue;
    if ($selectedName !== '' && mb_strtolower($rn) !== mb_strtolower($selectedName)) continue;
    if ($selectedPosition !== '' && $rp !== strtoupper($selectedPosition)) continue;
    if (!$canManageWallet && mb_strtolower($rn) !== mb_strtolower($selectedName)) continue;
    $r['entry_date'] = (string)($r['entry_date'] ?? $r['paid_at'] ?? '');
    $filtered[] = $r;
}

$summary = [];
$totals = ['collection'=>0.0,'incentive'=>0.0,'month_collection'=>0.0,'month_incentive'=>0.0];
foreach ($filtered as $r) {
    $isLandSchemeManual = (($r['source_type'] ?? '') === 'manual' && ($r['commission_category'] ?? '') === 'land_scheme');
    // Land Scheme manual collection is excluded from eligible collection totals, but its manually entered incentive is credited to the wallet.
    $key = (int)$r['branch_id'].'|'.mb_strtolower(trim((string)$r['employee_name'])).'|'.strtoupper(trim((string)$r['position']));
    if (!isset($summary[$key])) {
        $br = $branchesById[(int)$r['branch_id']] ?? [];
        $summary[$key] = ['employee_name'=>$r['employee_name'],'position'=>$r['position'],'branch_id'=>(int)$r['branch_id'],
          'branch_name'=>$br['branch_name'] ?? ($r['branch_name'] ?? 'Unknown'),'branch_code'=>$br['branch_code'] ?? ($r['branch_code'] ?? ''),
          'bill_count'=>0,'scheme_categories'=>[],'scheme_breakdown'=>[],'total_collection'=>0.0,'incentive'=>0.0,'month_collection'=>0.0,'month_incentive'=>0.0];
    }
    $amount = (float)$r['collection_amount']; $commission = (float)$r['commission_amount'];
    $schemeLabel = trim((string)($r['scheme_name'] ?? ''));
    if ($schemeLabel === '') $schemeLabel = trim((string)($r['category_label'] ?? $r['commission_category'] ?? 'Other'));
    if ($schemeLabel === '') $schemeLabel = 'Other';
    if (!in_array($schemeLabel, $summary[$key]['scheme_categories'], true)) $summary[$key]['scheme_categories'][] = $schemeLabel;
    if (!isset($summary[$key]['scheme_breakdown'][$schemeLabel])) {
        $summary[$key]['scheme_breakdown'][$schemeLabel] = ['records'=>0,'collection'=>0.0,'incentive'=>0.0,'month_collection'=>0.0,'month_incentive'=>0.0];
    }
    $summary[$key]['scheme_breakdown'][$schemeLabel]['records']++;
    // Scheme rows and the employee summary TOTAL include manual Land Scheme collection.
    // Global eligible-collection dashboard totals below continue to exclude manual Land Scheme.
    $summary[$key]['scheme_breakdown'][$schemeLabel]['collection'] += $amount;
    $summary[$key]['scheme_breakdown'][$schemeLabel]['incentive'] += $commission;
    $summary[$key]['bill_count']++;
    $summary[$key]['total_collection'] += $amount;
    $summary[$key]['incentive'] += $commission;
    $date = substr((string)$r['entry_date'],0,10);
    if ($date >= $monthStart && $date < $monthEnd) {
        $summary[$key]['scheme_breakdown'][$schemeLabel]['month_collection'] += $amount;
        $summary[$key]['scheme_breakdown'][$schemeLabel]['month_incentive'] += $commission;
        $summary[$key]['month_collection'] += $amount;
        $summary[$key]['month_incentive'] += $commission;
    }
    if (!$isLandSchemeManual) $totals['collection'] += $amount; $totals['incentive'] += $commission;
    if ($date >= $monthStart && $date < $monthEnd) {
        if (!$isLandSchemeManual) $totals['month_collection'] += $amount; $totals['month_incentive'] += $commission;
    }
}
$walletRows = array_values($summary);
usort($walletRows, fn($a,$b) => strcmp($a['branch_name'].' '.$a['employee_name'], $b['branch_name'].' '.$b['employee_name']));

// Employee bank details are primarily stored in ABM/SO Directory (collection_team).
// Fall back to users only for older installations that store bank details there.
$bankDetailsAvailable = false;
$bankByKey = [];
$addBankRecord = static function(array $record) use (&$bankByKey): void {
    $nameKey = mb_strtolower(trim((string)($record['full_name'] ?? '')));
    if ($nameKey === '') return;
    $branchKey = (int)($record['branch_id'] ?? 0);
    $key = $branchKey.'|'.$nameKey;
    if (!isset($bankByKey[$key]) || empty($bankByKey[$key]['bank_account_number'])) $bankByKey[$key] = $record;
    if (!isset($bankByKey['*|'.$nameKey]) || empty($bankByKey['*|'.$nameKey]['bank_account_number'])) $bankByKey['*|'.$nameKey] = $record;
};
try {
    $teamColumns = $pdo->query('SHOW COLUMNS FROM collection_team')->fetchAll(PDO::FETCH_COLUMN);
    $teamRequired = ['account_holder','bank_name','account_number','ifsc_code','bank_branch'];
    if (count(array_intersect($teamRequired, $teamColumns)) === count($teamRequired)) {
        $teamRows = $pdo->query("SELECT full_name,branch_id,account_holder AS bank_account_name,bank_name,account_number AS bank_account_number,ifsc_code AS bank_ifsc,bank_branch,'' AS bank_upi FROM collection_team WHERE active=1 ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($teamRows as $row) $addBankRecord($row);
        $bankDetailsAvailable = true;
    }
} catch (Throwable $bankLookupError) {
    // collection_team may not exist on an older installation; try users below.
}
try {
    $userColumns = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
    $userBankColumns = ['bank_account_name','bank_name','bank_account_number','bank_ifsc','bank_branch'];
    if (count(array_intersect($userBankColumns, $userColumns)) === count($userBankColumns)) {
        $userHasUpi = in_array('bank_upi', $userColumns, true);
        $upiSelect = $userHasUpi ? 'bank_upi' : "'' AS bank_upi";
        $bankUsers = $pdo->query("SELECT full_name,branch_id,bank_account_name,bank_name,bank_account_number,bank_ifsc,bank_branch,$upiSelect FROM users WHERE active=1 ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($bankUsers as $row) $addBankRecord($row);
        $bankDetailsAvailable = true;
    }
} catch (Throwable $bankLookupError) {
    // Keep the wallet working even if this older schema has no user bank fields.
}
$lookupBank = static function(int $branch, string $name) use (&$bankByKey, $bankDetailsAvailable): array {
    if (!$bankDetailsAvailable) return [];
    $nameKey = mb_strtolower(trim($name));
    return $bankByKey[$branch.'|'.$nameKey] ?? $bankByKey['*|'.$nameKey] ?? [];
};
usort($filtered, fn($a,$b) => strcmp((string)$b['entry_date'], (string)$a['entry_date']));
if (($_GET['export'] ?? $_POST['export'] ?? '') === 'excel') {
    // Build the Excel report from the exact scheme_name values stored in the schemes table.
    // Incentive in this export follows the active wallet rules: Monthly Gold Card Renewal 15%,
    // Agilan Chit Renewal 0%, Monthly Gold Card Renewal 15%, Land Scheme manual 0%, and other eligible schemes 20%.
    // This report intentionally contains INCENTIVE values only (not collection amounts).
    // Rules: Agilan Chit Renewal = 0%; Monthly Gold Card Renewal = 15%;
    // other eligible schemes = 20%; Land Scheme manual incentive uses the manually entered amount.
    $schemeBuckets = [
        'agilan_chit_new'=>0.0, 'agilan_chit_renewal'=>0.0, 'gold_coin'=>0.0,
        'land_saving'=>0.0, 'land_manual'=>0.0, 'monthly_gold_card_new'=>0.0,
        'monthly_gold_card_renewal'=>0.0, 'other'=>0.0
    ];
    $employeeExport = [];
    foreach ($filtered as $r) {
        $name = trim((string)($r['employee_name'] ?? ''));
        if ($name === '') continue;
        $branch = (int)($r['branch_id'] ?? 0);
        $position = strtoupper(trim((string)($r['position'] ?? 'STAFF')));
        $key = $branch.'|'.mb_strtolower($name).'|'.$position;
        if (!isset($employeeExport[$key])) {
            $employeeExport[$key] = [
                'name'=>$name, 'position'=>$position, 'branch_id'=>$branch,
                'branch_name'=>(string)($r['branch_name'] ?? ''),
                'branch_code'=>(string)($r['branch_code'] ?? ''),
                'buckets'=>$schemeBuckets, 'total_incentive'=>0.0
            ];
        }
        $amount = (float)($r['collection_amount'] ?? 0);
        $scheme = mb_strtolower(trim((string)($r['scheme_name'] ?? '')));
        $category = mb_strtolower(trim((string)($r['commission_category'] ?? '')));
        $isManualLand = (($r['source_type'] ?? '') === 'manual') || str_contains($scheme, 'land scheme') || $category === 'land_scheme';
        if ($isManualLand) {
            $bucket = 'land_manual';
            $rate = 0.0;
        } elseif (str_contains($scheme, 'agilan chit new')) {
            $bucket = 'agilan_chit_new'; $rate = 0.20;
        } elseif (str_contains($scheme, 'agilan chit renewal')) {
            $bucket = 'agilan_chit_renewal'; $rate = 0.00;
        } elseif (str_contains($scheme, 'gold coin')) {
            $bucket = 'gold_coin'; $rate = 0.20;
        } elseif (str_contains($scheme, 'land saving') || preg_match('/\blss\b/', $scheme)) {
            $bucket = 'land_saving'; $rate = 0.20;
        } elseif (str_contains($scheme, 'monthly gold card new')) {
            $bucket = 'monthly_gold_card_new'; $rate = 0.20;
        } elseif (str_contains($scheme, 'monthly gold card renewal') || str_contains($scheme, 'gold card renewal')) {
            $bucket = 'monthly_gold_card_renewal'; $rate = 0.15;
        } else {
            $bucket = 'other';
            $rate = 0.20;
        }
        // Manual Land Scheme uses its saved manual incentive; all bill rows use the scheme rate.
        $incentive = (($r['source_type'] ?? '') === 'manual')
            ? (float)($r['commission_amount'] ?? 0)
            : round($amount * $rate, 2);
        $employeeExport[$key]['buckets'][$bucket] += $incentive;
        $employeeExport[$key]['total_incentive'] += $incentive;
    }
    uasort($employeeExport, static fn($a,$b) => strcmp($a['branch_name'].' '.$a['name'], $b['branch_name'].' '.$b['name']));

    // Create a real Office Open XML .xlsx workbook, with scheme-wise incentives only.
    $employeeRows = [];
    $employeeRows[] = [['AVG STOCK PLUS - EMPLOYEE WALLET INCENTIVE REPORT','s',1]];
    $employeeRows[] = array_map(static fn($v)=>[$v,'s',2], [
        'S.NO','NAME OF EMPLOYEE','BRANCH NAME','POSITION',
        'AGILAN CHIT NEW INCENTIVE (20%)','AGILAN CHIT RENEWAL INCENTIVE (0%)',
        'GOLD COIN SCHEME INCENTIVE (20%)','LAND SAVING SCHEME INCENTIVE (20%)',
        'LAND SCHEME MANUAL INCENTIVE','MONTHLY GOLD CARD NEW INCENTIVE (20%)',
        'MONTHLY GOLD CARD RENEWAL INCENTIVE (15%)','OTHER / NEW SCHEMES INCENTIVE (20%)',
        'TOTAL INCENTIVE'
    ]);
    $totalBuckets=$schemeBuckets; $totalIncentive=0.0; $sn=0;
    foreach ($employeeExport as $r) {
        $sn++; $b=$r['buckets'];
        $employeeRows[] = [
            [$sn,'n',3],[$r['name'],'s',3],[(($r['branch_name'] ?: 'Unknown').' ('.($r['branch_code'] ?: '').')'),'s',3],[$r['position'],'s',3],
            [$b['agilan_chit_new'],'n',4],[$b['agilan_chit_renewal'],'n',4],[$b['gold_coin'],'n',4],[$b['land_saving'],'n',4],
            [$b['land_manual'],'n',4],[$b['monthly_gold_card_new'],'n',4],[$b['monthly_gold_card_renewal'],'n',4],[$b['other'],'n',4],[$r['total_incentive'],'n',4]
        ];
        foreach ($totalBuckets as $k=>$v) $totalBuckets[$k]+=$b[$k];
        $totalIncentive += $r['total_incentive'];
    }
    $employeeRows[] = [
        ['TOTAL','s',5],['','s',5],['','s',5],['','s',5],
        [$totalBuckets['agilan_chit_new'],'n',5],[$totalBuckets['agilan_chit_renewal'],'n',5],[$totalBuckets['gold_coin'],'n',5],[$totalBuckets['land_saving'],'n',5],
        [$totalBuckets['land_manual'],'n',5],[$totalBuckets['monthly_gold_card_new'],'n',5],[$totalBuckets['monthly_gold_card_renewal'],'n',5],[$totalBuckets['other'],'n',5],[$totalIncentive,'n',5]
    ];
    $employeeRows[] = [['Report date: '.date('d-m-Y').' | This report shows incentive amounts only; collection amounts are not included.','s',6]];
    $employeeRows[] = [['Rules: Agilan Chit Renewal = 0%; Monthly Gold Card Renewal = 15%; other eligible schemes = 20%; Land Scheme manual incentive is the manually entered amount.','s',6]];

    $bankRows = [];
    $bankRows[] = [['AVG STOCK PLUS - EMPLOYEE BANK DETAILS','s',1]];
    $bankRows[] = array_map(static fn($v)=>[$v,'s',2], ['S.NO','NAME OF EMPLOYEE','BRANCH NAME','POSITION','ACCOUNT HOLDER NAME','ACCOUNT NUMBER','IFSC CODE','BANK BRANCH NAME','BANK NAME']);
    $sn=0;
    foreach ($employeeExport as $r) {
        $sn++; $bd=$lookupBank((int)$r['branch_id'], (string)$r['name']);
        $bankRows[] = [[$sn,'n',3],[$r['name'],'s',3],[(($r['branch_name'] ?: 'Unknown').' ('.($r['branch_code'] ?: '').')'),'s',3],[$r['position'],'s',3],[($bd['bank_account_name'] ?? '') ?: 'Not added','s',3],[($bd['bank_account_number'] ?? '') ?: 'Not added','s',3],[($bd['bank_ifsc'] ?? '') ?: 'Not added','s',3],[($bd['bank_branch'] ?? '') ?: 'Not added','s',3],[($bd['bank_name'] ?? '') ?: 'Not added','s',3]];
    }
    $bankRows[] = [['Note: Bank details are read from ABM/SO Directory or users table where available.','s',6]];

    if (!class_exists('ZipArchive')) {
        http_response_code(500);
        exit('Real Excel .xlsx export requires PHP ZipArchive. In Hostinger, open PHP Configuration/Extensions and enable ZipArchive, then retry.');
    }
    $xmlEsc = static fn($v) => htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $colLetter = static function(int $n): string { $s=''; while($n>0){$m=($n-1)%26;$s=chr(65+$m).$s;$n=intdiv($n-1,26);} return $s; };
    $makeSheet = static function(array $rows, array $widths) use ($xmlEsc,$colLetter): string {
        $out='<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheetViews><sheetView workbookViewId="0"><pane ySplit="2" topLeftCell="A3" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>';
        foreach($widths as $i=>$w) $out.='<col min="'.($i+1).'" max="'.($i+1).'" width="'.(float)$w.'" customWidth="1"/>';
        $out.='</cols><sheetData>';
        foreach($rows as $ri=>$row){$rn=$ri+1;$out.='<row r="'.$rn.'">';foreach($row as $ci=>$cell){$value=$cell[0]??'';$type=$cell[1]??'s';$style=(int)($cell[2]??3);$ref=$colLetter($ci+1).$rn;$out.='<c r="'.$ref.'" s="'.$style.'"'.($type==='n'?' t="n"':' t="inlineStr"').'><'.($type==='n'?'v':'is><t xml:space="preserve"').'>'.$xmlEsc($value).($type==='n'?'</v>':'</t></is>').'</c>';}$out.='</row>';}
        return $out.'</sheetData><autoFilter ref="A2:'.$colLetter(max(1,count($widths))).max(2,count($rows)-2).'"/><pageMargins left="0.25" right="0.25" top="0.5" bottom="0.5" header="0.2" footer="0.2"/></worksheet>';
    };
    $tmp = tempnam(sys_get_temp_dir(), 'wallet_xlsx_');
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) { http_response_code(500); exit('Unable to create Excel workbook.'); }
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Employee Collection" sheetId="1" r:id="rId1"/><sheet name="Bank Details" sheetId="2" r:id="rId2"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/><Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="3"><font><sz val="10"/><name val="Calibri"/></font><font><b/><sz val="14"/><name val="Calibri"/></font><font><b/><sz val="10"/><name val="Calibri"/></font></fonts><fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFEBC8E8"/><bgColor indexed="64"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFF4A477"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left style="thin"><color auto="1"/></left><right style="thin"><color auto="1"/></right><top style="thin"><color auto="1"/></top><bottom style="thin"><color auto="1"/></bottom><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="7"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyAlignment="1"><alignment horizontal="center"/></xf><xf numFmtId="0" fontId="2" fillId="3" borderId="1" xfId="0" applyAlignment="1"><alignment horizontal="center" wrapText="1"/></xf><xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0"/><xf numFmtId="4" fontId="0" fillId="0" borderId="1" xfId="0"/><xf numFmtId="4" fontId="2" fillId="3" borderId="1" xfId="0"/><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>');
    $zip->addFromString('xl/worksheets/sheet1.xml', $makeSheet($employeeRows,[8,28,26,15,25,28,26,28,24,29,34,28,20]));
    $zip->addFromString('xl/worksheets/sheet2.xml', $makeSheet($bankRows,[8,28,26,15,28,24,20,25,24]));
    $zip->close();
    // Clear accidental buffered HTML/whitespace so the response is a clean .xlsx binary file.
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="employee_wallet_incentive_report_'.date('Ymd_His').'.xlsx"');
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: '.filesize($tmp));
    header('Cache-Control: no-store, no-cache, must-revalidate');
    readfile($tmp); @unlink($tmp); exit;
}
$title='Employee Wallet'; require 'header.php';
?>
<style>
.wallet-hero{background:linear-gradient(120deg,#0b3a87,#1768cf,#642bd1);color:#fff;border-radius:16px;padding:22px;margin-bottom:18px;box-shadow:0 8px 24px #143d801c}.wallet-hero h1{margin:0 0 6px;font-size:25px}.wallet-hero p{margin:0;opacity:.88}.wallet-stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px;margin:16px 0}.wallet-stat{background:#fff;border:1px solid #dbe7f8;border-radius:14px;padding:18px;box-shadow:0 3px 12px #12366c0a}.wallet-stat label{display:block;color:#63718a;font-size:13px;margin-bottom:8px}.wallet-stat strong{font-size:23px;color:#0b3474}.wallet-section{background:#fff;border:1px solid #dbe7f8;border-radius:14px;padding:18px;margin:16px 0;box-shadow:0 3px 12px #12366c0a}.wallet-filter{display:flex;gap:12px;align-items:end;flex-wrap:wrap}.wallet-filter label{display:block;font-weight:700;font-size:13px;margin-bottom:6px}.wallet-filter select,.wallet-filter input{min-width:170px;padding:10px;border:1px solid #cbd8ed;border-radius:8px;background:#fff}.wallet-table{width:100%;border-collapse:collapse;font-size:13px}.wallet-table th,.wallet-table td{padding:11px 10px;border-bottom:1px solid #e7edf7;text-align:left;white-space:nowrap}.wallet-table th{background:#f0f5ff;color:#243d65}.wallet-table .money{font-weight:700;color:#0756b8}.wallet-table .incentive{font-weight:800;color:#087b43}.wallet-scroll{overflow-x:auto}.wallet-badge{display:inline-block;padding:4px 8px;border-radius:20px;background:#eaf2ff;color:#1455a5;font-size:11px;font-weight:700}.wallet-note{background:#fff8e8;border:1px solid #f4d48b;color:#765411;padding:12px;border-radius:10px;font-size:13px;line-height:1.5}.wallet-empty{padding:24px;text-align:center;color:#68778f}.wallet-manual-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}.wallet-manual-grid label{font-size:13px;font-weight:700;display:block}.wallet-manual-grid input,.wallet-manual-grid select,.wallet-manual-grid textarea{box-sizing:border-box;width:100%;margin-top:6px;padding:10px;border:1px solid #cbd8ed;border-radius:8px;background:#fff}.wallet-manual-grid .wide{grid-column:1/-1}@media(max-width:760px){.wallet-stats{grid-template-columns:1fr}.wallet-hero h1{font-size:21px}.wallet-section{padding:12px}.wallet-manual-grid{grid-template-columns:1fr}}
</style>
<section class="wallet-hero"><h1>₹ Employee Wallet</h1><p>Agilan Chit Renewal = 0% incentive; Monthly Gold Card Renewal = 15%; other eligible schemes = 20%. Land Scheme is manual-only.</p></section>
<?php if($notice): ?><div class="wallet-note" style="background:#eafaf0;color:#12613a;border-color:#b8e8ca"><?=e($notice)?></div><?php endif; ?>
<?php if($error): ?><div class="wallet-note" style="background:#fff0f0;color:#8d1c1c;border-color:#f0bcbc"><?=e($error)?></div><?php endif; ?>
<div class="wallet-stats">
  <div class="wallet-stat"><label>Total Eligible Collection (Land Scheme excluded)</label><strong><?=money($totals['collection'])?></strong></div>
  <div class="wallet-stat"><label>Total Incentive Wallet Balance</label><strong><?=money($totals['incentive'])?></strong></div>
  <div class="wallet-stat"><label>This Month Incentive</label><strong><?=money($totals['month_incentive'])?></strong></div>
</div>
<?php if($canManageManual && !$isBranchHead): ?>
<section class="wallet-section"><h2 style="margin-top:0">Land Scheme Manual Incentive</h2>
<p style="font-size:13px;color:#65758d">Land Scheme collection is already stored in the original bill/payment. Do not create another manual collection entry. To set or update the incentive amount, open <b>Branch Incentive / Payout</b> and update the Land Scheme payment directly. This keeps the collection as a single entry.</p>
<p><a class="button" href="branch_payout.php">Open Branch Incentive / Payout</a></p></section>
<?php endif; ?>
<?php if($canManageWallet): ?>
<section class="wallet-section"><h2 style="margin-top:0">Filter Employee Wallets</h2><form class="wallet-filter" method="get">
<?php if($isAdmin || $isBranchHead || $isDirector): ?><div><label>Branch</label><select name="branch_id"><option value="0">All Assigned Branches</option><?php foreach($branches as $br): ?><option value="<?=$br['id']?>" <?=$selectedBranch===(int)$br['id']?'selected':''?>><?=e($br['branch_name'].' ('.$br['branch_code'].')')?></option><?php endforeach; ?></select></div><?php else: ?><div><label>Branch</label><input value="<?=e($_SESSION['branch_name']??('Branch #'.$branchId))?>" readonly></div><?php endif; ?>
<div><label>Employee name</label><input name="employee" value="<?=e($selectedName)?>" placeholder="All employees"></div>
<div><label>Position</label><select name="position"><option value="">All Positions</option><?php foreach(['SO','ABM','BM','GM','RM','CMO','Director','STAFF'] as $pos): ?><option value="<?=$pos?>" <?=$selectedPosition===$pos?'selected':''?>><?=$pos?></option><?php endforeach; ?></select></div>
<button class="button" type="submit">Apply Filter</button><button class="button" type="submit" name="export" value="excel">Download Excel</button><a class="button secondary" href="wallet.php">Reset</a>
</form></section>
<?php endif; ?>
<section class="wallet-section"><h2 style="margin-top:0">Individual Employee Wallet Summary</h2><p style="font-size:13px;color:#66758d">Each scheme is shown on a separate row. Employee TOTAL collection includes manual Land Scheme entries; Land Scheme incentive remains manually entered. The top eligible-collection dashboard total still excludes manual Land Scheme.</p><div class="wallet-scroll"><table class="wallet-table"><thead><tr><?php if($canManageWallet): ?><th>Employee</th><th>Position</th><th>Branch</th><?php endif; ?><th>Account Holder</th><th>Bank Name</th><th>Account Number</th><th>IFSC Code</th><th>Bank Branch</th><th>UPI ID</th><th>Scheme / Category</th><th>Records</th><th>Scheme Collection</th><th>Scheme Incentive</th><th>This Month Collection</th><th>This Month Incentive</th></tr></thead><tbody>
<?php if(!$walletRows): ?><tr><td colspan="<?=$canManageWallet?15:12?>" class="wallet-empty">No eligible collection records found.</td></tr><?php else: foreach($walletRows as $r): $accountDetails=$lookupBank((int)($r['branch_id']??0),(string)$r['employee_name']); $breakdown=$r['scheme_breakdown']??[]; ksort($breakdown); foreach($breakdown as $schemeName=>$sr): ?><tr><?php if($canManageWallet): ?><td><strong><?=e($r['employee_name'])?></strong></td><td><span class="wallet-badge"><?=e($r['position'])?></span></td><td><?=e(($r['branch_name']??'Unknown').' ('.($r['branch_code']??'').')')?></td><?php endif; ?><td><?=e(($accountDetails['bank_account_name']??'') ?: 'Not Added')?></td><td><?=e(($accountDetails['bank_name']??'') ?: 'Not Added')?></td><td><?=e(($accountDetails['bank_account_number']??'') ?: 'Not Added')?></td><td><?=e(($accountDetails['bank_ifsc']??'') ?: 'Not Added')?></td><td><?=e(($accountDetails['bank_branch']??'') ?: 'Not Added')?></td><td><?=e(($accountDetails['bank_upi']??'') ?: 'Not Added')?></td><td><?=e($schemeName)?></td><td><?=number_format((int)$sr['records'])?></td><td class="money"><?=money($sr['collection'])?></td><td class="incentive"><?=money($sr['incentive'])?></td><td><?=money($sr['month_collection'])?></td><td class="incentive"><?=money($sr['month_incentive'])?></td></tr><?php endforeach; ?><tr style="background:#f0f5ff;font-weight:800"><?php if($canManageWallet): ?><td><?=e($r['employee_name'])?> — TOTAL</td><td><?=e($r['position'])?></td><td><?=e(($r['branch_name']??'Unknown').' ('.($r['branch_code']??'').')')?></td><?php endif; ?><td><?=e(($accountDetails['bank_account_name']??'') ?: 'Not Added')?></td><td><?=e(($accountDetails['bank_name']??'') ?: 'Not Added')?></td><td><?=e(($accountDetails['bank_account_number']??'') ?: 'Not Added')?></td><td><?=e(($accountDetails['bank_ifsc']??'') ?: 'Not Added')?></td><td><?=e(($accountDetails['bank_branch']??'') ?: 'Not Added')?></td><td><?=e(($accountDetails['bank_upi']??'') ?: 'Not Added')?></td><td>Total Collection (including Land Scheme)</td><td><?=number_format((int)$r['bill_count'])?></td><td class="money"><?=money($r['total_collection'])?></td><td class="incentive"><?=money($r['incentive'])?></td><td><?=money($r['month_collection'])?></td><td class="incentive"><?=money($r['month_incentive'])?></td></tr><?php endforeach; endif; ?>
</tbody></table></div></section>
<section class="wallet-section"><h2 style="margin-top:0">Collection Details</h2><p style="color:#66758d;font-size:13px">All eligible billing records and manual wallet entries are shown. Land Scheme is excluded.</p><div class="wallet-scroll"><table class="wallet-table"><thead><tr><th>Date / Time</th><th>Source</th><th>Receipt</th><th>Customer</th><?php if($canManageWallet): ?><th>Employee</th><th>Position</th><th>Branch</th><?php endif; ?><th>Account Holder</th><th>Bank Name</th><th>Account Number</th><th>IFSC Code</th><th>Bank Branch</th><th>UPI ID</th><th>Scheme / Category</th><th>Collection</th><th>Rate</th><th>Incentive</th><th>Method</th><th>Notes</th><?php if($isAdmin): ?><th>Actions</th><?php endif; ?></tr></thead><tbody>
<?php if(!$filtered): ?><tr><td colspan="<?=$isAdmin?20:($canManageWallet?19:16)?>" class="wallet-empty">No eligible records found.</td></tr><?php else: foreach($filtered as $r): $accountDetails=$lookupBank((int)($r['branch_id']??0),(string)($r['employee_name']??'')); ?><tr><td><?=e(date('d M Y h:i A',strtotime($r['entry_date'])))?></td><td><?=e($r['source_type']==='manual'?'Manual':'Bill')?></td><td><?=e($r['receipt_no']??'—')?></td><td><?=e($r['customer_name']??'—')?></td><?php if($canManageWallet): ?><td><?=e($r['employee_name'])?></td><td><?=e($r['position'])?></td><td><?=e(($r['branch_name']??'Unknown').' ('.($r['branch_code']??'').')')?></td><?php endif; ?><td><?=e(($accountDetails['bank_account_name']??'') ?: 'Not Added')?></td><td><?=e(($accountDetails['bank_name']??'') ?: 'Not Added')?></td><td><?=e(($accountDetails['bank_account_number']??'') ?: 'Not Added')?></td><td><?=e(($accountDetails['bank_ifsc']??'') ?: 'Not Added')?></td><td><?=e(($accountDetails['bank_branch']??'') ?: 'Not Added')?></td><td><?=e(($accountDetails['bank_upi']??'') ?: 'Not Added')?></td><td><?=e($r['scheme_name']??($r['category_label']??''))?></td><td class="money"><?=money($r['collection_amount'])?></td><td><?=number_format((float)$r['commission_rate']*100,0)?>%</td><td class="incentive"><?=money($r['commission_amount'])?></td><td><?=e($r['method']??'—')?></td><td><?=e($r['notes']??'—')?></td><?php if($isAdmin): ?><td><?php if(($r['source_type']??'')==='manual'): ?><form method="post" style="display:inline" onsubmit="return confirm('Delete this manual wallet entry? This cannot be undone.');"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="delete_manual_entry"><input type="hidden" name="manual_id" value="<?= (int)$r['id'] ?>"><button type="submit" class="button" style="background:#dc2626;padding:6px 10px">Delete</button></form><?php else: ?><span style="color:#98a2b3">—</span><?php endif; ?></td><?php endif; ?></tr><?php endforeach; endif; ?>
</tbody></table></div></section>
<div class="wallet-note"><strong>Rules:</strong> Monthly Gold Card Renewal = 15%; all other eligible payment categories = 20%. Land Scheme can only be entered manually; its collection is excluded from eligible totals and its incentive is entered manually. Manual entries are stored separately and do not modify existing bills, customers, schemes, or payments. These are calculated internal wallet values, not automatic bank payouts.</div>
<?php require 'footer.php'; ?>
