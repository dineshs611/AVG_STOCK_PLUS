<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/gold_monthly_helpers.php';
login_required();

$isAdmin = is_main_admin();
$isBranchHead = is_branch_head();
$isDirector = is_director();
$branchId = current_branch_id();
$assignedIds = $isBranchHead ? assigned_branch_ids() : ($isDirector ? director_assigned_branch_ids() : []);
if (($isBranchHead || $isDirector) && !$assignedIds && $branchId > 0) $assignedIds = [$branchId];

// Company-side return payment tracking for completed Gold Monthly cycles.
// This is intentionally separate from normal customer payment/OCR/UTR logic.
try {
    try { ensure_gold_month_count_column($pdo); ensure_gold_monthly_table($pdo); } catch(Throwable $schemaIgnored) {}
    $pdo->exec("CREATE TABLE IF NOT EXISTS gold_monthly_return_payments (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        customer_id INT NOT NULL,
        branch_id INT NOT NULL,
        cycle_number INT NOT NULL DEFAULT 1,
        customer_paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
        additional_return_months INT NOT NULL DEFAULT 0,
        amount DECIMAL(12,2) NOT NULL DEFAULT 0,
        return_date DATE NOT NULL,
        payment_mode VARCHAR(30) NOT NULL DEFAULT 'Bank',
        transaction_id VARCHAR(190) NULL,
        proof_file VARCHAR(255) NULL,
        notes VARCHAR(500) NULL,
        created_by INT NULL,
        confirmed_at TIMESTAMP NULL DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_gold_return_cycle (customer_id, branch_id, cycle_number),
        KEY idx_gold_return_customer (customer_id, branch_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Upgrade older installations without changing any existing billing/OCR/payment tables.
    try {
        $cols = $pdo->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='gold_monthly_return_payments'")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('customer_paid_amount', $cols, true)) $pdo->exec("ALTER TABLE gold_monthly_return_payments ADD COLUMN customer_paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER cycle_number");
        if (!in_array('additional_return_months', $cols, true)) $pdo->exec("ALTER TABLE gold_monthly_return_payments ADD COLUMN additional_return_months INT NOT NULL DEFAULT 0 AFTER customer_paid_amount");
        if (!in_array('confirmed_at', $cols, true)) $pdo->exec("ALTER TABLE gold_monthly_return_payments ADD COLUMN confirmed_at TIMESTAMP NULL DEFAULT NULL AFTER created_by");
    } catch(Throwable $e) {}
} catch(Throwable $e) {}
try { ensure_gold_card_schema($pdo); } catch(Throwable $e) {}

$returnMsg = '';
$returnErr = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_gold_return'])) {
    // Read the target from both the hidden fields and the combined target value.
    // The combined value is used as a reliable fallback for older cached pages.
    $customerId = (int)($_POST['customer_id'] ?? 0);
    $returnBranchId = (int)($_POST['branch_id'] ?? 0);
    $returnCardId = (int)($_POST['card_id'] ?? 0);
    $cycleNumber = (int)($_POST['cycle_number'] ?? 0);
    $returnTarget = trim((string)($_POST['return_target'] ?? ''));
    if ($returnTarget !== '') {
        $parts = explode('|', $returnTarget);
        if (count($parts) >= 3) {
            if ((int)$parts[0] > 0) $customerId = (int)$parts[0];
            if ((int)$parts[1] > 0) $returnBranchId = (int)$parts[1];
            if ((int)$parts[2] > 0) $cycleNumber = (int)$parts[2];
            if (count($parts) >= 4 && (int)$parts[3] > 0) $returnCardId = (int)$parts[3];
        }
    }
    $cycleNumber = max(1, $cycleNumber);
    if($returnCardId<1 && $customerId>0 && $returnBranchId>0){ try { $cq=$pdo->prepare("SELECT gold_card_id FROM payments WHERE customer_id=? AND branch_id=? AND gold_card_id IS NOT NULL ORDER BY id ASC LIMIT 1"); $cq->execute([$customerId,$returnBranchId]); $returnCardId=(int)$cq->fetchColumn(); } catch(Throwable $e) {} }
    $postedCustomerPaid = (float)($_POST['customer_paid_amount'] ?? 0);
    $cyclePaidAmountPosted = (float)($_POST['cycle_paid_amount'] ?? 0);
    if ($cyclePaidAmountPosted > 0) $postedCustomerPaid = $cyclePaidAmountPosted;
    $additionalReturnMonths = max(0, (int)($_POST['additional_return_months'] ?? 0));
    $returnAmount = (float)($_POST['return_amount'] ?? 0);
    $returnDate = trim((string)($_POST['return_date'] ?? date('Y-m-d')));
    $paymentMode = trim((string)($_POST['payment_mode'] ?? 'Bank'));
    $transactionId = trim((string)($_POST['transaction_id'] ?? ''));
    $notes = trim((string)($_POST['notes'] ?? ''));

    // If the browser did not populate the paid amount, calculate it from the
    // same Gold Monthly records shown in the tracker. This is a safety fallback
    // for cached/older browser JavaScript and guarantees 55,000 + 3*5,000 = 70,000.
    if ($postedCustomerPaid <= 0 && $customerId > 0 && $returnBranchId > 0) {
        try {
            $q = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM payments WHERE customer_id=? AND branch_id=? ".($returnCardId>0?" AND gold_card_id=".(int)$returnCardId:"")." AND scheme_id IN (SELECT id FROM schemes WHERE LOWER(TRIM(COALESCE(scheme_name,''))) LIKE '%monthly gold card%') AND COALESCE(payment_status, CASE WHEN method='Cash' THEN 'pending' ELSE 'approved' END)='approved'");
            $q->execute([$customerId,$returnBranchId]);
            $postedCustomerPaid = (float)$q->fetchColumn();
        } catch(Throwable $e) {}
    }

    $allowedModes = ['Bank','UPI','Cash','Other'];
    if (!in_array($paymentMode, $allowedModes, true)) $paymentMode = 'Bank';

    // Resolve the branch from the customer's actual Gold Monthly tracker history
    // when the browser sends an empty/stale branch value. The tracker allocation
    // table is the source of truth here; do not depend on a scheme-name text match.
    if ($customerId > 0 && $returnBranchId <= 0) {
        try {
            $q = $pdo->prepare("SELECT branch_id
                FROM gold_monthly_payment_months
                WHERE customer_id=?
                ORDER BY month_start DESC,id DESC LIMIT 1");
            $q->execute([$customerId]);
            $returnBranchId = (int)$q->fetchColumn();
        } catch(Throwable $e) {}
    }

    // Main Admin can use all branches. Branch Head/Director can use assigned
    // branches. Normal branch users can use their own branch.
    $canUseBranch = (bool)$isAdmin;
    if (!$canUseBranch && (($isBranchHead ?? false) || ($isDirector ?? false))) {
        $canUseBranch = in_array($returnBranchId, array_map('intval', $assignedIds ?? []), true);
    }
    if (!$canUseBranch) $canUseBranch = ($returnBranchId > 0 && $returnBranchId === (int)($branchId ?? 0));

    // Validate the customer and branch independently. For Gold Monthly return,
    // use the same gold_monthly_payment_months table that builds the tracker.
    // This avoids rejecting valid customers because the legacy customer/branch
    // master or scheme-name data is incomplete.
    $customerExists = false;
    $branchExists = false;
    $targetGoldExists = false;
    $completedCycleCount = 0;
    if ($customerId > 0) {
        try {
            $q = $pdo->prepare("SELECT id FROM customers WHERE id=? LIMIT 1");
            $q->execute([$customerId]);
            $customerExists = (bool)$q->fetchColumn();
        } catch(Throwable $e) {}
    }
    if ($returnBranchId > 0) {
        try {
            $q = $pdo->prepare("SELECT id FROM branches WHERE id=? LIMIT 1");
            $q->execute([$returnBranchId]);
            $branchExists = (bool)$q->fetchColumn();
        } catch(Throwable $e) {}
    }
    if ($customerId > 0 && $returnBranchId > 0) {
        try {
            // The tracker can display valid Gold Monthly months even when the
            // allocation table is empty, because it has a display-only fallback
            // built from the original approved payment rows. Return validation
            // must use the same source, otherwise a visible 11/11 customer can
            // incorrectly show "Invalid customer, branch or cycle".
            $monthSet = [];

            // 1) Persisted monthly allocation rows.
            try {
                $q = $pdo->prepare("SELECT month_start FROM gold_monthly_payment_months WHERE customer_id=? AND branch_id=? ".($returnCardId>0?" AND card_id=".(int)$returnCardId:"")." ORDER BY month_start,id");
                $q->execute([$customerId,$returnBranchId]);
                foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $ms) {
                    $ym = substr((string)$ms, 0, 7);
                    if ($ym !== '') $monthSet[$ym] = true;
                }
            } catch(Throwable $e) {}

            // 2) Historical Excel-imported months.
            try {
                $q = $pdo->prepare("SELECT month_start FROM gold_monthly_excel_imports WHERE customer_id=? AND branch_id=? ORDER BY month_start,id");
                $q->execute([$customerId,$returnBranchId]);
                foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $ms) {
                    $ym = substr((string)$ms, 0, 7);
                    if ($ym !== '') $monthSet[$ym] = true;
                }
            } catch(Throwable $e) {}

            // 3) Original approved Monthly Gold Card payments. This is the
            // critical fallback for older bills that do not have allocation rows.
            try {
                $q = $pdo->prepare("SELECT p.amount,p.bill_date,p.paid_at,COALESCE(p.gold_month_count,0) AS gold_month_count, COALESCE(p.gold_monthly_installment,5000) AS gold_monthly_installment
                    FROM payments p
                    INNER JOIN schemes s ON s.id=p.scheme_id
                    WHERE p.customer_id=? AND p.branch_id=? ".($returnCardId>0?" AND p.gold_card_id=".(int)$returnCardId:"")."
                      AND LOWER(TRIM(COALESCE(s.scheme_name,''))) LIKE '%monthly gold card%'
                      AND COALESCE(p.payment_status, CASE WHEN p.method='Cash' THEN 'pending' ELSE 'approved' END)='approved'
                    ORDER BY COALESCE(p.bill_date,DATE(p.paid_at)),p.id");
                $q->execute([$customerId,$returnBranchId]);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $pp) {
                    $d = !empty($pp['bill_date']) ? (string)$pp['bill_date'] : substr((string)$pp['paid_at'],0,10);
                    $ym0 = substr($d,0,7);
                    if ($ym0 === '') continue;
                    $cnt = max(1,min(11,(int)($pp['gold_month_count'] ?? 1)));
                    $cnt = max(1,min(11,$cnt));
                    $cursor = DateTime::createFromFormat('!Y-m-d',$ym0.'-01');
                    if (!$cursor) continue;
                    $guard = 0;
                    while ($guard < 240) {
                        $ym = $cursor->format('Y-m');
                        if (!isset($monthSet[$ym])) break;
                        $cursor->modify('+1 month'); $guard++;
                    }
                    for ($i=0; $i<$cnt && $guard<240; $i++) {
                        while (isset($monthSet[$cursor->format('Y-m')])) {
                            $cursor->modify('+1 month'); $guard++;
                            if ($guard>=240) break;
                        }
                        if ($guard>=240) break;
                        $monthSet[$cursor->format('Y-m')] = true;
                        $cursor->modify('+1 month'); $guard++;
                    }
                }
            } catch(Throwable $e) {}

            $slotCount = count($monthSet);
            $completedCycleCount = intdiv($slotCount, 11);
            $targetGoldExists = ($slotCount > 0);
        } catch(Throwable $e) {}
    }

    // A return can only be recorded against a completed 11-month cycle.
    if ($cycleNumber > 0 && $completedCycleCount > 0 && $cycleNumber <= $completedCycleCount) {
        $cycleValid = true;
    } else {
        $cycleValid = false;
    }

    if ($customerId <= 0 || $returnBranchId <= 0 || !$customerExists || !$branchExists || !$targetGoldExists || !$cycleValid) {
        $returnErr = 'Invalid customer, branch or cycle.';
    } elseif (!$canUseBranch) {
        $returnErr = 'You do not have permission for this branch.';
    } elseif ($returnAmount <= 0) {
        $returnErr = 'Return amount must be greater than zero.';
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $returnDate)) {
        $returnErr = 'Invalid return date.';
    } else {
        try {
            $check = $pdo->prepare("SELECT id, confirmed_at FROM gold_monthly_return_payments WHERE ".($returnCardId>0?"card_id=?":"customer_id=? AND branch_id=?")." AND cycle_number=? LIMIT 1");
            $check->execute($returnCardId>0 ? [$returnCardId,$cycleNumber] : [$customerId,$returnBranchId,$cycleNumber]);
            $existingReturn = $check->fetch(PDO::FETCH_ASSOC);
            if ($existingReturn && !empty($existingReturn['confirmed_at'])) {
                $returnErr = 'Return payment is already marked as paid for this cycle.';
            } else {
                $proofPath = null;
                if (!empty($_FILES['return_proof']['name']) && ($_FILES['return_proof']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    if ((int)$_FILES['return_proof']['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Return payment proof upload failed.');
                    if ((int)$_FILES['return_proof']['size'] > 5 * 1024 * 1024) throw new RuntimeException('Return payment proof must be 5 MB or less.');
                    $allowedExt = ['jpg','jpeg','png','webp','pdf'];
                    $ext = strtolower(pathinfo((string)$_FILES['return_proof']['name'], PATHINFO_EXTENSION));
                    if (!in_array($ext, $allowedExt, true)) throw new RuntimeException('Proof must be JPG, PNG, WEBP or PDF.');
                    $dir = __DIR__ . '/uploads/gold_monthly_returns';
                    if (!is_dir($dir)) @mkdir($dir, 0755, true);
                    if (!is_dir($dir) || !is_writable($dir)) throw new RuntimeException('Return proof folder is not writable.');
                    $safe = 'gold_return_' . date('YmdHis') . '_' . bin2hex(random_bytes(5)) . '.' . $ext;
                    if (!move_uploaded_file($_FILES['return_proof']['tmp_name'], $dir . '/' . $safe)) throw new RuntimeException('Could not save return payment proof.');
                    $proofPath = 'uploads/gold_monthly_returns/' . $safe;
                }
                $uid = (int)($_SESSION['user_id'] ?? $_SESSION['admin_id'] ?? 0);
                if ($existingReturn) {
                    $upd = $pdo->prepare("UPDATE gold_monthly_return_payments SET customer_paid_amount=?, additional_return_months=?, amount=?, return_date=?, payment_mode=?, transaction_id=?, proof_file=?, notes=?, created_by=?, confirmed_at=NOW() WHERE id=?");
                    $upd->execute([$postedCustomerPaid,$additionalReturnMonths,$returnAmount,$returnDate,$paymentMode,$transactionId ?: null,$proofPath,$notes ?: null,$uid ?: null,(int)$existingReturn['id']]);
                } else {
                    $ins = $pdo->prepare("INSERT INTO gold_monthly_return_payments (customer_id,branch_id,card_id,cycle_number,customer_paid_amount,additional_return_months,amount,return_date,payment_mode,transaction_id,proof_file,notes,created_by,confirmed_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())");
                    $ins->execute([$customerId,$returnBranchId,$returnCardId>0?$returnCardId:null,$cycleNumber,$postedCustomerPaid,$additionalReturnMonths,$returnAmount,$returnDate,$paymentMode,$transactionId ?: null,$proofPath,$notes ?: null,$uid ?: null]);
                }
                $returnMsg = 'Return payment marked as PAID successfully.';
            }
        } catch(Throwable $e) {
            $returnErr = $e->getMessage() ?: 'Unable to save return payment.';
        }
    }
}
// Repair any older Gold Monthly bills that were stored as one row (e.g. ₹10,000)
// so the tracker always shows one ₹5,000 slot per renewal month.
reconcile_all_gold_monthly_allocations($pdo);


$branches = $pdo->query("SELECT id,branch_name,branch_code FROM branches WHERE active=1 ORDER BY branch_name")->fetchAll();
$selectedBranch = $isAdmin ? (int)($_GET['branch_id'] ?? 0) : 0;
$customerSearch = trim((string)($_GET['q'] ?? ''));
$statusFilter = strtolower(trim((string)($_GET['status'] ?? 'all')));
if (!in_array($statusFilter, ['all','active','completed'], true)) $statusFilter = 'all';

// Selected-customer Gold Monthly tracker removal. This only hides the selected
// customer's existing Gold Monthly history from this tracker. Customer master,
// normal bills, payment records, OCR/UTR, wallet and commission data are untouched.
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS gold_monthly_tracking_resets (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        customer_id INT NOT NULL,
        branch_id INT NOT NULL,
        reset_at DATETIME NOT NULL,
        reset_by INT NULL,
        UNIQUE KEY uq_customer_branch (customer_id, branch_id),
        KEY idx_reset_branch (branch_id),
        KEY idx_reset_customer (customer_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch(Throwable $e) {}

// Monthly Gold Card payments are read from the existing payment records.
// No OCR/payment validation logic is changed by this page.
$where = ["LOWER(TRIM(COALESCE(s.scheme_name,''))) LIKE '%monthly gold card%'", "COALESCE(p.payment_status, CASE WHEN p.method='Cash' THEN 'pending' ELSE 'approved' END)='approved'"];
$params = [];
if ($isAdmin) {
    if ($selectedBranch > 0) { $where[] = 'p.branch_id=?'; $params[] = $selectedBranch; }
} elseif (($isBranchHead || $isDirector) && $assignedIds) {
    $marks = implode(',', array_fill(0, count($assignedIds), '?'));
    $where[] = "p.branch_id IN ($marks)";
    foreach ($assignedIds as $id) $params[] = $id;
} else {
    $where[] = 'p.branch_id=?'; $params[] = $branchId;
}

$sql = "SELECT p.id,p.customer_id,p.branch_id,p.amount,p.bill_date,p.paid_at,COALESCE(p.gold_month_count,1) AS gold_month_count,COALESCE(p.gold_monthly_installment,5000) AS gold_monthly_installment,
               p.gold_card_id,COALESCE(gc.card_number,'') AS card_number,
               c.customer_name,c.customer_code,c.phone,
               b.branch_name,b.branch_code,s.scheme_name
        FROM payments p
        INNER JOIN customers c ON c.id=p.customer_id
        INNER JOIN schemes s ON s.id=p.scheme_id
        LEFT JOIN branches b ON b.id=p.branch_id
        LEFT JOIN gold_monthly_cards gc ON gc.id=p.gold_card_id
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
    $allocSql="SELECT g.payment_id,g.customer_id,g.branch_id,g.amount,g.month_start,g.card_id,COALESCE(gc.card_number,'') AS card_number,c.customer_name,c.customer_code,c.phone,b.branch_name,b.branch_code,s.scheme_name,p.amount AS payment_amount,COALESCE(p.gold_month_count,1) AS gold_month_count, COALESCE(p.gold_monthly_installment,5000) AS gold_monthly_installment FROM gold_monthly_payment_months g INNER JOIN payments p ON p.id=g.payment_id LEFT JOIN gold_monthly_cards gc ON gc.id=g.card_id INNER JOIN customers c ON c.id=g.customer_id INNER JOIN schemes s ON s.id=g.scheme_id LEFT JOIN branches b ON b.id=g.branch_id WHERE ".implode(' AND ',$aw)." ORDER BY c.customer_name,g.month_start,g.id";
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
    if($customerSearch!==''){ $ew[]='(c.customer_name LIKE ? OR c.customer_code LIKE ? OR c.phone LIKE ?)'; $like='%'.$customerSearch.'%'; array_push($ep,$like,$like,$like); }
    $eq="SELECT g.id AS excel_id,g.customer_id,g.branch_id,g.amount,g.month_start,g.source_date,g.months_count,c.customer_name,c.customer_code,c.phone,b.branch_name,b.branch_code,s.scheme_name FROM gold_monthly_excel_imports g INNER JOIN customers c ON c.id=g.customer_id INNER JOIN schemes s ON s.id=g.scheme_id LEFT JOIN branches b ON b.id=g.branch_id WHERE ".($ew?implode(' AND ',$ew):'1=1')." ORDER BY c.customer_name,g.month_start,g.id";
    $es=$pdo->prepare($eq);$es->execute($ep);$excelGoldRows=$es->fetchAll();
 } catch(Throwable $e) { $excelGoldRows=[]; }

// Remove only the customers explicitly selected in the tracker.
if ($isAdmin && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['remove_selected_gold_monthly'])) {
    $selected = $_POST['selected_customers'] ?? [];
    if (!is_array($selected)) $selected = [$selected];
    $allowed = [];
    foreach ($payments as $rp) {
        $allowed[(int)$rp['customer_id'].':'.(int)$rp['branch_id']] = [(int)$rp['customer_id'], (int)$rp['branch_id']];
    }
    foreach ($excelGoldRows as $rx) {
        $allowed[(int)$rx['customer_id'].':'.(int)$rx['branch_id']] = [(int)$rx['customer_id'], (int)$rx['branch_id']];
    }
    $count = 0;
    try {
        $insReset = $pdo->prepare("INSERT INTO gold_monthly_tracking_resets (customer_id,branch_id,reset_at,reset_by) VALUES (?,?,NOW(),?) ON DUPLICATE KEY UPDATE reset_at=VALUES(reset_at), reset_by=VALUES(reset_by)");
        foreach ($selected as $key) {
            $key = trim((string)$key);
            if (!isset($allowed[$key])) continue;
            $pair = $allowed[$key];
            $insReset->execute([$pair[0], $pair[1], (int)($_SESSION['user_id'] ?? $_SESSION['admin_id'] ?? $_SESSION['uid'] ?? 0)]);
            $count++;
        }
    } catch(Throwable $e) {}
    $qs = $_GET;
    $qs['removed'] = $count;
    $target = 'gold_monthly_tracking.php' . ($qs ? '?' . http_build_query($qs) : '');
    header('Location: '.$target);
    exit;
}

// Hide only history that existed before each customer's reset timestamp.
// New Gold Monthly payment after reset will automatically appear again.
$resetMap = [];
try {
    $rs = $pdo->query("SELECT customer_id,branch_id,reset_at FROM gold_monthly_tracking_resets");
    foreach ($rs->fetchAll() as $rr) $resetMap[(int)$rr['customer_id'].':'.(int)$rr['branch_id']] = strtotime($rr['reset_at']);
} catch(Throwable $e) {}
if ($resetMap) {
    $payments = array_values(array_filter($payments, function($rp) use ($resetMap) {
        $key=(int)$rp['customer_id'].':'.(int)$rp['branch_id'];
        if (!isset($resetMap[$key])) return true;
        $stamp = !empty($rp['paid_at']) ? strtotime($rp['paid_at']) : (!empty($rp['bill_date']) ? strtotime($rp['bill_date'].' 23:59:59') : 0);
        return $stamp > $resetMap[$key];
    }));
    $excelGoldRows = array_values(array_filter($excelGoldRows, function($rx) use ($resetMap) {
        $key=(int)$rx['customer_id'].':'.(int)$rx['branch_id'];
        if (!isset($resetMap[$key])) return true;
        $stamp = !empty($rx['created_at']) ? strtotime($rx['created_at']) : (!empty($rx['source_date']) ? strtotime($rx['source_date'].' 23:59:59') : 0);
        return $stamp > $resetMap[$key];
    }));
}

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
    $key = (int)$a['customer_id'] . ':' . (int)$a['branch_id'] . ':' . (int)($a['card_id'] ?? 0);
    $allocationMap[$key][] = $a;
}
foreach ($payments as $p) {
    // Keep customer tracking branch-specific so one branch's monthly data never merges into another branch.
    $key = (int)$p['customer_id'] . ':' . (int)$p['branch_id'] . ':' . (int)($p['gold_card_id'] ?? 0);
    if (!isset($groups[$key])) {
        $groups[$key] = [
            'customer_id'=>(int)$p['customer_id'],
            'customer_name'=>$p['customer_name'],
            'customer_code'=>$p['customer_code'] ?: customer_display_code((int)$p['customer_id']),
            'phone'=>$p['phone'],
            'branch_id'=>(int)$p['branch_id'],
            'branch_name'=>$p['branch_name'] ?: 'Unknown Branch',
            'branch_code'=>$p['branch_code'] ?: '',
            'card_id'=>(int)($p['gold_card_id'] ?? 0),
            'card_number'=>(string)($p['card_number'] ?? ''),
            'card_monthly_amount'=>(float)($p['gold_monthly_installment'] ?? 0),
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
    $key = (int)$a['customer_id'] . ':' . (int)$a['branch_id'] . ':' . (int)($a['card_id'] ?? 0);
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
    $allocatedPaymentIds[(int)$a['payment_id'] . ':' . (int)($a['card_id'] ?? 0)] = true;
}
foreach ($payments as $p) {
    $pid = (int)$p['id'];
    $paymentAllocationKey = $pid . ':' . (int)($p['gold_card_id'] ?? 0);
    if (isset($allocatedPaymentIds[$paymentAllocationKey])) continue;
    $key = (int)$p['customer_id'] . ':' . (int)$p['branch_id'] . ':' . (int)($p['gold_card_id'] ?? 0);
    if (!isset($groups[$key])) continue;
    $count = max(1, min(11, (int)($p['gold_month_count'] ?? 0)));
    if ($count <= 1) {
        $derived = gold_month_count_from_amount((float)$p['amount']);
        if ($derived > 0) $count = $derived;
    }
    $count = max(1, min(11, $count));
    $cursor = new DateTime(substr($groups[$key]['start_month'], 0, 7) . '-01');
    $guard = 0;
    $amountPerMonth = valid_gold_monthly_installment((float)($p['gold_monthly_installment'] ?? 0)) ? (float)$p['gold_monthly_installment'] : GOLD_MONTHLY_INSTALLMENT;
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
    $key = (int)$x['customer_id'] . ':' . (int)$x['branch_id'] . ':0';
    if (!isset($groups[$key])) {
        $groups[$key] = [
            'customer_id'=>(int)$x['customer_id'],
            'customer_name'=>$x['customer_name'],
            'customer_code'=>$x['customer_code'] ?: customer_display_code((int)$x['customer_id']),
            'phone'=>$x['phone'],
            'branch_id'=>(int)$x['branch_id'],
            'branch_name'=>$x['branch_name'] ?: 'Unknown Branch',
            'branch_code'=>$x['branch_code'] ?: '',
            'card_id'=>0,
            'card_number'=>'',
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

$returnPayments = [];
try {
    $rr = $pdo->query("SELECT id,customer_id,branch_id,card_id,cycle_number,customer_paid_amount,additional_return_months,amount,return_date,payment_mode,transaction_id,proof_file,notes,confirmed_at FROM gold_monthly_return_payments WHERE confirmed_at IS NOT NULL ORDER BY return_date DESC,id DESC");
    foreach ($rr->fetchAll() as $rp) {
        $returnPayments[(int)$rp['customer_id'].':'.(int)$rp['branch_id'].':'.(int)($rp['card_id'] ?? 0).':'.(int)$rp['cycle_number']] = $rp;
    }
} catch(Throwable $e) {}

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
    // Amount actually paid for the selected/completed cycle only.
    // Do not use $g['total_paid'] here because that can include older renewal cycles.
    $cyclePaidAmount = 0.0;
    foreach ($cycle['months'] as $cycleMonthAmount) {
        $cyclePaidAmount += (float)$cycleMonthAmount;
    }
    $rows[] = $g + [
        'cycle_start'=>$cycleStart,
        'cycle_number'=>$currentCycleIndex + 1,
        'cycle_paid_amount'=>$cyclePaidAmount,
        'previous_cycles'=>$currentCycleIndex,
        'completed_cycles'=>$completedCycles,
        'paid_count'=>$paidCount,
        'pending_count'=>$elapsedPending,
        'completed'=>$completed,
        'slots'=>$slots,
        'current_index'=>month_diff($cycleStart, $currentMonth),
        'return_payment'=>$returnPayments[(int)$g['customer_id'].':'.(int)$g['branch_id'].':'.(int)($g['card_id'] ?? 0).':'.($currentCycleIndex+1)] ?? null,
    ];
}
if ($statusFilter === 'active') {
    $rows = array_values(array_filter($rows, fn($r) => !$r['completed']));
} elseif ($statusFilter === 'completed') {
    $rows = array_values(array_filter($rows, fn($r) => $r['completed']));
}
usort($rows, fn($a,$b)=>strtolower($a['customer_name']) <=> strtolower($b['customer_name']));

$totalCustomers=count($rows); $completedCount=0; $pendingCount=0; $activeCount=0; $totalCollection=0.0; $returnPendingCount=0; $returnPaidCount=0; $returnTotal=0.0;
foreach($rows as $r){$completedCount += $r['completed']?1:0; $pendingCount += $r['pending_count']; $activeCount += $r['completed']?0:1; $totalCollection += $r['total_paid']; if($r['completed']){if(!empty($r['return_payment'])){$returnPaidCount++;$returnTotal+=(float)$r['return_payment']['amount'];}else{$returnPendingCount++;}}}
$title='Gold Monthly Card Tracking';
require 'header.php';
?>
<style>
.gm-hero{background:linear-gradient(120deg,#0b3a87,#1768cf,#6a28d9);color:#fff;border-radius:16px;padding:22px;margin-bottom:16px}.gm-hero h1{margin:0 0 5px;font-size:25px}.gm-hero p{margin:0;opacity:.9}.gm-filter{display:flex;gap:10px;align-items:end;flex-wrap:wrap}.gm-filter label{min-width:260px}.gm-filter select{width:100%}.gm-filter input{width:100%;padding:10px 12px;border:1px solid #cbd5e1;border-radius:8px;background:#fff}.gm-search{min-width:320px}.gm-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:16px 0}.gm-stat{background:#fff;border:1px solid #dce7f6;border-radius:14px;padding:16px}.gm-stat small{display:block;color:#6b7b92}.gm-stat strong{font-size:24px;display:block;margin-top:5px}.gm-table{overflow:auto}.gm-table table{min-width:1150px}.gm-months{display:flex;gap:5px;flex-wrap:wrap}.gm-month{min-width:72px;border-radius:9px;padding:7px 6px;text-align:center;font-size:11px;font-weight:700;border:1px solid #dbe4ef;background:#f8fafc}.gm-month.paid{background:#dcfce7;border-color:#86efac;color:#166534}.gm-month.pending{background:#fee2e2;border-color:#fca5a5;color:#991b1b}.gm-month.future{background:#f1f5f9;color:#94a3b8}.gm-badge{display:inline-block;padding:5px 9px;border-radius:999px;font-size:11px;font-weight:800}.gm-badge.done{background:#dcfce7;color:#166534}.gm-badge.active{background:#dbeafe;color:#1d4ed8}.gm-badge.pending{background:#fee2e2;color:#991b1b}.gm-detail{margin-top:7px;color:#64748b;font-size:11px}.gm-progress{height:7px;background:#e5e7eb;border-radius:999px;overflow:hidden;margin-top:7px}.gm-progress span{display:block;height:100%;background:#16a34a}.gm-note{color:#64748b;font-size:12px;margin-top:10px}@media(max-width:800px){.gm-stats{grid-template-columns:repeat(2,minmax(0,1fr))}}
</style>
<div class="gm-hero"><h1>Gold Monthly Card – 11 Month Tracking</h1><p>Branch-wise monthly payment tracking. Main Admin can view all branches; branch users can view only their permitted branch data.</p></div>
<section class="card">
  <form class="gm-filter" method="get">
    <label class="gm-search"><b>Customer Search</b><input type="search" name="q" value="<?=e($customerSearch)?>" placeholder="Search customer name, customer code or mobile..."></label>
    <label><b>Status</b><select name="status"><option value="all" <?=($statusFilter==='all')?'selected':''?>>All</option><option value="active" <?=($statusFilter==='active')?'selected':''?>>Active</option><option value="completed" <?=($statusFilter==='completed')?'selected':''?>>Completed</option></select></label>
    <?php if($isAdmin): ?><label><b>Branch</b><select name="branch_id"><option value="0">All Active Branches – Total Data</option><?php foreach($branches as $b): ?><option value="<?=$b['id']?>" <?=($selectedBranch===(int)$b['id'])?'selected':''?>><?=e($b['branch_name'].' ('.$b['branch_code'].')')?></option><?php endforeach; ?></select></label><button type="submit">View</button><a href="gold_monthly_tracking.php" style="padding:10px 14px;border-radius:8px;background:#eef2ff;color:#1e3a8a;text-decoration:none;font-weight:700">Clear</a><a href="gold_monthly_import.php" style="padding:10px 14px;border-radius:8px;background:#16a34a;color:#fff;text-decoration:none;font-weight:800">📥 Excel Import</a><?php else: ?><div><b>Branch:</b> <?=e($_SESSION['branch_name']??'Assigned Branch')?></div><?php endif; ?><a href="gold_monthly_return_report.php" style="padding:10px 14px;border-radius:8px;background:#0f766e;color:#fff;text-decoration:none;font-weight:800">📊 Completed Return Excel</a>
  </form>
  <div class="gm-note">Each Gold Monthly Card starts its own 11-month calendar. ₹5,000 completes one month; ₹10,000 completes the next two unpaid months; ₹15,000 completes the next three. Every distinct paid calendar month is counted once per card. A card becomes <b style="color:#15803d">GREEN / COMPLETED</b> after all 11 months of the current cycle are paid. A later payment starts the next renewal cycle automatically.</div>
</section>
<?php if($returnMsg): ?><div style="background:#dcfce7;color:#166534;padding:10px 14px;border-radius:10px;margin:10px 0;font-weight:700"><?=e($returnMsg)?></div><?php endif; ?><?php if($returnErr): ?><div style="background:#fee2e2;color:#991b1b;padding:10px 14px;border-radius:10px;margin:10px 0;font-weight:700"><?=e($returnErr)?></div><?php endif; ?>
<div class="gm-stats">
  <div class="gm-stat"><small>Total Gold Cards</small><strong><?=$totalCustomers?></strong></div>
  <div class="gm-stat"><small>11 Month Completed</small><strong style="color:#15803d"><?=$completedCount?></strong></div>
  <div class="gm-stat"><small>Active / Pending Customers</small><strong style="color:#b45309"><?=$activeCount?></strong></div><div class="gm-stat"><small>Return Pending</small><strong style="color:#b45309"><?=$returnPendingCount?></strong></div><div class="gm-stat"><small>Return Paid</small><strong style="color:#15803d"><?=$returnPaidCount?></strong></div><div class="gm-stat"><small>Returned Amount</small><strong><?=money($returnTotal)?></strong></div>
  <div class="gm-stat" style="display:none"><small>Pending</small><strong><?=$pendingCount?></strong></div>
  <div class="gm-stat"><small>Total Gold Card Collection</small><strong><?=money($totalCollection)?></strong></div>
</div>
<?php if(isset($_GET['removed'])): ?><div style="background:#dcfce7;color:#166534;padding:10px 14px;border-radius:10px;margin:10px 0;font-weight:700">✓ <?=max(0,(int)$_GET['removed'])?> selected customer(s) removed from the Gold Monthly tracker. Customer master and payment records were not deleted.</div><?php endif; ?>
<section class="card">
  <h2>Customer-wise 11 Month Status</h2>
  <?php if($isAdmin && $rows): ?><form method="post" onsubmit="return confirmSelectedGoldCustomers();"><div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:12px"><button type="button" onclick="toggleGoldCustomers(this)" style="padding:9px 12px;border:1px solid #cbd5e1;border-radius:8px;background:#f8fafc;font-weight:700;cursor:pointer">☑ Select All</button><button type="submit" name="remove_selected_gold_monthly" value="1" style="padding:9px 14px;border:0;border-radius:8px;background:#dc2626;color:#fff;font-weight:800;cursor:pointer">🗑️ Remove Selected Customers</button><span style="font-size:12px;color:#64748b">Select one or more customers to remove only their Gold Monthly tracker history.</span></div><?php endif; ?>
  <div class="gm-table"><table><thead><tr><?php if($isAdmin): ?><th style="width:44px">Select</th><?php endif; ?><th>Customer</th><th>Gold Card No.</th><?php if($isAdmin): ?><th>Branch</th><?php endif; ?><th>Payment Total</th><th>Start Month</th><th>Paid</th><th>Pending</th><th>Status</th><th>11 Month Calendar</th></tr></thead><tbody>
  <?php if(!$rows): ?><tr><td colspan="<?=($isAdmin?10:8)?>">No Monthly Gold Card payments found for this branch/filter.</td></tr><?php endif; ?>
  <?php foreach($rows as $r): ?>
  <tr>
    <?php if($isAdmin): ?><td style="text-align:center"><input type="checkbox" class="gold-customer-check" name="selected_customers[]" value="<?=e((string)(explode(':',(string)$r['customer_id'])[0]))?>:<?=e((string)$r['branch_id'])?>" data-return-customer-id="<?= (int)$r['customer_id'] ?>" data-return-branch-id="<?= (int)$r['branch_id'] ?>" data-return-card-id="<?= (int)($r['card_id'] ?? 0) ?>" data-return-cycle-number="<?= (int)$r['cycle_number'] ?>" data-return-customer-name="<?=e($r['customer_name'])?>" data-return-paid-amount="<?=number_format((float)($r['cycle_paid_amount'] ?? $r['total_paid']),2,'.','')?>" data-monthly-amount="<?=number_format((float)(($r['paid_count']??0)>0 ? (($r['cycle_paid_amount']??0)/($r['paid_count']??1)) : 0),2,'.','')?>" style="width:18px;height:18px"></td><?php endif; ?>
    <td><b><?=e($r['customer_name'])?></b><div class="gm-detail"><?=e($r['customer_code'])?><?= $r['phone']?' • '.e($r['phone']):'' ?></div><div class="gm-detail"><b>Cycle <?=$r['cycle_number']?></b> • Start <?=e(month_label($r['cycle_start']))?><?php if($r['previous_cycles']>0): ?> • <?=$r['previous_cycles']?> previous cycle(s) completed<?php endif; ?></div><div class="gm-progress"><span style="width:<?=min(100,round($r['paid_count']/11*100))?>%"></span></div></td>
    <td><b style="color:#1d4ed8"><?=e($r['card_number'] ?: ('GMC/'.$r['branch_code'].'/Legacy'))?></b><div class="gm-detail">₹<?=number_format((float)($r['card_monthly_amount'] ?? 0),0)?> / month</div></td>
    <?php if($isAdmin): ?><td><?=e($r['branch_name'])?> <small>(<?=e($r['branch_code'])?>)</small></td><?php endif; ?>
    <td><b><?=money($r['total_paid'])?></b></td><td><?=e(month_label($r['cycle_start']))?></td><td><b><?=$r['paid_count']?> / 11</b></td><td><?=($r['pending_count']>0?'<b style="color:#b91c1c">'.$r['pending_count'].'</b>':'0')?></td>
    <td><?php if($r['completed']): ?><span class="gm-badge done">🟢 11 MONTHS COMPLETED</span><?php if($r['previous_cycles']>0): ?><div class="gm-detail">Renewal cycle in progress</div><?php endif; ?><?php if(!empty($r['return_payment'])): ?><div class="gm-return"><span class="gm-return-paid">🟢 RETURN PAID</span><div class="gm-detail"><?=money($r['return_payment']['amount'])?> • <?=e($r['return_payment']['return_date'])?> • <?=e($r['return_payment']['payment_mode'])?><?php if($r['return_payment']['transaction_id']): ?> • <?=e($r['return_payment']['transaction_id'])?><?php endif; ?></div></div><?php else: ?><div class="gm-return"><span class="gm-return-pending">🟠 RETURN PENDING</span><div style="margin-top:5px"><button type="button" class="gm-return-btn"
              data-customer-id="<?= (int)$r['customer_id'] ?>"
              data-branch-id="<?= (int)$r['branch_id'] ?>"
              data-card-id="<?= (int)($r['card_id'] ?? 0) ?>"
              data-cycle-number="<?= (int)$r['cycle_number'] ?>"
              data-customer-name="<?=e($r['customer_name'])?>"
              data-paid-amount="<?=number_format((float)($r['cycle_paid_amount'] ?? $r['total_paid']),2,'.','')?>"
              data-cycle-paid="<?=number_format((float)($r['cycle_paid_amount'] ?? $r['total_paid']),2,'.','')?>" data-monthly-amount="<?=number_format((float)(($r['paid_count']??0)>0 ? (($r['cycle_paid_amount']??0)/($r['paid_count']??1)) : 0),2,'.','')?>"
              onclick="openGoldReturn(this)">Mark Return Paid</button></div></div><?php endif; ?><?php elseif($r['pending_count']>0): ?><span class="gm-badge pending">PENDING <?=$r['pending_count']?> MONTH(S)</span><?php else: ?><span class="gm-badge active">ACTIVE</span><?php endif; ?></td>
    <td><div class="gm-months"><?php foreach($r['slots'] as $slot): ?><div class="gm-month <?= $slot['paid']?'paid':($slot['future']?'future':'pending') ?>"><div><?=e($slot['label'])?></div><div><?= $slot['paid']?'✓ Paid':($slot['future']?'Future':'✕ Pending') ?></div><?php if($slot['paid']): ?><div><?=money($slot['amount'])?></div><?php endif; ?></div><?php endforeach; ?></div></td>
  </tr>
  <?php endforeach; ?></tbody></table></div>
  <?php if($isAdmin && $rows): ?></form><?php endif; ?>
</section>
<script>
function toggleGoldCustomers(btn){
  const boxes=[...document.querySelectorAll('.gold-customer-check')];
  const selectAll=boxes.length && boxes.every(b=>b.checked);
  boxes.forEach(b=>b.checked=!selectAll);
  btn.textContent=selectAll?'☑ Select All':'☐ Clear Selection';
}
function confirmSelectedGoldCustomers(){
  const n=document.querySelectorAll('.gold-customer-check:checked').length;
  if(!n){ alert('Please select at least one customer.'); return false; }
  return confirm('Remove '+n+' selected customer(s) from the Gold Monthly tracker? Customer master and payment records will NOT be deleted.');
}
</script>
<div class="gm-return-modal" id="goldReturnModal" onclick="if(event.target===this) closeGoldReturn()">
  <div class="gm-return-box">
    <h3>Mark Gold Monthly Return as Paid</h3>
    <div id="goldReturnCustomer" style="font-weight:700;color:#1e3a8a;margin-bottom:12px"></div>
    <form method="post" enctype="multipart/form-data" id="goldReturnForm">
      <input type="hidden" name="save_gold_return" value="1">
      <input type="hidden" name="return_target" id="gr_return_target" value="">
      <input type="hidden" name="customer_id" id="gr_customer_id">
      <input type="hidden" name="branch_id" id="gr_branch_id">
      <input type="hidden" name="card_id" id="gr_card_id">
      <input type="hidden" name="cycle_number" id="gr_cycle_number">
      <input type="hidden" name="customer_paid_amount" id="gr_customer_paid_hidden" value="0">
      <input type="hidden" name="cycle_paid_amount" id="gr_cycle_paid_hidden" value="0">
      <div class="gm-return-grid">
        <label>Customer Paid Amount<input type="number" id="gr_customer_paid" value="0" readonly style="background:#f1f5f9;color:#475569"></label><label>Monthly Scheme Amount<input type="number" id="gr_monthly_amount" value="0" readonly style="background:#f1f5f9;color:#475569"></label>
        <label>Additional Return Months<input type="number" name="additional_return_months" id="gr_extra_months" min="0" step="1" value="3" oninput="updateGoldReturnAmount()"><small style="display:block;color:#64748b;margin-top:4px">Extra return is calculated using this customer's actual monthly scheme amount.</small></label>
        <label>Return Amount (Company Payout)<input type="number" name="return_amount" id="gr_return_amount" min="0.01" step="0.01" value="0" required><small style="display:block;color:#64748b;margin-top:4px">This can be higher than the customer paid amount.</small></label>
        <label>Return Date<input type="date" name="return_date" value="<?=e(date('Y-m-d'))?>" required></label>
        <label>Payment Mode<select name="payment_mode"><option>Bank</option><option>UPI</option><option>Cash</option><option>Other</option></select></label>
        <label>Transaction ID / UTR<input type="text" name="transaction_id" maxlength="190" placeholder="Optional"></label>
        <label class="gm-return-full">Payment Proof <input type="file" name="return_proof" accept=".jpg,.jpeg,.png,.webp,.pdf"><small style="display:block;color:#64748b;margin-top:4px">JPG, PNG, WEBP or PDF • Max 5 MB</small></label>
        <label class="gm-return-full">Notes<textarea name="notes" placeholder="Optional return payment notes"></textarea></label>
      </div>
      <div class="gm-return-actions"><button type="button" class="gm-return-cancel" onclick="closeGoldReturn()">Cancel</button><button type="submit" class="gm-return-btn">Save Return Payment</button></div>
    </form>
  </div>
</div>
<script>
function setGoldReturnCustomer(customerId,branchId,cardId,cycleNo,name,paidAmount,monthlyAmount){
 const paid=parseFloat(String(paidAmount??0).replace(/,/g,''))||0;
 const monthly=parseFloat(String(monthlyAmount??0).replace(/,/g,''))||((paid>0)?(paid/11):0);
 window.__goldReturnMonthlyAmount=monthly;
 document.getElementById('gr_monthly_amount').value=monthly.toFixed(2);
 document.getElementById('gr_customer_id').value=String(customerId||'');
 document.getElementById('gr_branch_id').value=String(branchId||'');
 document.getElementById('gr_card_id').value=String(cardId||'');
 document.getElementById('gr_cycle_number').value=String(cycleNo||1);
 document.getElementById('gr_return_target').value=String(customerId||'')+'|'+String(branchId||'')+'|'+String(cycleNo||1)+'|'+String(cardId||'');
 document.getElementById('gr_customer_paid').value=paid.toFixed(2);
 document.getElementById('gr_customer_paid_hidden').value=paid.toFixed(2);
 document.getElementById('gr_cycle_paid_hidden').value=paid.toFixed(2);
 document.getElementById('gr_extra_months').value='3';
 document.getElementById('goldReturnCustomer').textContent=(name||'')+' • Cycle '+(cycleNo||1)+' • Customer Paid '+paid.toFixed(2);
 updateGoldReturnAmount();
}
function updateGoldReturnAmount(){
 const paid=parseFloat(document.getElementById('gr_customer_paid').value)||0;
 const extraMonths=Math.max(0,parseInt(document.getElementById('gr_extra_months').value,10)||0);
 const monthly=parseFloat(document.getElementById('gr_customer_paid')?.dataset?.monthlyAmount||window.__goldReturnMonthlyAmount||'0')||0;
 const total=paid+(extraMonths*monthly);
 document.getElementById('gr_return_amount').value=total.toFixed(2);
}
function openGoldReturn(button){
 const customerId=button?.getAttribute('data-customer-id')||'';
 const branchId=button?.getAttribute('data-branch-id')||'';
 const cardId=button?.getAttribute('data-card-id')||'';
 const cycleNo=button?.getAttribute('data-cycle-number')||'1';
 const name=button?.getAttribute('data-customer-name')||'';
 const rawPaid=button?.getAttribute('data-cycle-paid') || button?.getAttribute('data-paid-amount') || '0';
 setGoldReturnCustomer(customerId,branchId,cardId,cycleNo,name,rawPaid,button?.getAttribute('data-monthly-amount')||'0');
 document.getElementById('goldReturnModal').style.display='flex';
}
// Selecting exactly one customer also loads that customer's completed-cycle amount
// into the Return form. This makes the form reliable even if the Return button was
// clicked before the browser finished updating the page.
document.querySelectorAll('.gold-customer-check').forEach(function(box){
 box.addEventListener('change',function(){
   const checked=[...document.querySelectorAll('.gold-customer-check:checked')];
   if(checked.length===1){
     const b=checked[0];
     const paid=b.getAttribute('data-return-paid-amount')||'0';
     const id=b.getAttribute('data-return-customer-id')||'';
     const branch=b.getAttribute('data-return-branch-id')||'';
     const card=b.getAttribute('data-return-card-id')||'';
     const cycle=b.getAttribute('data-return-cycle-number')||'1';
     const name=b.getAttribute('data-return-customer-name')||'';
     setGoldReturnCustomer(id,branch,card,cycle,name,paid,b.getAttribute('data-monthly-amount')||'0');
   }
 });
});

document.getElementById('goldReturnForm').addEventListener('submit',function(){
 const target=document.getElementById('gr_return_target').value.split('|');
 if(target.length>=3){
   document.getElementById('gr_customer_id').value=target[0]||'';
   document.getElementById('gr_branch_id').value=target[1]||'';
   document.getElementById('gr_card_id').value=target[3]||'';
   document.getElementById('gr_cycle_number').value=target[2]||'1';
   document.getElementById('gr_customer_paid_hidden').value=document.getElementById('gr_customer_paid').value||'0';
   document.getElementById('gr_cycle_paid_hidden').value=document.getElementById('gr_customer_paid').value||'0';
 }
});
function closeGoldReturn(){document.getElementById('goldReturnModal').style.display='none';}
</script>
<?php require 'footer.php'; ?>
