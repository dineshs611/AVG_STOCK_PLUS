<?php
// Save diagnostic: never leave the browser on a blank page after a PHP fatal error.
register_shutdown_function(function () {
    $e = error_get_last();
    if (!$e || !in_array((int)$e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) return;
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return;
    if (!headers_sent()) http_response_code(500);
    echo '<!doctype html><html><head><meta charset="utf-8"><title>Payment Save Error</title><style>body{font-family:Arial;background:#f4f8ff;padding:30px}.box{max-width:850px;margin:50px auto;background:#fff;padding:30px;border-radius:16px;box-shadow:0 10px 30px #0001}h2{color:#b91c1c}.err{background:#fff1f2;padding:15px;border-radius:8px;white-space:pre-wrap}</style></head><body><div class="box"><h2>Payment could not be saved</h2><div class="err"><b>Error:</b> '.htmlspecialchars((string)$e['message'],ENT_QUOTES,'UTF-8').'<br><b>File:</b> '.htmlspecialchars((string)$e['file'],ENT_QUOTES,'UTF-8').'<br><b>Line:</b> '.(int)$e['line'].'</div></div></body></html>';
});

set_error_handler(function($severity,$message,$file,$line){
    if (!(error_reporting() & $severity)) return false;
    error_log('[AVG STOCK PLUS Billing] PHP warning during payment save: '.$message.' @ '.$file.':'.$line);
    return false;
});
require_once __DIR__ . '/config.php';
// Ensure FCM notification helpers are available even on older local installations
// where config.php may not load firebase_push.php.
require_once __DIR__ . '/firebase_push.php';
require_once __DIR__ . '/so_commission_helpers.php';
require_once __DIR__ . '/gold_monthly_helpers.php';
require_once __DIR__ . '/land_saving_auto.php';
require_once __DIR__ . '/gold_coin_auto.php';
try { gold_coin_repair_membership_unique_indexes($pdo); } catch (Throwable $ignoredGoldIndexRepair) {}
// Land Saving multi-member payments may create multiple membership rows for the
// same customer in one group. Repair the legacy UNIQUE(group_id,customer_id)
// index before the payment transaction starts. This does not alter OCR/UTR
// validation or the existing payment save flow.
try { land_saving_repair_membership_unique_indexes($pdo); } catch (Throwable $ignoredLandIndexRepair) {}

// Compatibility fallback: some older extracted installations may load an older
// config.php without these customer helpers. Keep billing safe without changing
// OCR/UTR validation or payment logic.
if (!function_exists('normalize_customer_phone')) {
    function normalize_customer_phone($phone) {
        return preg_replace('/\\D+/', '', (string)$phone) ?? '';
    }
}
if (!function_exists('customer_display_code')) {
    function customer_display_code($id) {
        return 'AVG' . str_pad((string)(78600000 + (int)$id), 8, '0', STR_PAD_LEFT);
    }
}
login_required();
try { ensure_gold_monthly_table($pdo); ensure_gold_month_count_column($pdo); ensure_gold_card_schema($pdo); } catch (Throwable $goldSchemaError) {}
try { $pdo->exec("CREATE TABLE IF NOT EXISTS payment_proofs (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, payment_id INT NOT NULL, amount DECIMAL(12,2) NOT NULL, method VARCHAR(20) NOT NULL, reference_no VARCHAR(120) NULL, proof_path VARCHAR(255) NULL, created_by INT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_payment_proofs_reference (reference_no), KEY idx_payment_proofs_payment (payment_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) {}
// Payment approval fields: existing bills stay approved; new Cash entries are pending.
try {
    $paymentColumns = $pdo->query("SHOW COLUMNS FROM payments")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('payment_status', $paymentColumns, true)) {
        $pdo->exec("ALTER TABLE payments ADD COLUMN payment_status ENUM('pending','verified','approved','rejected') NOT NULL DEFAULT 'approved' AFTER method");
    } else {
        $pdo->exec("ALTER TABLE payments MODIFY payment_status ENUM('pending','verified','approved','rejected') NOT NULL DEFAULT 'approved'");
    }
    if (!in_array('approved_by', $paymentColumns, true)) $pdo->exec("ALTER TABLE payments ADD COLUMN approved_by INT NULL");
    if (!in_array('approved_at', $paymentColumns, true)) $pdo->exec("ALTER TABLE payments ADD COLUMN approved_at DATETIME NULL");
} catch (Throwable $schemaError) {
    // If the database user cannot alter tables, run cash_approval_migration.sql in phpMyAdmin.
}
// Branch-wise customer master: every customer belongs to the branch where it was created.
try {
    $customerCols = $pdo->query("SHOW COLUMNS FROM customers")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('branch_id', $customerCols, true)) {
        $pdo->exec("ALTER TABLE customers ADD COLUMN branch_id INT NULL AFTER id");
        // Backfill legacy customers from their earliest billing branch where possible.
        $pdo->exec("UPDATE customers c JOIN (SELECT customer_id, SUBSTRING_INDEX(GROUP_CONCAT(branch_id ORDER BY paid_at, id), ',', 1) AS branch_id FROM payments WHERE customer_id IS NOT NULL AND branch_id IS NOT NULL GROUP BY customer_id) x ON x.customer_id=c.id SET c.branch_id=CAST(x.branch_id AS UNSIGNED) WHERE c.branch_id IS NULL");
        try { $pdo->exec("ALTER TABLE customers ADD INDEX idx_customers_branch (branch_id)"); } catch (Throwable $ignored) {}
    }
} catch (Throwable $customerSchemaError) {
    // Run CUSTOMER_BRANCH_MIGRATION.sql manually if the database user cannot alter tables.
}
$customerBranchId = is_main_admin() ? (int)($_POST['branch_id'] ?? 0) : (int)($_SESSION['branch_id'] ?? 0);
$customers=$pdo->query("SELECT c.id,c.customer_code,c.customer_name,c.phone,COALESCE(c.branch_id, (SELECT p0.branch_id FROM payments p0 WHERE p0.customer_id=c.id AND p0.branch_id IS NOT NULL ORDER BY p0.paid_at ASC,p0.id ASC LIMIT 1)) AS branch_id FROM customers c ORDER BY c.id ASC")->fetchAll();
// Keep one customer in the billing search when legacy duplicate rows exist.
// The earliest customer ID is retained so existing payment history stays attached.
$customerSearchData=[]; $seenCustomerKeys=[];
foreach($customers as $c){
    $branchKey=(int)($c['branch_id']??0);
    $phoneKey=normalize_customer_phone($c['phone']??'');
    $nameKey=mb_strtolower(trim((string)($c['customer_name']??'')));
    $key=$branchKey.'|'.($phoneKey!==''?'P:'.$phoneKey:'N:'.$nameKey);
    if(isset($seenCustomerKeys[$key])) continue;
    $seenCustomerKeys[$key]=true;
    $customerSearchData[]=['id'=>(int)$c['id'],'code'=>customer_display_code($c['id']),'name'=>(string)$c['customer_name'],'phone'=>(string)($c['phone']??''),'branch_id'=>$branchKey];
}
// Ensure all payment columns used by the current billing form exist. This makes
// the upgraded payment page safe on older Hostinger databases without requiring
// a separate migration before a bill can be saved.
try {
    $paymentColumnDefs = [
        'payment_status' => "ENUM('pending','verified','approved','rejected') NOT NULL DEFAULT 'approved'",
        'approved_by' => 'INT NULL',
        'approved_at' => 'DATETIME NULL',
        'reference_no' => 'VARCHAR(120) NULL',
        'deposit_proof' => 'VARCHAR(255) NULL',
        'collection_person_id' => 'INT NULL',
        'collection_person_name' => 'VARCHAR(150) NULL',
        'collection_position' => 'VARCHAR(20) NULL',
        'reporting_abm_user_id' => 'INT NULL',
        'reporting_abm_name' => 'VARCHAR(150) NULL',
        'collection_reference' => 'VARCHAR(120) NULL',
        'commission_category' => 'VARCHAR(50) NULL',
        'total_bill_amount' => 'DECIMAL(12,2) NULL',
        'cash_pending_amount' => 'DECIMAL(12,2) NOT NULL DEFAULT 0.00',
        'cash_component_amount' => 'DECIMAL(12,2) NOT NULL DEFAULT 0.00',
        'electronic_component_amount' => 'DECIMAL(12,2) NOT NULL DEFAULT 0.00',
        'cash_status' => "ENUM('none','pending','verified','approved','rejected') NOT NULL DEFAULT 'none'",
        'cash_verified_by' => 'INT NULL',
        'cash_verified_at' => 'DATETIME NULL',
        'cash_approved_by' => 'INT NULL',
        'cash_approved_at' => 'DATETIME NULL',
        'bill_date' => 'DATE NULL'
    ];
    $existingPaymentCols = $pdo->query("SHOW COLUMNS FROM payments")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($paymentColumnDefs as $col => $definition) {
        if (!in_array($col, $existingPaymentCols, true)) {
            $pdo->exec("ALTER TABLE payments ADD COLUMN `$col` $definition");
        }
    }
} catch (Throwable $paymentSchemaError) {
    // Do not prevent the page from loading. The normal save path will show the
    // exact database error if the hosting account does not permit schema changes.
}
$schemes=$pdo->query('SELECT * FROM schemes WHERE active=1 ORDER BY scheme_name')->fetchAll();$branches=$pdo->query('SELECT * FROM branches WHERE active=1 ORDER BY branch_name')->fetchAll();$pdo->exec("CREATE TABLE IF NOT EXISTS collection_team (
    id INT AUTO_INCREMENT PRIMARY KEY,
    branch_id INT NOT NULL,
    full_name VARCHAR(150) NOT NULL,
    position VARCHAR(20) NOT NULL,
    reporting_abm_id INT NULL,
    active TINYINT NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_team_branch (branch_id),
    INDEX idx_team_position (position),
    INDEX idx_team_abm (reporting_abm_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
try { $cols=$pdo->query("SHOW COLUMNS FROM payments LIKE 'reporting_abm_name'")->fetch(); if(!$cols) $pdo->exec("ALTER TABLE payments ADD COLUMN reporting_abm_name VARCHAR(150) NULL AFTER reporting_abm_user_id"); } catch(Throwable $e) {}
try { $cols=$pdo->query("SHOW COLUMNS FROM payments LIKE 'deposit_proof'")->fetch(); if(!$cols) $pdo->exec("ALTER TABLE payments ADD COLUMN deposit_proof VARCHAR(255) NULL AFTER reference_no"); } catch(Throwable $e) {}
$staff=$pdo->query("SELECT t.id,t.full_name,t.position,t.branch_id,t.reporting_abm_id,abm.full_name AS abm_name FROM collection_team t LEFT JOIN collection_team abm ON abm.id=t.reporting_abm_id WHERE t.active=1 ORDER BY t.full_name")->fetchAll();

/* Fallback to active branch users when the ABM/SO Directory has not yet
   been populated. Keep the existing collection_team entries first, then add
   eligible users from the staff table. If an older database has no usable
   position value, treat the user as OA so the person can still be selected
   without changing the payment-save rules. */
try {
    $userCols = $pdo->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_COLUMN);
    $has = static function(string $col) use ($userCols): bool { return in_array($col, $userCols, true); };
    if ($has('id') && $has('full_name') && $has('branch_id')) {
        $select = ['u.id','u.full_name','u.branch_id'];
        $select[] = $has('position') ? 'u.position' : "NULL AS position";
        $select[] = $has('role') ? 'u.role' : "'' AS role";
        $hasReporting = $has('reporting_abm_user_id');
        $select[] = $hasReporting ? 'u.reporting_abm_user_id AS reporting_abm_id' : 'NULL AS reporting_abm_id';
        if ($hasReporting && $has('full_name')) {
            $join = ' LEFT JOIN users abm ON abm.id=u.reporting_abm_user_id';
            $select[] = 'abm.full_name AS abm_name';
        } else {
            $join = '';
            $select[] = "'' AS abm_name";
        }
        $userStaff=$pdo->query('SELECT '.implode(',', $select).' FROM users u'.$join.' WHERE u.active=1 AND u.branch_id IS NOT NULL ORDER BY u.full_name')->fetchAll();
        foreach ($userStaff as $user) {
            $position = strtoupper(trim((string)($user['position'] ?? '')));
            if ($position === '') {
                $role = strtolower(trim((string)($user['role'] ?? '')));
                $position = $role === 'branch_head' ? 'BM' : 'OA';
            }
            if (!in_array($position, ['SO','ABM','BM','GM','RM','CMO','DIRECTOR','ADMIN','OA'], true)) continue;
            $positionMap = ['DIRECTOR'=>'Director','ADMIN'=>'Admin'];
            $user['position'] = $positionMap[$position] ?? $position;
            $duplicate=false;
            foreach ($staff as $existingStaff) {
                if ((int)$existingStaff['branch_id']===(int)$user['branch_id']
                    && mb_strtolower(trim((string)$existingStaff['full_name']))===mb_strtolower(trim((string)$user['full_name']))) {
                    $duplicate=true;
                    if (empty($existingStaff['reporting_abm_id']) && !empty($user['reporting_abm_id'])) {
                        foreach ($staff as &$staffRow) {
                            if ((int)$staffRow['id']===(int)$existingStaff['id']) {
                                $staffRow['reporting_abm_id']=$user['reporting_abm_id'];
                                if (empty($staffRow['abm_name'])) $staffRow['abm_name']=$user['abm_name'] ?? '';
                                break;
                            }
                        }
                        unset($staffRow);
                    }
                    break;
                }
            }
            if (!$duplicate) $staff[]=$user;
        }
    }
} catch (Throwable $e) {
    // Keep the existing collection_team list if the users table is older.
}

$positions=['SO','ABM','BM','GM','RM','CMO','Director','Admin','OA'];$err='';
if (!function_exists('save_debug_stage')) {
    function save_debug_stage(string $stage): void {
        // Diagnostic logging is kept on disk only. Do not stream debug banners into
        // the payment page response because they make a failed validation look like
        // a permanently stuck save request in the browser.
        $line = date('Y-m-d H:i:s') . ' | ' . $stage . PHP_EOL;
        @file_put_contents(__DIR__ . '/payment_save_debug.log', $line, FILE_APPEND | LOCK_EX);
        $_SESSION['agilavetri_last_save_stage'] = $stage;
    }
}

if (!function_exists('insert_payment_proof_compatible')) {
    /**
     * Insert a payment proof into either the current payment_proofs schema
     * (amount) or the older multi-proof schema (proof_amount).
     * OCR/UTR validation happens before this helper and is unchanged.
     */
    function insert_payment_proof_compatible(PDO $pdo, int $paymentId, float $amount, string $method, ?string $referenceNo, string $proofPath, int $createdBy): void {
        $cols = $pdo->query("SHOW COLUMNS FROM payment_proofs")->fetchAll(PDO::FETCH_COLUMN);
        $data = [];
        if (in_array('payment_id', $cols, true)) $data['payment_id'] = $paymentId;
        if (in_array('amount', $cols, true)) {
            $data['amount'] = round($amount, 2);
        } elseif (in_array('proof_amount', $cols, true)) {
            $data['proof_amount'] = round($amount, 2);
        }
        if (in_array('method', $cols, true)) $data['method'] = $method;
        if (in_array('reference_no', $cols, true)) {
            // Older MULTI_PROOF_SETUP schemas used NOT NULL reference_no.
            $refCol = $pdo->query("SHOW COLUMNS FROM payment_proofs LIKE 'reference_no'")->fetch(PDO::FETCH_ASSOC);
            $data['reference_no'] = ($referenceNo === null && $refCol && strtoupper((string)($refCol['Null'] ?? '')) === 'NO') ? '' : $referenceNo;
        }
        if (in_array('proof_path', $cols, true)) $data['proof_path'] = $proofPath;
        if (in_array('ocr_status', $cols, true)) $data['ocr_status'] = 'verified';
        if (in_array('created_by', $cols, true)) $data['created_by'] = $createdBy;
        if (in_array('ocr_text', $cols, true)) $data['ocr_text'] = null;
        if (!$data) throw new RuntimeException('Payment proof table has no compatible columns.');

        $names = array_keys($data);
        $sql = 'INSERT INTO payment_proofs (`'.implode('`,`', $names).'`) VALUES ('.implode(',', array_fill(0, count($names), '?')).')';
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_values($data));
    }
}

if($_SERVER['REQUEST_METHOD']==='POST'){ set_time_limit(120); try { $pdo->exec("SET SESSION innodb_lock_wait_timeout=3"); } catch (Throwable $lockCfgIgnored) {} save_debug_stage('POST handler reached'); if(!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) throw new RuntimeException('Invalid form token. Please refresh the New Payment page and try again.'); save_debug_stage('CSRF validation passed');$bid=is_main_admin()?(int)($_POST['branch_id']??0):(int)($_SESSION['branch_id']??0);$billMode=(($_POST['bill_mode']??'single')==='multi')?'multi':'single';$billItems=[];$cid=(int)($_POST['customer_id']??0);$name=trim($_POST['customer_name']??'');$phone=trim($_POST['phone']??'');$email=trim($_POST['email']??'');$address=trim($_POST['address']??'');$billDate=trim((string)($_POST['bill_date']??date('Y-m-d')));$sid=(int)($_POST['scheme_id']??0);$goldMonths=max(1,min(11,(int)($_POST['gold_months']??1)));$goldMonthlyInstallment=round((float)($_POST['gold_monthly_installment']??0),2);$goldCardRaw=(string)($_POST['gold_card_id']??'');$goldCardId=max(0,(int)$goldCardRaw);$goldNewCard=((string)($_POST['gold_new_card']??'')==='1') || $goldCardRaw==='0';$multiGoldCardIds=$_POST['multi_gold_card_id']??[];$multiGoldNewCards=$_POST['multi_gold_new_card']??[];$multiGoldInstallments=$_POST['multi_gold_monthly_installment']??[];$multiGoldMonths=$_POST['multi_gold_months']??[];$isGoldMonthlySingle=false;$isGoldMonthlyNewScheme=false;if($billMode==='single'&&$sid>0){foreach($schemes as $schemeRow){if((int)($schemeRow['id']??0)===$sid){$schemeNameLower=mb_strtolower(trim((string)($schemeRow['scheme_name']??'')));$isGoldMonthlySingle=(stripos($schemeNameLower,'monthly gold card')!==false);$isGoldMonthlyNewScheme=$isGoldMonthlySingle && stripos($schemeNameLower,'renewal')===false && stripos($schemeNameLower,'new')!==false;break;}}}if($isGoldMonthlySingle && $goldCardId<1 && !$goldNewCard){
    // Renewal fallback: if this customer has exactly one active Gold Card,
    // safely use that card even if the browser submitted an empty select.
    // This is only a fallback for Renewal and does not change other billing rules.
    $schemeIsRenewal=false;
    foreach($schemes as $schemeRow){
        if((int)($schemeRow['id']??0)===$sid){
            $schemeIsRenewal = stripos((string)($schemeRow['scheme_name']??''), 'renewal') !== false;
            break;
        }
    }
    if($schemeIsRenewal && $cid>0){
        try{
            $autoCardStmt=$pdo->prepare("SELECT id FROM gold_monthly_cards WHERE customer_id=? AND status<>? ORDER BY id ASC");
            $autoCardStmt->execute([$cid,'deleted']);
            $autoCards=$autoCardStmt->fetchAll(PDO::FETCH_COLUMN);
            if(count($autoCards)===1){
                $goldCardId=(int)$autoCards[0];
                $goldCardRaw=(string)$goldCardId;
                $goldNewCard=false;
            }
        }catch(Throwable $ignoredAutoRenewalCard){}
    }
    // For Gold Monthly Card NEW (and any non-renewal Gold Monthly scheme),
    // automatically create a new card when the customer has no card selected.
    // Renewal always requires an existing Gold Card.
    $schemeIsRenewal = false;
    foreach($schemes as $schemeRow){
        if((int)($schemeRow['id']??0)===$sid){
            $schemeIsRenewal = stripos((string)($schemeRow['scheme_name']??''), 'renewal') !== false;
            break;
        }
    }
    if(!$schemeIsRenewal){
        $goldNewCard=true;
        $goldCardRaw='0';
    }
}save_debug_stage('Request fields parsed');$amt=($billMode==='multi')?0.0:filter_var($_POST['amount']??'',FILTER_VALIDATE_FLOAT); if($billMode==='single'&&$isGoldMonthlySingle){ if(!valid_gold_monthly_installment($goldMonthlyInstallment)){$goldMonthlyInstallment=5000.00;} $amt=round($goldMonthlyInstallment*$goldMonths,2); }if($billMode==='multi'){ $multiIds=$_POST['multi_customer_id']??[]; $multiAmounts=$_POST['multi_amount']??[]; $multiSchemes=$_POST['multi_scheme_id']??[]; $multiNames=$_POST['multi_new_name']??[]; $multiPhones=$_POST['multi_new_phone']??[]; $multiEmails=$_POST['multi_new_email']??[]; $multiAddresses=$_POST['multi_new_address']??[]; if(!is_array($multiIds)||!is_array($multiAmounts)||!is_array($multiSchemes)||count($multiIds)<2||count($multiIds)!==count($multiAmounts)||count($multiIds)!==count($multiSchemes)){ $amt=false; $multiValidationError='Please add at least two customer rows and select a scheme and amount for every row.'; } else { $multiValidationError=''; $sum=0.0;$seen=[];foreach($multiIds as $i=>$rawId){$ma=filter_var($multiAmounts[$i]??'',FILTER_VALIDATE_FLOAT);$rowSchemeId=(int)($multiSchemes[$i]??0);$isNew=((string)$rawId==='new');$mcid=$isNew?0:(int)$rawId;$newName=trim((string)($multiNames[$i]??''));$newPhone=trim((string)($multiPhones[$i]??''));$itemGoldCardId=max(0,(int)($multiGoldCardIds[$i]??0));$itemGoldNewCard=((string)($multiGoldNewCards[$i]??'')==='1');$itemGoldInstallment=round((float)($multiGoldInstallments[$i]??5000),2);$itemGoldMonths=max(1,min(11,(int)($multiGoldMonths[$i]??1)));$rowSchemeNameLower='';foreach($schemes as $schemeOption){if((int)($schemeOption['id']??0)===$rowSchemeId){$rowSchemeNameLower=mb_strtolower(trim((string)($schemeOption['scheme_name']??'')));break;}}$rowIsGoldMonthly=stripos($rowSchemeNameLower,'monthly gold card')!==false;$rowIsRenewal=$rowIsGoldMonthly&&stripos($rowSchemeNameLower,'renewal')!==false;if($rowIsGoldMonthly){if(!valid_gold_monthly_installment($itemGoldInstallment))$itemGoldInstallment=5000.00;if($itemGoldCardId>0&&!$isNew){try{$cq=$pdo->prepare('SELECT monthly_amount FROM gold_monthly_cards WHERE id=? AND customer_id=? AND status<>? LIMIT 1');$cq->execute([$itemGoldCardId,$mcid,'deleted']);$cm=$cq->fetchColumn();if($cm!==false&&valid_gold_monthly_installment((float)$cm))$itemGoldInstallment=(float)$cm;}catch(Throwable $ignored){}}$ma=round($itemGoldInstallment*$itemGoldMonths,2);if($rowIsRenewal&&($isNew||$itemGoldCardId<1)){$amt=false;$multiValidationError='Monthly Gold Card Renewal requires an existing customer Gold Card number in every row.';break;}}if($ma===false||$ma<=0||$rowSchemeId<1||(!$isNew&&$mcid<1)||($isNew&&$newName==='')||(!$isNew&&isset($seen[$mcid]))){$amt=false;break;}if(!$isNew)$seen[$mcid]=true;$billItems[]=['customer_id'=>$mcid,'scheme_id'=>$rowSchemeId,'amount'=>round((float)$ma,2),'new_customer'=>$isNew,'name'=>$newName,'phone'=>$newPhone,'email'=>trim((string)($multiEmails[$i]??'')),'address'=>trim((string)($multiAddresses[$i]??'')),'collection_person_name'=>trim((string)(($_POST['multi_collection_person_name'][$i]??''))),'collection_position'=>trim((string)(($_POST['multi_collection_position'][$i]??''))),'gold_card_id'=>$itemGoldCardId,'gold_new_card'=>$itemGoldNewCard,'gold_monthly_installment'=>$itemGoldInstallment,'gold_months'=>$itemGoldMonths];$sum+=(float)$ma;}if($amt!==false)$amt=round($sum,2); } } else { $billItems=[['customer_id'=>$cid,'scheme_id'=>$sid,'amount'=>($amt===false?0.0:(float)$amt),'gold_card_id'=>$goldCardId,'gold_new_card'=>$goldNewCard,'gold_monthly_installment'=>$goldMonthlyInstallment,'gold_months'=>$goldMonths]]; }$proofAmount=filter_var($_POST['proof_amount']??($_POST['amount']??''),FILTER_VALIDATE_FLOAT);$methodRaw=$_POST['method']??'';$isSplitPayment=($methodRaw==='Split');$splitMethod=$_POST['split_method']??'Bank';if($isSplitPayment&&!in_array($splitMethod,['UPI','Bank'],true))$splitMethod='Bank';$method=$isSplitPayment?$splitMethod:$methodRaw;$paymentStatus=($method==='Cash')?'pending':'approved';$approvedBy=($paymentStatus==='approved')?(int)($_SESSION['uid']??0):null;$approvedAt=($paymentStatus==='approved')?date('Y-m-d H:i:s'):null;$cashPendingAmount=0.0;$totalBillAmount=($amt===false?0.0:(float)$amt);$cashStatus='none';$collectionPersonName=trim($_POST['collection_person_name']??'');$collectionTeamId=0;$collectionPersonResolved=false;$position=trim($_POST['collection_position']??'');$reportingAbmId=0;$reportingAbmName='';$collectionRef=trim($_POST['collection_reference']??'');$referenceNo=trim($_POST['reference_no']??'');$referenceNo=($referenceNo==='')?null:$referenceNo;$proofPath=null;$additionalProofs=[];save_debug_stage('Before collection-person lookup'); if($collectionPersonName!==''){ try { $lookupStaff=$pdo->prepare("SELECT t.id,t.full_name,t.position,t.reporting_abm_id,abm.full_name AS abm_name FROM collection_team t LEFT JOIN collection_team abm ON abm.id=t.reporting_abm_id WHERE t.active=1 AND t.branch_id=? AND LOWER(TRIM(t.full_name))=LOWER(TRIM(?)) LIMIT 1"); $lookupStaff->execute([$bid,$collectionPersonName]); $matchedStaff=$lookupStaff->fetch(PDO::FETCH_ASSOC); if($matchedStaff){ $collectionTeamId=(int)$matchedStaff['id']; $collectionPersonResolved=true; $collectionPersonName=(string)$matchedStaff['full_name']; $position=(string)$matchedStaff['position']; if($position==='SO'&&!empty($matchedStaff['reporting_abm_id'])){$reportingAbmId=(int)$matchedStaff['reporting_abm_id'];$reportingAbmName=(string)($matchedStaff['abm_name']??'');} } else {
            // The page also shows active branch users as a fallback when the
            // ABM / SO Directory (collection_team) has not been populated.
            // Previously the POST handler searched only collection_team, so a
            // perfectly valid user selected from the fallback list was rejected
            // with a blank/stuck-looking save page. Accept that same user here.
            try {
                $userCols = $pdo->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_COLUMN);
                $hasReporting = in_array('reporting_abm_user_id', $userCols, true);
                $hasPosition = in_array('position', $userCols, true);
                $select = ['u.id','u.full_name'];
                $select[] = $hasPosition ? 'u.position' : "NULL AS position";
                $select[] = 'u.branch_id';
                $select[] = $hasReporting ? 'u.reporting_abm_user_id AS reporting_abm_id' : 'NULL AS reporting_abm_id';
                $join = $hasReporting ? ' LEFT JOIN users abm ON abm.id=u.reporting_abm_user_id' : '';
                $select[] = $hasReporting ? 'abm.full_name AS abm_name' : "'' AS abm_name";
                $lookupUser=$pdo->prepare('SELECT '.implode(',', $select).' FROM users u'.$join.' WHERE u.active=1 AND u.branch_id=? AND LOWER(TRIM(u.full_name))=LOWER(TRIM(?)) LIMIT 1');
                $lookupUser->execute([$bid,$collectionPersonName]);
                $matchedUser=$lookupUser->fetch(PDO::FETCH_ASSOC);
                if($matchedUser){
                    $collectionPersonResolved=true;
                    $collectionPersonName=(string)$matchedUser['full_name'];
                    $position=strtoupper(trim((string)($matchedUser['position']??'')));
                    if($position==='') $position='OA';
                    if($position==='DIRECTOR') $position='Director';
                    if($position==='ADMIN') $position='Admin';
                    if($position==='SO'&&!empty($matchedUser['reporting_abm_id'])){ $reportingAbmId=(int)$matchedUser['reporting_abm_id']; $reportingAbmName=(string)($matchedUser['abm_name']??''); }
                }
            } catch(Throwable $userLookupError) {
                // Keep the normal validation message below if the fallback query
                // is not supported by an older database.
            }
        } } catch(Throwable $staffLookupError) { } } save_debug_stage('After collection-person lookup');

// Hard guarantee that a collection person selected from the same list shown in the UI
// is resolved before validation. This keeps the POST path aligned with the visible form.
if ($billMode === 'single' && $collectionPersonName !== '' && !$collectionPersonResolved) {
    foreach ($staff as $person) {
        if ((int)($person['branch_id'] ?? 0) === $bid
            && mb_strtolower(trim((string)($person['full_name'] ?? ''))) === mb_strtolower(trim($collectionPersonName))) {
            $collectionTeamId = (int)($person['id'] ?? 0);
            $collectionPersonResolved = $collectionTeamId > 0;
            $collectionPersonName = (string)$person['full_name'];
            $position = (string)($person['position'] ?? 'OA');
            if ($position === '') $position = 'OA';
            if ($position === 'SO' && !empty($person['reporting_abm_id'])) {
                $reportingAbmId = (int)$person['reporting_abm_id'];
                $reportingAbmName = (string)($person['abm_name'] ?? '');
            }
            break;
        }
    }
}
save_debug_stage('Collection person resolved: '.($collectionPersonResolved?'YES':'NO').' | position='.$position);
save_debug_stage('Starting form validation');
if($isSplitPayment){$proofAmount=filter_var($_POST['proof_amount']??'',FILTER_VALIDATE_FLOAT);if($proofAmount!==false&&$proofAmount>0&&$amt!==false){$cashPendingAmount=round((float)$amt-(float)$proofAmount,2);$cashStatus=$cashPendingAmount>0?'pending':'none';}}
if(!$bid)$err='Please select a Branch before saving the bill.';elseif(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$billDate)||$billDate>date('Y-m-d'))$err='Please select a valid Bill Date (today or an earlier date).';elseif($billMode==='single'&&!$sid)$err='Please select a Scheme before saving the bill.';elseif($isGoldMonthlySingle&&!valid_gold_monthly_installment($goldMonthlyInstallment))$err='Gold Monthly Card monthly scheme amount must be ₹1,000, ₹2,000, ₹3,000, ₹4,000 or ₹5,000.';elseif($isGoldMonthlySingle&&($goldMonths<1||$goldMonths>11))$err='Gold Monthly Card payment months must be between 1 and 11.';elseif($isGoldMonthlySingle&&$cid&&$goldCardId<1&&!$goldNewCard&&stripos((string)($schemeNameLower??''),'renewal')!==false)$err='Select an existing Gold Monthly Card for Renewal.';elseif($amt===false||$amt<=0)$err=($billMode==='multi'?(($multiValidationError??'')!==''? $multiValidationError : 'Please select a customer (or + Add new customer manually) and enter a valid amount in every customer row.'):'Please enter a valid Amount greater than ₹0.');elseif(!in_array($methodRaw,['Cash','UPI','Bank','Split'],true))$err='Please select a valid Payment Method.';elseif($isSplitPayment&&$billMode!=='single')$err='Split Payment is available for a single customer bill only.';elseif($isSplitPayment&&($proofAmount===false||$proofAmount<=0||(float)$proofAmount>=(float)$amt))$err='For Split Payment, enter the Bank/UPI amount. It must be less than the total bill amount; the remaining amount will be Cash.';elseif($billMode==='single'&&in_array($method,['UPI','Bank'],true)&&($proofAmount===false||$proofAmount<=0||(float)$proofAmount>(float)$amt))$err='Proof amount must be greater than ₹0 and cannot exceed the total bill amount.';elseif($method==='UPI'&&$referenceNo==='')$err='Transaction ID / UTR number is required for UPI payments.';elseif(in_array($method,['UPI','Bank'],true)&&(!isset($_FILES['deposit_proof'])||($_FILES['deposit_proof']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK))$err='Deposit proof upload is compulsory for UPI and Bank payments.';elseif($billMode==='single'&&($collectionPersonName===''||!in_array($position,$positions,true)))$err='Choose a collection person and position.';elseif($billMode==='single'&&!$collectionPersonResolved)$err='Choose a valid collection person from this branch.';elseif($billMode==='single'&&$position==='SO'&&!$reportingAbmId)$err='This SO has no Reporting ABM assigned. Update the ABM / SO Directory first.';elseif($billMode==='single'&&!$cid&&!$name)$err='Enter customer name or choose existing customer.';elseif($billMode==='single'&&$cid){
    // Branch validation must never terminate the POST before the normal save
    // try/catch. Use the same branch information already used by the customer
    // search UI, then fall back to the customer's stored branch/payment history.
    // This fixes the old legacy-customer case where branch_id is NULL.
    save_debug_stage('Customer branch validation started | customer_id='.$cid.' | branch_id='.$bid);
    $customerBranchResolved = 0;
    foreach ($customerSearchData as $customerRow) {
        if ((int)($customerRow['id'] ?? 0) === $cid) {
            $customerBranchResolved = (int)($customerRow['branch_id'] ?? 0);
            break;
        }
    }
    if ($customerBranchResolved > 0) {
        if ($customerBranchResolved !== $bid) {
            $err='Please select a customer from the selected branch only.';
        }
    } else {
        try {
            $cs=$pdo->prepare("SELECT c.branch_id FROM customers c WHERE c.id=? LIMIT 1");
            $cs->execute([$cid]);
            $cb=$cs->fetchColumn();
            if ($cb === false || $cb === null || (int)$cb === 0) {
                $fallback=$pdo->prepare("SELECT branch_id FROM payments WHERE customer_id=? AND branch_id IS NOT NULL ORDER BY id ASC LIMIT 1");
                $fallback->execute([$cid]);
                $cb=$fallback->fetchColumn();
            }
            if ($cb !== false && $cb !== null && (int)$cb > 0) {
                $customerBranchResolved=(int)$cb;
            }
            if ($customerBranchResolved > 0 && $customerBranchResolved !== $bid) {
                $err='Please select a customer from the selected branch only.';
            }
        } catch (Throwable $customerBranchError) {
            // Do not let a legacy customer schema error leave the browser on a
            // blank/stuck POST. The customer was selected from the branch-aware
            // search list, so continue when the branch cannot be re-read here.
            save_debug_stage('Customer branch fallback read skipped: '.$customerBranchError->getMessage());
        }
    }
    save_debug_stage('Customer branch validation completed | resolved_branch='.$customerBranchResolved.' | error='.($err!==''?'YES':'NO'));
}elseif($billMode==='multi'&&(count($billItems)<2||$amt===false))$err='Add at least two different customers and enter a valid amount for each bill.'; if($err==='') try{ save_debug_stage('Validation passed; beginning payment verification');
if(in_array($method,['UPI','Bank'],true)){ save_debug_stage('UPI/Bank validation started (OCR may take time)');
    // Clean only stale proof rows whose parent bill was already deleted. This lets a
    // reference be reused after its bill is deleted, while keeping duplicate protection
    // for every reference still attached to a live bill. OCR validation below is unchanged.
    if ($referenceNo !== '') {
        try {
            $cleanupOrphanProof = $pdo->prepare("DELETE pp FROM payment_proofs pp
                LEFT JOIN payments parent_payment ON parent_payment.id = pp.payment_id
                WHERE parent_payment.id IS NULL
                  AND pp.reference_no IS NOT NULL AND TRIM(pp.reference_no) <> ''
                  AND UPPER(REGEXP_REPLACE(TRIM(pp.reference_no), '[^A-Z0-9]', '')) =
                      UPPER(REGEXP_REPLACE(TRIM(?), '[^A-Z0-9]', ''))");
            $cleanupOrphanProof->execute([$referenceNo]);
        } catch (Throwable $cleanupError) {
            // Older MySQL/MariaDB versions may not support REGEXP_REPLACE; retry exact trim match.
            try {
                $cleanupOrphanProof = $pdo->prepare("DELETE pp FROM payment_proofs pp
                    LEFT JOIN payments parent_payment ON parent_payment.id = pp.payment_id
                    WHERE parent_payment.id IS NULL AND LOWER(TRIM(pp.reference_no)) = LOWER(TRIM(?))");
                $cleanupOrphanProof->execute([$referenceNo]);
            } catch (Throwable $ignoredCleanupError) {
                // Do not bypass validation or OCR; duplicate check below still runs.
            }
        }
        $duplicateStmt = $pdo->prepare("SELECT p.id, p.receipt_no, p.amount, p.reference_no,
                c.customer_name, b.branch_name
            FROM payments p
            LEFT JOIN customers c ON c.id = p.customer_id
            LEFT JOIN branches b ON b.id = p.branch_id
            WHERE p.method IN ('UPI','Bank')
              AND (
                (p.reference_no IS NOT NULL AND TRIM(p.reference_no) <> ''
                 AND LOWER(TRIM(p.reference_no)) = LOWER(TRIM(?)))
                OR EXISTS (
                    SELECT 1 FROM payment_proofs pp
                    WHERE pp.payment_id = p.id
                      AND pp.reference_no IS NOT NULL AND TRIM(pp.reference_no) <> ''
                      AND LOWER(TRIM(pp.reference_no)) = LOWER(TRIM(?))
                )
              )
            ORDER BY p.id DESC LIMIT 1");
        $duplicateStmt->execute([$referenceNo, $referenceNo]);
        $duplicateBill = $duplicateStmt->fetch(PDO::FETCH_ASSOC);
        if ($duplicateBill) {
            $duplicateDetails = 'Already used in Bill No: ' . (string)($duplicateBill['receipt_no'] ?: ('ID ' . $duplicateBill['id']))
                . ' | Customer: ' . (string)($duplicateBill['customer_name'] ?: 'N/A')
                . ' | Branch: ' . (string)($duplicateBill['branch_name'] ?: 'N/A')
                . ' | Amount: ₹' . number_format((float)$duplicateBill['amount'], 2);
            throw new Exception('This UPI / Bank Transaction ID / UTR has already been used. ' . $duplicateDetails . '. Please check the existing bill and enter a unique transaction ID.');
        }
    }

    $file=$_FILES['deposit_proof'];
    if(($file['size']??0)>5*1024*1024) throw new Exception('Deposit proof must be 5 MB or smaller.');
    $tmp=$file['tmp_name']??''; $mime='';
    if(!is_uploaded_file($tmp)) throw new Exception('Please upload a valid deposit proof file.');
    $fi=new finfo(FILEINFO_MIME_TYPE); $mime=$fi->file($tmp);
    $allowed=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','application/pdf'=>'pdf'];
    if(!isset($allowed[$mime])) throw new Exception('Deposit proof must be JPG, PNG, WEBP or PDF.');

    // OCR.space API verifies that the entered transaction reference appears in the uploaded proof.
    // Configure OCR_SPACE_API_KEY in config.php. Never accept a proof if OCR is unavailable or fails.
    if (!defined('OCR_SPACE_API_KEY') || trim((string)OCR_SPACE_API_KEY) === '') {
        throw new Exception('OCR API is not configured. Add your OCR_SPACE_API_KEY to config.php.');
    }
    if (!function_exists('curl_init') || !class_exists('CURLFile')) {
        throw new Exception('PHP cURL is not enabled on this server. Enable cURL or ask Hostinger support.');
    }

    $ocr = curl_init('https://api.ocr.space/parse/image');
    $postFields = [
        'apikey' => (string) OCR_SPACE_API_KEY,
        'language' => 'eng',
        'isOverlayRequired' => 'false',
        'detectOrientation' => 'true',
        'scale' => 'true',
        'OCREngine' => '2',
        'file' => new CURLFile($tmp, $mime, 'deposit-proof.' . $allowed[$mime]),
    ];
    if ($mime === 'application/pdf') {
        $postFields['filetype'] = 'PDF';
    }
    curl_setopt_array($ocr, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $postFields,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => ['Expect:'],
    ]);
    $ocrResponse = curl_exec($ocr);
    $ocrError = curl_error($ocr);
    $ocrStatus = (int) curl_getinfo($ocr, CURLINFO_HTTP_CODE);
    curl_close($ocr);

    if ($ocrResponse === false || $ocrError !== '') {
        throw new Exception('OCR service connection failed. Please try again later.');
    }
    if ($ocrStatus < 200 || $ocrStatus >= 300) {
        throw new Exception('OCR service returned an error. Please try again later.');
    }
    $ocrData = json_decode((string)$ocrResponse, true);
    if (!is_array($ocrData) || !empty($ocrData['IsErroredOnProcessing'])) {
        throw new Exception('OCR could not read this proof. Upload a clearer image or PDF.');
    }
    $proofText = '';
    foreach (($ocrData['ParsedResults'] ?? []) as $parsedResult) {
        if (is_array($parsedResult)) {
            $proofText .= "\n" . (string)($parsedResult['ParsedText'] ?? '');
        }
    }
    $normalizeProofText = static function(string $value): string {
        return strtoupper((string)preg_replace('/[^A-Z0-9]/i', '', $value));
    };
    $normalizedReference = $normalizeProofText($referenceNo ?? '');
    $bankReferenceMatched = false;
    $normalizedProofText = $normalizeProofText($proofText);
    if ($normalizedProofText === '') {
        throw new Exception('Could not read payment details from this proof. Upload a clearer image or PDF.');
    }
    // UPI reference is mandatory. Bank challan reference is optional; when supplied,
    // validate it with a small OCR tolerance. Amount + proof OCR remains mandatory.
    if ($method === 'UPI') {
        if ($normalizedReference === '' || strlen($normalizedReference) < 6) {
            throw new Exception('Enter the complete Transaction ID / UTR shown on the uploaded proof.');
        }
        if (strpos($normalizedProofText, $normalizedReference) === false) {
            throw new Exception('Transaction ID / UTR does not match the uploaded proof. Please check the value and upload the correct receipt.');
        }
    } elseif ($method === 'Bank' && $normalizedReference !== '') {
        if (strlen($normalizedReference) < 6) {
            throw new Exception('If entered, the Bank Challan / Deposit Reference No. must be complete.');
        }
        if (strpos($normalizedProofText, $normalizedReference) === false) {
            $bankReferenceMatched = false;
            $ocrTokens = preg_split('/[^A-Z0-9]+/i', $proofText, -1, PREG_SPLIT_NO_EMPTY);
            $ocrTokens = array_map($normalizeProofText, $ocrTokens);
            $ocrTokens = array_values(array_filter($ocrTokens, static function($v) { return strlen($v) >= 6; }));
            $levenshteinDistance = static function(string $a, string $b): int {
                $la = strlen($a); $lb = strlen($b);
                if (abs($la - $lb) > 1) return 99;
                $prev = range(0, $lb);
                for ($i = 1; $i <= $la; $i++) {
                    $cur = [$i];
                    for ($j = 1; $j <= $lb; $j++) {
                        $cost = ($a[$i-1] === $b[$j-1]) ? 0 : 1;
                        $cur[$j] = min($cur[$j-1] + 1, $prev[$j] + 1, $prev[$j-1] + $cost);
                    }
                    $prev = $cur;
                }
                return $prev[$lb];
            };
            foreach ($ocrTokens as $token) {
                if (abs(strlen($token) - strlen($normalizedReference)) <= 1 && $levenshteinDistance($token, $normalizedReference) <= 1) {
                    $bankReferenceMatched = true;
                    break;
                }
            }
            if (!$bankReferenceMatched) {
                throw new Exception('Bank Challan / Deposit Reference No. does not match the uploaded proof. Check the reference or leave it blank.');
            }
        }
    }

    // Verify the bill amount against the amount printed on the uploaded payment proof.
    // OCR can miss the currency symbol or line breaks, so parse numeric tokens carefully.
    // Never accept merely because the API returned text: the entered amount must appear as
    // a standalone amount token (or in a currency/amount-labelled context) in the OCR text.
    $billAmount = round((float)(($billMode==='multi') ? $amt : $proofAmount), 2);
    $proofAmountCandidates = [];

    // First pass: values explicitly associated with currency or amount labels.
    $amountPatterns = [
        '/(?:₹|INR\s*|Rs\.?\s*)\s*([0-9][0-9,]*(?:\.[0-9]{1,2})?)/iu',
        '/(?:amount\s*(?:paid|sent|transferred|debited|received)|transaction\s*amount|paid\s*amount|total\s*amount|payment\s*amount)\s*[:\-]?\s*(?:₹|INR\s*|Rs\.?\s*)?([0-9][0-9,]*(?:\.[0-9]{1,2})?)/iu',
        '/(?:payment\s*successful|transaction\s*details)\s*[:\-]?\s*[\r\n\s]{0,100}(?:₹|INR\s*|Rs\.?\s*)?([0-9][0-9,]*(?:\.[0-9]{1,2})?)/iu',
    ];
    foreach ($amountPatterns as $amountPattern) {
        if (preg_match_all($amountPattern, $proofText, $matches)) {
            foreach ($matches[1] as $rawAmount) {
                $candidate = str_replace(',', '', trim((string)$rawAmount));
                if ($candidate !== '' && is_numeric($candidate)) {
                    $value = round((float)$candidate, 2);
                    if ($value > 0 && $value < 1000000000) $proofAmountCandidates[] = $value;
                }
            }
        }
    }

    // Fallback for UPI receipts where OCR drops ₹/Rs and the amount label entirely.
    // Consider standalone numeric tokens only; long transaction IDs and account numbers
    // cannot be treated as amounts. Require the bill amount itself to be present as a token.
    $plainText = strtoupper((string)$proofText);
    $tokenPattern = '/(?<![A-Z0-9])([0-9]{1,3}(?:,[0-9]{3})+(?:\.[0-9]{1,2})?|[0-9]{1,9}(?:\.[0-9]{1,2})?)(?![A-Z0-9])/';
    if (preg_match_all($tokenPattern, $plainText, $tokenMatches)) {
        foreach ($tokenMatches[1] as $rawToken) {
            $token = str_replace(',', '', trim((string)$rawToken));
            if ($token !== '' && is_numeric($token)) {
                $value = round((float)$token, 2);
                if ($value > 0 && $value < 1000000000) $proofAmountCandidates[] = $value;
            }
        }
    }

    $proofAmountCandidates = array_values(array_unique($proofAmountCandidates, SORT_REGULAR));
    $amountMatches = false;
    foreach ($proofAmountCandidates as $candidateAmount) {
        if (abs($candidateAmount - $billAmount) < 0.01) {
            $amountMatches = true;
            break;
        }
    }
    if (!$amountMatches) {
        /*
         * Bank/NEFT acknowledgement slips are frequently handwritten. OCR can
         * incorrectly read a value such as 1,15,000 as 15 or 15,000 even when the
         * proof itself is genuine. When a Bank reference/UTR has already been
         * successfully matched against the uploaded proof, do not reject the
         * payment solely because the handwritten amount was mis-read by OCR.
         *
         * If no Bank reference/UTR was supplied, amount OCR remains mandatory.
         * UPI amount + UTR validation remains strict and unchanged.
         */
        $bankReferenceVerified = ($method === 'Bank'
            && $normalizedReference !== ''
            && !empty($bankReferenceMatched));

        if ($bankReferenceVerified) {
            // Reference/UTR is already proven to be present in this exact proof.
            // Continue without treating an OCR amount mis-read as a hard failure.
        } elseif (count($proofAmountCandidates) > 0) {
            $displayCandidates = array_slice($proofAmountCandidates, 0, 5);
            $displayText = implode(', ', array_map(static fn($v) => '₹' . number_format((float)$v, 2), $displayCandidates));
            throw new Exception('Bill amount does not match the uploaded proof, or OCR could not confidently identify it. Bill amount: ₹' . number_format($billAmount, 2) . '; amounts read: ' . $displayText . '. Please upload a clear matching receipt.');
        } else {
            throw new Exception('Could not verify the payment amount from the proof. Upload a clear receipt showing the transaction amount.');
        }
    }

    // Reject the exact same proof file if its contents already exist on another bill.
    $submittedProofHash = hash_file('sha256', $tmp);
    if ($submittedProofHash !== false) {
        $proofStmt = $pdo->query("SELECT deposit_proof FROM payments WHERE deposit_proof IS NOT NULL AND TRIM(deposit_proof) <> ''");
        $proofBase = realpath(__DIR__.'/uploads/deposit_proofs');
        foreach ($proofStmt->fetchAll(PDO::FETCH_COLUMN) as $existingProof) {
            $existingPath = (string)$existingProof;
            if ($existingPath === '') continue;
            $candidate = realpath(__DIR__ . '/' . ltrim($existingPath, '/'));
            // Only compare files inside the deposit proof folder.
            if ($candidate && $proofBase && str_starts_with($candidate, $proofBase . DIRECTORY_SEPARATOR) && is_file($candidate)) {
                $existingHash = hash_file('sha256', $candidate);
                if ($existingHash !== false && hash_equals($existingHash, $submittedProofHash)) {
                    throw new Exception('This deposit proof file has already been used for another bill. Please upload a unique proof.');
                }
            }
        }
    }

    $uploadDir=__DIR__.'/uploads/deposit_proofs';
    if(!is_dir($uploadDir)&&!mkdir($uploadDir,0755,true)&&!is_dir($uploadDir)) throw new Exception('Could not create deposit proof upload folder.');
    $fileName='proof_'.bin2hex(random_bytes(16)).'.'.$allowed[$mime];
    if(!move_uploaded_file($tmp,$uploadDir.'/'.$fileName)) throw new Exception('Deposit proof upload failed.');
    $proofPath='uploads/deposit_proofs/'.$fileName;
}
// Additional payment proofs entered on this New Payment page (single bill only).
if ($billMode==='single' && in_array($method,['UPI','Bank'],true)) {
    $extraAmounts=$_POST['extra_proof_amount']??[]; $extraRefs=$_POST['extra_reference_no']??[];
    $extraFiles=$_FILES['extra_proof_file']??null; $proofSum=round((float)$proofAmount,2); $proofLimit=$isSplitPayment?round((float)$proofAmount,2):round((float)$amt,2); $seenRefs=[strtoupper(preg_replace('/[^A-Z0-9]/i','',$referenceNo))=>true];
    if(!is_array($extraAmounts)||!is_array($extraRefs)) throw new Exception('Invalid additional proof fields.');
    foreach($extraAmounts as $i=>$rawAmount){
        $rawRef=trim((string)($extraRefs[$i]??'')); $rawAmount=trim((string)$rawAmount);
        $tmp=(string)($extraFiles['tmp_name'][$i]??''); $uploadError=(int)($extraFiles['error'][$i]??UPLOAD_ERR_NO_FILE);
        if($rawAmount==='' && $rawRef==='' && $uploadError===UPLOAD_ERR_NO_FILE) continue;
        $extraAmount=filter_var($rawAmount,FILTER_VALIDATE_FLOAT);
        if($extraAmount===false||$extraAmount<=0) throw new Exception('Enter a valid amount for every additional proof.');
        $normRef=strtoupper(preg_replace('/[^A-Z0-9]/i','',$rawRef));
        if($method==='UPI' && ($normRef===''||strlen($normRef)<6)) throw new Exception('Enter the complete UTR / transaction ID for every additional proof.');
        if($normRef!==''){ if(isset($seenRefs[$normRef])) throw new Exception('The same UTR was entered more than once in this bill.'); $seenRefs[$normRef]=true; }
        $proofSum=round($proofSum+(float)$extraAmount,2); if($proofSum>$proofLimit+0.001) throw new Exception('Total Bank/UPI proof amounts cannot exceed the electronic payment amount of ₹'.number_format((float)$proofLimit,2).'.');
        if($uploadError!==UPLOAD_ERR_OK||!is_uploaded_file($tmp)) throw new Exception('Upload a receipt for every additional proof.');
        if((int)($extraFiles['size'][$i]??0)>5*1024*1024) throw new Exception('Each payment proof must be 5 MB or smaller.');
        $mime=(new finfo(FILEINFO_MIME_TYPE))->file($tmp); $allowedExtra=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','application/pdf'=>'pdf']; if(!isset($allowedExtra[$mime])) throw new Exception('Each proof must be JPG, PNG, WEBP or PDF.');
        if($rawRef!==''){ $dup=$pdo->prepare("SELECT receipt_no FROM payments WHERE method IN ('UPI','Bank') AND LOWER(TRIM(reference_no))=LOWER(TRIM(?)) UNION ALL SELECT CAST(payment_id AS CHAR) FROM payment_proofs WHERE LOWER(TRIM(reference_no))=LOWER(TRIM(?)) LIMIT 1");$dup->execute([$rawRef,$rawRef]);if($dup->fetchColumn()) throw new Exception('This UTR / transaction ID has already been used: '.e($rawRef)); }
        if(!defined('OCR_SPACE_API_KEY')||trim((string)OCR_SPACE_API_KEY)==='') throw new Exception('OCR API is not configured in config.php.'); if(!function_exists('curl_init')) throw new Exception('PHP cURL is not enabled.');
        $ch=curl_init('https://api.ocr.space/parse/image'); $fields=['apikey'=>(string)OCR_SPACE_API_KEY,'language'=>'eng','isOverlayRequired'=>'false','detectOrientation'=>'true','scale'=>'true','OCREngine'=>'2','file'=>new CURLFile($tmp,$mime,'additional-proof.'.$allowedExtra[$mime])]; if($mime==='application/pdf')$fields['filetype']='PDF'; curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$fields,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>45,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Expect:']]); $response=curl_exec($ch);$ce=curl_error($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);if($response===false||$ce!==''||$status<200||$status>=300)throw new Exception('OCR service connection failed while checking an additional proof.');$data=json_decode($response,true);if(!is_array($data)||!empty($data['IsErroredOnProcessing']))throw new Exception('OCR could not read an additional proof. Upload a clearer receipt.');$ocrText='';foreach(($data['ParsedResults']??[]) as $r)$ocrText.="\n".(string)($r['ParsedText']??'');$normText=strtoupper((string)preg_replace('/[^A-Z0-9]/i','',$ocrText));if($normRef!==''&&strpos($normText,$normRef)===false)throw new Exception(($method==='Bank'?'Bank reference does not match':'UTR / transaction ID does not match').' additional proof #'.((int)$i+1).'.');
        $candidates=[];$patterns=['/(?:₹|INR\s*|Rs\.?\s*)\s*([0-9][0-9,]*(?:\.[0-9]{1,2})?)/iu','/(?:amount\s*(?:paid|sent|transferred|debited|received)|transaction\s*amount|paid\s*amount|total\s*amount|payment\s*amount)\s*[:\-]?\s*(?:₹|INR\s*|Rs\.?\s*)?([0-9][0-9,]*(?:\.[0-9]{1,2})?)/iu'];foreach($patterns as $pat)if(preg_match_all($pat,$ocrText,$mm))foreach($mm[1] as $v){$v=(float)str_replace(',','',$v);if($v>0)$candidates[]=round($v,2);}if(preg_match_all('/(?<![A-Z0-9])([0-9]{1,3}(?:,[0-9]{3})+(?:\.[0-9]{1,2})?|[0-9]{1,9}(?:\.[0-9]{1,2})?)(?![A-Z0-9])/i',$ocrText,$mm))foreach($mm[1] as $v){$v=(float)str_replace(',','',$v);if($v>0)$candidates[]=round($v,2);}if(!in_array(round((float)$extraAmount,2),array_values(array_unique($candidates,SORT_REGULAR)),true))throw new Exception('Additional proof amount does not match the amount read by OCR (proof #'.((int)$i+1).').');
        $uploadDir=__DIR__.'/uploads/deposit_proofs';if(!is_dir($uploadDir)&&!mkdir($uploadDir,0755,true)&&!is_dir($uploadDir))throw new Exception('Could not create deposit proof folder.');$fileName='proof_'.bin2hex(random_bytes(16)).'.'.$allowedExtra[$mime];if(!move_uploaded_file($tmp,$uploadDir.'/'.$fileName))throw new Exception('Additional proof upload failed.');$additionalProofs[]=['amount'=>round((float)$extraAmount,2),'reference_no'=>$rawRef,'proof_path'=>'uploads/deposit_proofs/'.$fileName];
    }
}
save_debug_stage('Payment verification completed; preparing database save');
// Receipt counter table must exist before the payment transaction starts.
// This keeps the existing save logic intact while avoiding CREATE TABLE inside a transaction.
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS branch_receipt_counters (branch_id INT NOT NULL PRIMARY KEY, last_number INT NOT NULL DEFAULT 0) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (Throwable $counterSchemaError) {
    throw new Exception('Could not prepare the bill-number counter table: '.$counterSchemaError->getMessage());
}
save_debug_stage('Starting database transaction'); $pdo->beginTransaction();$s=$pdo->prepare('SELECT branch_code FROM branches WHERE id=? AND active=1');$s->execute([$bid]);$branch=$s->fetch();if(!$branch)throw new Exception('Branch missing');
if($billMode==='single'&&!$cid){$existing=false; $normalizedPhone=normalize_customer_phone($phone); if($normalizedPhone!==''){ $s=$pdo->prepare('SELECT id,phone FROM customers WHERE branch_id=? ORDER BY id ASC'); $s->execute([$bid]); foreach($s->fetchAll(PDO::FETCH_ASSOC) as $row){ if(normalize_customer_phone($row['phone']??'')===$normalizedPhone){$existing=$row; break;} } } if($existing){$cid=(int)$existing['id'];}else{$code='TMP'.bin2hex(random_bytes(8));$s=$pdo->prepare('INSERT INTO customers(customer_code,customer_name,phone,email,address,branch_id) VALUES(?,?,?,?,?,?)');$s->execute([$code,$name,$phone,$email,$address,$bid]);$cid=(int)$pdo->lastInsertId();$s=$pdo->prepare('UPDATE customers SET customer_code=? WHERE id=?');$s->execute([customer_display_code($cid),$cid]);}$billItems=[['customer_id'=>$cid,'amount'=>(float)$amt]];}
// Scheme is selected per customer in multi-customer mode; single-customer mode keeps the existing scheme selector.
$counterStmt=$pdo->prepare('INSERT IGNORE INTO branch_receipt_counters(branch_id,last_number) VALUES(?,0)');$counterStmt->execute([$bid]);$counterLock=$pdo->prepare('SELECT last_number FROM branch_receipt_counters WHERE branch_id=? FOR UPDATE');$counterLock->execute([$bid]);$counterLock->fetchColumn();/* Derive next bill number from bills that still exist. If the latest bill was deleted, its number becomes available again. Branch row is already locked above to serialize bill creation. */$maxReceiptStmt=$pdo->prepare("SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(receipt_no,'/',-1) AS UNSIGNED)),0) FROM payments WHERE branch_id=? AND receipt_no LIKE 'AVG/%' AND SUBSTRING_INDEX(receipt_no,'/',-1) REGEXP '^[0-9]+$'");$maxReceiptStmt->execute([$bid]);$next=(int)$maxReceiptStmt->fetchColumn();
// Build the payment INSERT from the columns that actually exist in the local database.
// Older XAMPP databases may not have every newer optional column (especially
// gold_month_count). The previous hard-coded INSERT then failed before the bill
// could be committed. Required legacy columns are still enforced; optional fields
// are inserted only when their columns exist. No OCR/UTR/payment rules are changed.
$paymentColumnsNow=$pdo->query("SHOW COLUMNS FROM payments")->fetchAll(PDO::FETCH_COLUMN);
$requiredPaymentColumns=['receipt_no','branch_id','customer_id','scheme_id','amount','method','received_by'];
foreach($requiredPaymentColumns as $requiredCol){if(!in_array($requiredCol,$paymentColumnsNow,true))throw new Exception('Required payments table column is missing: '.$requiredCol.'. Import/update the payments table before saving a bill.');}
$createdIds=[];
foreach($billItems as $item){$customerId=(int)$item['customer_id'];$billAmount=round((float)$item['amount'],2);$itemSchemeId=(int)($item['scheme_id']??$sid);if($itemSchemeId<1)throw new Exception('Please select a scheme for every customer bill.');$schemeStmt=$pdo->prepare('SELECT id,scheme_name FROM schemes WHERE id=? AND active=1');$schemeStmt->execute([$itemSchemeId]);$selectedScheme=$schemeStmt->fetch(PDO::FETCH_ASSOC);if(!$selectedScheme)throw new Exception('One selected scheme is missing or inactive. Please select the schemes again.');$itemSchemeNameLower=mb_strtolower(trim((string)($selectedScheme['scheme_name']??'')));$itemIsGoldMonthly=(stripos($itemSchemeNameLower,'monthly gold card')!==false);$itemGoldInstallment=round((float)($item['gold_monthly_installment']??5000),2);$itemGoldMonths=max(1,min(11,(int)($item['gold_months']??1)));$itemGoldCardId=max(0,(int)($item['gold_card_id']??0));$itemGoldNewCard=!empty($item['gold_new_card']);if($itemIsGoldMonthly){if(!valid_gold_monthly_installment($itemGoldInstallment))$itemGoldInstallment=5000.00;if($itemGoldCardId<1 && !$itemGoldNewCard && $customerId>0){$itemIsRenewalForSave=(stripos($itemSchemeNameLower,'renewal')!==false);if(!$itemIsRenewalForSave){$itemGoldNewCard=true;}else{throw new Exception('Select an existing Gold Monthly Card for Renewal.');}}}$commissionCategory=so_commission_category_from_scheme((string)$selectedScheme['scheme_name']) ?? 'new_business';$billCollectionName=$collectionPersonName;$billPosition=$position;$billReportingAbmName=$reportingAbmName;$billCollectionTeamId=$collectionTeamId;if($billMode==='multi'){$billCollectionName=trim((string)($item['collection_person_name']??''));$billPosition=trim((string)($item['collection_position']??''));$billCollectionTeamId=0;$billReportingAbmId=0;$billReportingAbmName='';foreach($staff as $person){if((int)$person['branch_id']===$bid&&mb_strtolower($person['full_name'])===mb_strtolower($billCollectionName)&&$person['position']===$billPosition){$billCollectionTeamId=(int)$person['id'];if($billPosition==='SO'&&!empty($person['reporting_abm_id'])){$billReportingAbmId=(int)$person['reporting_abm_id'];$billReportingAbmName=(string)($person['abm_name']??'');}break;}}if($billCollectionName===''||!in_array($billPosition,$positions,true)||!$billCollectionTeamId)throw new Exception('Choose a valid managed collection person and position for every customer bill.');if($billPosition==='SO'&&$billReportingAbmName==='')throw new Exception('An SO in one of the customer rows has no Reporting ABM assigned. Update ABM / SO Directory first.');}if($billMode==='multi'){if(!empty($item['new_customer'])){$newName=trim((string)$item['name']);$newPhone=trim((string)$item['phone']);$existingNew=false; $normalizedPhone=normalize_customer_phone($newPhone); if($normalizedPhone!==''){ $findNew=$pdo->prepare('SELECT id,phone FROM customers WHERE branch_id=? ORDER BY id ASC'); $findNew->execute([$bid]); foreach($findNew->fetchAll(PDO::FETCH_ASSOC) as $row){ if(normalize_customer_phone($row['phone']??'')===$normalizedPhone){$existingNew=(int)$row['id']; break;} } } if($existingNew){$customerId=(int)$existingNew;}else{$newCode='TMP'.bin2hex(random_bytes(8));$newCustomerStmt=$pdo->prepare('INSERT INTO customers(customer_code,customer_name,phone,email,address,branch_id) VALUES(?,?,?,?,?,?)');$newCustomerStmt->execute([$newCode,$newName,$newPhone,(string)$item['email'],(string)$item['address'],$bid]);$customerId=(int)$pdo->lastInsertId();$newCustomerCode=$pdo->prepare('UPDATE customers SET customer_code=? WHERE id=?');$newCustomerCode->execute([customer_display_code($customerId),$customerId]);}}else{$checkCustomer=$pdo->prepare('SELECT id FROM customers WHERE id=? AND branch_id=? LIMIT 1');$checkCustomer->execute([$customerId,$bid]);if(!$checkCustomer->fetchColumn())throw new Exception('One selected customer does not belong to the selected branch. Please select a customer from this branch.');}}
if($itemIsGoldMonthly){
    // Gold Monthly Card is handled per customer row, including Multiple Customer Bills.
    // Existing card = continue that card's 11-month calendar; Create New Card = new calendar.
    if($itemGoldCardId>0 && !$itemGoldNewCard){
        $resolvedCardId=gold_get_or_create_card($pdo,$customerId,$bid,$itemSchemeId,$itemGoldInstallment,$itemGoldCardId,$billDate);
    } else {
        $resolvedCardId=gold_get_or_create_card($pdo,$customerId,$bid,$itemSchemeId,$itemGoldInstallment,null,$billDate);
    }
    $itemGoldCardId=(int)$resolvedCardId;
}
$next++;$counterUpdate=$pdo->prepare('UPDATE branch_receipt_counters SET last_number=? WHERE branch_id=?');$counterUpdate->execute([$next,$bid]);$receiptCode=preg_replace('/^AVG/i','',(string)$branch['branch_code']);$receipt='AVG/'.$receiptCode.'/'.str_pad((string)$next,3,'0',STR_PAD_LEFT);$billReportingAbmIdForInsert = ($billMode==='multi') ? (int)($billReportingAbmId ?? 0) : (int)$reportingAbmId; $storedAmount=$isSplitPayment ? round((float)$proofAmount,2) : $billAmount;$storedTotalBill=$isSplitPayment ? round((float)$amt,2) : $billAmount;$storedCashPending=$isSplitPayment ? max(0,round((float)$cashPendingAmount,2)) : (($method==='Cash') ? $billAmount : 0);$storedCashComponent=$isSplitPayment ? $storedCashPending : (($method==='Cash') ? $billAmount : 0);$storedElectronicComponent=$isSplitPayment ? round((float)$proofAmount,2) : (($method==='Cash') ? 0 : $billAmount);$storedCashStatus=$isSplitPayment ? ($storedCashPending>0?'pending':'none') : (($method==='Cash')?'pending':'none');
$paymentInsertValues=[
'receipt_no'=>$receipt,'branch_id'=>$bid,'customer_id'=>$customerId,'scheme_id'=>$itemSchemeId,'bill_date'=>$billDate,
'amount'=>$storedAmount,'method'=>$method,'payment_status'=>$paymentStatus,'approved_by'=>$approvedBy,'approved_at'=>$approvedAt,
'reference_no'=>$referenceNo,'deposit_proof'=>$proofPath,'notes'=>trim($_POST['notes']??''),'received_by'=>$_SESSION['uid'],
'collection_person_id'=>$billCollectionTeamId ?: null,'collection_person_name'=>$billCollectionName,'collection_position'=>$billPosition,
'reporting_abm_user_id'=>$billReportingAbmIdForInsert ?: null,'reporting_abm_name'=>$billReportingAbmName ?: null,
'collection_reference'=>$collectionRef,'commission_category'=>$commissionCategory,'total_bill_amount'=>$storedTotalBill,
'cash_pending_amount'=>$storedCashPending,'cash_component_amount'=>$storedCashComponent,'electronic_component_amount'=>$storedElectronicComponent,
'cash_status'=>$storedCashStatus,'gold_month_count'=>($itemIsGoldMonthly?$itemGoldMonths:1),'gold_monthly_installment'=>($itemIsGoldMonthly?$itemGoldInstallment:5000.00),'gold_card_id'=>($itemIsGoldMonthly?$itemGoldCardId:null)
];
$insertColumns=[];$insertParams=[];$insertValues=[];
foreach($paymentInsertValues as $column=>$value){if(in_array($column,$paymentColumnsNow,true)){$insertColumns[]='`'.$column.'`';$insertParams[]='?';$insertValues[]=$value;}}
$insert=$pdo->prepare('INSERT INTO payments ('.implode(',', $insertColumns).') VALUES ('.implode(',', $insertParams).')');
save_debug_stage('Inserting bill '.$receipt); $insert->execute($insertValues);$newId=(int)$pdo->lastInsertId();$createdIds[]=$newId;$landAutoResult=null;
if (stripos((string)$selectedScheme['scheme_name'], 'land saving') !== false && $paymentStatus === 'approved') {
    $landAutoResult = land_auto_enroll_from_payment($pdo, $bid, $customerId, $billAmount, $billDate, (int)($_SESSION['uid'] ?? 0), $newId);
    save_debug_stage('Land Saving automatic enrollment: '.json_encode($landAutoResult));
}
if (is_gold_coin_scheme($pdo, $itemSchemeId) && $paymentStatus === 'approved') {
    $goldCoinAutoResult = gold_coin_auto_enroll_from_payment($pdo, $bid, $customerId, $billAmount, $billDate, (int)($_SESSION['uid'] ?? 0), $newId);
    save_debug_stage('Gold Coin Saving automatic enrollment: '.json_encode($goldCoinAutoResult));
}if($itemIsGoldMonthly&&$paymentStatus==='approved'){ save_debug_stage('Allocating Gold Monthly months'); allocate_gold_months($pdo,$newId,$customerId,$bid,$itemSchemeId,$billDate,$billAmount,$itemGoldMonths,$itemGoldInstallment); save_debug_stage('Gold Monthly allocation completed'); }if($billMode==='single'&&in_array($method,['UPI','Bank'],true)&&$proofPath){insert_payment_proof_compatible($pdo,$newId,round((float)$proofAmount,2),$method,$referenceNo,$proofPath,(int)($_SESSION['uid']??0));}if($billMode==='single'&&in_array($method,['UPI','Bank'],true)&&$additionalProofs){foreach($additionalProofs as $extraProof){insert_payment_proof_compatible($pdo,$newId,(float)$extraProof['amount'],$method,$extraProof['reference_no'],$extraProof['proof_path'],(int)($_SESSION['uid']??0));}}}
save_debug_stage('Bill INSERT completed; committing transaction'); $pdo->commit(); save_debug_stage('TRANSACTION COMMITTED — bill is saved');
// IMPORTANT: On XAMPP/Apache fastcgi_finish_request() is normally unavailable.
// Flushing output does not end the request, so secondary bookkeeping could keep
// the browser stuck on the processing banner. The bill is already committed;
// return success immediately and run secondary work only after the response.
// The payment transaction is already committed above.
// Do NOT run commission/FCM work inside register_shutdown_function().
// On XAMPP/Apache that shutdown work can keep the HTTP response open and
// leave the browser stuck on "SAVE REQUEST RECEIVED BY PHP — processing..."
// even though the INSERT has already completed.
//
// Queue the secondary work in the authenticated session and let the success
// page trigger it in a separate request. This changes only the post-save
// response flow; OCR/UTR validation, payment validation, INSERT logic,
// Gold Monthly allocation and cash-approval rules remain unchanged.
$postSaveToken = bin2hex(random_bytes(24));
$_SESSION['agilavetri_post_save_jobs'][$postSaveToken] = [
    'created_ids' => array_values(array_map('intval', $createdIds)),
    'is_split' => (bool)$isSplitPayment,
    'cash_pending' => (float)$cashPendingAmount,
    'method' => (string)$method,
    'amount' => (float)$amt,
    'branch_id' => (int)$bid,
    'branch_code' => (string)($branch['branch_code'] ?? ''),
    'receipt' => (string)($receipt ?? ''),
    'created_at' => time(),
];
// Keep the queue small and remove stale jobs.
foreach ($_SESSION['agilavetri_post_save_jobs'] as $jobKey => $jobData) {
    if (!is_array($jobData) || ((int)($jobData['created_at'] ?? 0) < time() - 1800)) {
        unset($_SESSION['agilavetri_post_save_jobs'][$jobKey]);
    }
}
session_write_close();

$receiptUrl='receipt.php?id='.(int)$createdIds[0].(count($createdIds)>1?'&group='.rawurlencode(implode(',', $createdIds)): '');
$receiptUrl .= '&post_save_job='.rawurlencode($postSaveToken);

// The bill is already committed. Navigate directly to the receipt so the user
// never remains on the New Payment form after a successful save.
// receipt.php triggers the queued commission/notification work separately.
while (ob_get_level()>0) @ob_end_clean();
header('Location: '.$receiptUrl, true, 303);
exit;
}catch(Throwable $e){ save_debug_stage('SAVE ERROR: '.$e->getMessage()); if($pdo->inTransaction())$pdo->rollBack();$err=$e->getMessage() ?: 'Payment could not be saved. Check the branch/database setup.';}}
if (!function_exists('customerTextSafe')) {
    function customerTextSafe(array $c): string {
        return (string)($c['code'] ?? '') . ' — ' . (string)($c['name'] ?? '') . (!empty($c['phone']) ? ' — ' . (string)$c['phone'] : '');
    }
}
$formBranchId = is_main_admin() ? (int)($_POST['branch_id'] ?? 0) : (int)($_SESSION['branch_id'] ?? 0);
$formBillMode = (($_POST['bill_mode'] ?? 'single') === 'multi') ? 'multi' : 'single';
$formMode = (($_POST['mode'] ?? 'new') === 'old') ? 'old' : 'new';
$formCustomerId = (int)($_POST['customer_id'] ?? 0);
$formCustomerLabel = '';
if ($formCustomerId > 0) {
    foreach ($customerSearchData as $customerRow) {
        if ((int)$customerRow['id'] === $formCustomerId) {
            $formCustomerLabel = customerTextSafe($customerRow);
            break;
        }
    }
}
$formCollectionPerson = trim((string)($_POST['collection_person_name'] ?? ''));
$formCollectionPosition = trim((string)($_POST['collection_position'] ?? ''));
$formReportingAbm = trim((string)($_POST['reporting_abm_display'] ?? ''));
$formMethod = (string)($_POST['method'] ?? 'Cash');
$formSchemeId = (int)($_POST['scheme_id'] ?? 0);
$formGoldCardId = (int)($_POST['gold_card_id'] ?? 0);
$formGoldNewCard = ((string)($_POST['gold_new_card'] ?? '') === '1');
// Server-side Gold Monthly card recovery for the selected existing customer.
// This makes Renewal cards visible even if the browser-side AJAX call is unavailable.
$formGoldCards = [];
if ($formCustomerId > 0) {
    try {
        ensure_gold_card_schema($pdo);
        $gcq = $pdo->prepare('SELECT id, card_number, customer_id, branch_id, scheme_id, monthly_amount, status FROM gold_monthly_cards WHERE customer_id=? ORDER BY id ASC');
        $gcq->execute([$formCustomerId]);
        $formGoldCards = $gcq->fetchAll(PDO::FETCH_ASSOC);
        if (!$formGoldCards) {
            $lq = $pdo->prepare("SELECT p.id,p.customer_id,p.branch_id,p.scheme_id,p.amount,COALESCE(p.gold_monthly_installment,0) AS monthly_amount,COALESCE(p.gold_month_count,1) AS month_count,COALESCE(p.bill_date,DATE(p.paid_at),CURRENT_DATE) AS bill_date,COALESCE(p.gold_card_id,0) AS linked_card_id FROM payments p INNER JOIN schemes s ON s.id=p.scheme_id WHERE p.customer_id=? AND LOWER(TRIM(COALESCE(s.scheme_name,''))) LIKE '%monthly gold card%' ORDER BY p.id ASC");
            $lq->execute([$formCustomerId]);
            foreach ($lq->fetchAll(PDO::FETCH_ASSOC) as $lr) {
                $monthly=(float)$lr['monthly_amount'];
                if (!valid_gold_monthly_installment($monthly)) { $mc=max(1,min(11,(int)$lr['month_count'])); $monthly=round((float)$lr['amount']/$mc,2); }
                if (!valid_gold_monthly_installment($monthly)) continue;
                $legacyCardId=(int)$lr['linked_card_id'];
                if ($legacyCardId<1) {
                    $legacyCardId=gold_get_or_create_card($pdo,(int)$formCustomerId,(int)$lr['branch_id'],(int)$lr['scheme_id'],$monthly,null,(string)$lr['bill_date']);
                    try { $pdo->prepare('UPDATE payments SET gold_card_id=? WHERE id=? AND (gold_card_id IS NULL OR gold_card_id=0)')->execute([$legacyCardId,(int)$lr['id']]); } catch (Throwable $ignoreLegacyLink) {}
                }
            }
            $gcq->execute([$formCustomerId]);
            $formGoldCards = $gcq->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Throwable $goldCardLoadError) { $formGoldCards=[]; }
}
$formAmount = (string)($_POST['amount'] ?? '');
$formProofAmount = (string)($_POST['proof_amount'] ?? '');
$title='New Payment';require 'header.php';?><section class="card payment-card"><h1>New Payment & Bill</h1><?php if($_SERVER['REQUEST_METHOD']==='POST' && $err===''): ?>
<?php
$saveDiagLines = is_file(__DIR__.'/payment_save_debug.log') ? @file(__DIR__.'/payment_save_debug.log', FILE_IGNORE_NEW_LINES) : [];
$saveDiagLast = trim((string)($_SESSION['agilavetri_last_save_stage'] ?? ''));
if ($saveDiagLast === '') $saveDiagLast = $saveDiagLines ? (string)end($saveDiagLines) : 'No save stage was recorded.';
?>
<div id="save-processing-banner" style="display:block;background:#fff7ed;color:#9a3412;border:1px solid #fdba74;padding:12px;border-radius:8px;margin:12px 0;font-weight:700;">
Save did not complete. Last recorded save stage: <code><?=e($saveDiagLast)?></code>
</div>
<?php endif; ?><p class="error" role="alert" style="<?= $err!=='' ? 'display:block;background:#fee2e2;color:#991b1b;border:1px solid #fecaca;padding:12px;border-radius:8px;margin:12px 0;' : 'display:none;' ?>"><?=e($err)?></p><form id="payment-form" method="post" enctype="multipart/form-data" novalidate><input type="hidden" name="csrf" value="<?=e(csrf())?>"><?php if(is_main_admin()):?><label>Branch<select name="branch_id" required><option value="">Select branch</option><?php foreach($branches as $b):?><option value="<?=$b['id']?>" <?=((int)$b['id']===$formBranchId?'selected':'')?>><?=e($b['branch_name'].' ('.$b['branch_code'].')')?></option><?php endforeach?></select></label><?php else:?><p><b>Branch:</b> <?=e($_SESSION['branch_name'].' ('.$_SESSION['branch_code'].')')?></p><?php endif?><label class="bill-date-field" style="margin-top:12px">Bill Date *<input type="date" name="bill_date" id="bill_date" value="<?=e($_POST['bill_date']??date('Y-m-d'))?>" max="<?=e(date('Y-m-d'))?>" required><small class="hint">Select the actual date on which the customer made the payment. Past dates are allowed.</small></label><div class="choice-row"><label><input type="radio" name="bill_mode" value="single" <?=$formBillMode==='single'?'checked':''?> onchange="toggleBillMode()"> Single customer bill</label><label><input type="radio" name="bill_mode" value="multi" <?=$formBillMode==='multi'?'checked':''?> onchange="toggleBillMode()"> Multiple customer bills</label></div><div id="single-customer"><div class="choice-row"><label><input type="radio" name="mode" value="new" <?=$formMode==='new'?'checked':''?> onchange="toggleMode()"> New customer</label><label><input type="radio" name="mode" value="old" <?=$formMode==='old'?'checked':''?> onchange="toggleMode()"> Existing customer</label></div><div id="new"><h2>Customer details</h2><label>Customer name *<input name="customer_name" id="customer_name" value="<?=e($_POST['customer_name'] ?? '')?>" required></label><label>Mobile<input name="phone" id="phone" value="<?=e($_POST['phone'] ?? '')?>"></label><label>Email<input name="email" type="email" value="<?=e($_POST['email'] ?? '')?>"></label><label>Address<textarea name="address"><?=e($_POST['address'] ?? '')?></textarea></label></div><div id="old" hidden><label>Customer *<div class="customer-search" data-customer-search="single"><input type="text" id="customer_search" class="customer-search-input" value="<?=e($formCustomerLabel)?>" placeholder="🔍 Search by Customer ID, name or mobile..." autocomplete="off" disabled><input type="hidden" name="customer_id" id="customer_id" value="<?=($formCustomerId>0?(int)$formCustomerId:'')?>" disabled><div class="customer-search-results" id="customer_search_results" hidden></div></div><small class="customer-search-hint">Type at least 1 character to quickly find a customer.</small></label></div><label id="single-scheme-field">Scheme *<select name="scheme_id" id="single_scheme_id"><option value="">Select scheme</option><?php foreach($schemes as $s):?><option value="<?=$s['id']?>" <?=((int)$s['id']===$formSchemeId?'selected':'')?>><?=e($s['scheme_name'])?></option><?php endforeach?></select></label><div id="gold-month-options" hidden style="border:1px solid #f0c36a;border-radius:10px;padding:12px;margin:10px 0;background:#fffbeb"><b>Gold Monthly Card</b><small class="hint" style="display:block;margin:5px 0">Choose an existing Gold Card for this customer, or create a new card. Each card has its own 11-month payment calendar. Customers can choose ₹1,000 to ₹5,000 per month.</small><label>Gold Card Number<select name="gold_card_id" id="gold_card_id"><option value="">Select Gold Card</option><?php foreach($formGoldCards as $gc): ?><option value="<?= (int)$gc['id'] ?>" data-monthly="<?=e((string)$gc['monthly_amount'])?>" <?=($formGoldCardId===(int)$gc['id'])?'selected':''?>><?=e((string)$gc['card_number'])?> — ₹<?=number_format((float)$gc['monthly_amount'],0)?>/month</option><?php endforeach; ?><option value="0">＋ Create New Card</option></select></label><input type="hidden" name="gold_new_card" id="gold_new_card" value="<?= $formGoldNewCard ? '1':'0' ?>"><div id="gold-card-auto-preview" hidden style="margin:8px 0;padding:12px;border-radius:10px;background:#eef6ff;border:1px solid #b7d8ff"><b style="display:block;font-size:11px;color:#5b6b82">NEW CARD NUMBER</b><strong id="gold-card-auto-number" style="display:block;font-size:18px;color:#1457a6;margin-top:3px"></strong><small style="display:block;margin-top:4px;color:#64748b">This card number will be permanently assigned when the bill is saved.</small></div><label>Monthly Scheme Amount<select name="gold_monthly_installment" id="gold_monthly_installment"><?php $selectedGoldInstallment=(float)($_POST['gold_monthly_installment']??5000); foreach([1000,2000,3000,4000,5000] as $gi): ?><option value="<?=$gi?>" <?=abs($selectedGoldInstallment-$gi)<0.01?'selected':''?>>₹<?=number_format($gi,0)?> per month</option><?php endforeach; ?></select></label><label>Payment Months<select name="gold_months" id="gold_months"><?php $selectedGoldMonths=max(1,min(11,(int)($_POST['gold_months']??1))); for($gm=1;$gm<=11;$gm++): ?><option value="<?=$gm?>" <?=$selectedGoldMonths===$gm?'selected':''?>><?=$gm?> Month<?=($gm>1?'s':'')?></option><?php endfor; ?></select></label><div class="hint" id="gold-total-preview">Total Bill Amount will be calculated from the monthly scheme amount × payment months.</div></div></div><div id="multi-customer" hidden>
<h2>Multiple Customer Bills</h2>
<p class="hint">Add each customer only when needed. For every bill, choose <b>New Customer</b> or <b>Existing Customer</b>.</p>
<div id="multi-rows">
<div class="multi-row">
  <div class="multi-row-head"><strong>Customer 1</strong><button type="button" class="remove-customer-row" title="Remove customer" hidden>×</button></div>
  <div class="multi-customer-type">
    <label class="type-option active"><input type="radio" name="multi_type_0" value="new" checked> <span>＋ New Customer</span></label>
    <label class="type-option"><input type="radio" name="multi_type_0" value="existing"> <span>Existing Customer</span></label>
  </div>
  <div class="multi-existing" hidden>
    <label>Existing Customer *<div class="customer-search" data-customer-search="multi"><input type="text" class="customer-search-input multi-customer-search-input" placeholder="🔍 Search ID, name or mobile..." autocomplete="off" disabled><input type="hidden" name="multi_customer_id[]" class="multi-customer-id" value="" disabled><div class="customer-search-results" hidden></div></div></label>
  </div>
  <div class="multi-new-customer">
    <label>Customer Name *<input name="multi_new_name[]" placeholder="Enter customer name" disabled></label>
    <label>Mobile<input name="multi_new_phone[]" placeholder="Enter mobile" disabled></label>
    <label>Email<input type="email" name="multi_new_email[]" placeholder="Email (optional)" disabled></label>
    <label>Address<textarea name="multi_new_address[]" placeholder="Enter address" disabled></textarea></label>
  </div>
  <div class="multi-row-fields">
    <label>Scheme *<select name="multi_scheme_id[]" required disabled><option value="">Select scheme</option><?php foreach($schemes as $s):?><option value="<?=$s['id']?>"><?=e($s['scheme_name'])?></option><?php endforeach?></select></label>
    <div class="multi-gold-card-box" hidden><label>Gold Card Number<select name="multi_gold_card_id[]" class="multi-gold-card-id" disabled><option value="">Select Gold Card</option><option value="0">＋ Create New Card</option></select></label><input type="hidden" name="multi_gold_new_card[]" class="multi-gold-new-card" value="0" disabled><div class="multi-gold-card-preview" hidden><strong>Auto Card Number:</strong> <span></span></div><label>Monthly Scheme Amount<select name="multi_gold_monthly_installment[]" class="multi-gold-installment" disabled><option value="">Select monthly amount</option><?php foreach([1000,2000,3000,4000,5000] as $gi):?><option value="<?=$gi?>">₹<?=number_format($gi,0)?> per month</option><?php endforeach?></select></label><label>Payment Months<select name="multi_gold_months[]" class="multi-gold-months" disabled><?php for($gm=1;$gm<=11;$gm++):?><option value="<?=$gm?>"><?=$gm?> Month<?=($gm>1?'s':'')?></option><?php endfor?></select></label></div>
    <label>Bill Amount (₹) *<input type="number" name="multi_amount[]" min="0.01" step="0.01" placeholder="Enter amount" disabled></label>
    <label>Collection Person *<input name="multi_collection_person_name[]" list="collection-person-list" placeholder="Choose collection person" disabled required autocomplete="off"></label>
    <label>Position *<select name="multi_collection_position[]" disabled required><option value="">Select position</option><?php foreach($positions as $p):?><option value="<?=e($p)?>" <?=($formCollectionPosition===$p?'selected':'')?>><?=e($p)?></option><?php endforeach?></select></label>
    <label>Reporting ABM<input name="multi_reporting_abm_display[]" value="" readonly disabled placeholder="Auto-filled for SO"></label>
  </div>
</div>
</div>
<button type="button" id="add-customer-row" class="secondary-button">＋ Add Another Customer</button>
<div class="multi-total-box"><span>Combined Total</span><strong>₹<span id="multi-total">0.00</span></strong></div>
</div><div id="shared-collection-details"><hr><h2>Collection details</h2><label>Collection person name *<div class="collection-person-search"><input name="collection_person_name" id="collection_person_name" value="<?=e($formCollectionPerson)?>" placeholder="Type or select collection person" autocomplete="off" required><div class="collection-person-results" id="collection-person-results" hidden></div></div><datalist id="collection-person-list"></datalist></label><label>Position *<select name="collection_position" id="collection_position" required><option value="">Select position</option><?php foreach($positions as $p):?><option value="<?=e($p)?>"><?=e($p)?></option><?php endforeach?></select></label><label>Reporting ABM (automatic)<input id="reporting_abm_display" value="<?=e($formReportingAbm)?>" readonly placeholder="Select an SO with an assigned ABM"></label><label>Collection reference (optional)<input name="collection_reference" maxlength="120"></label></div><hr><h2>Payment details</h2><label id="single-amount-label">Total Bill Amount (₹)<input type="number" name="amount" min=".01" step=".01" value="<?=e($formAmount)?>" required></label><label id="proof-amount-label">This Payment Proof Amount (₹)<input type="number" name="proof_amount" id="proof_amount" min=".01" step=".01" value="<?=e($formProofAmount)?>" placeholder="Amount shown on this transaction receipt"></label><label>Method<select name="method" id="payment_method" required><option value="Cash" <?=$formMethod==='Cash'?'selected':''?> >Cash</option><option value="UPI" <?=$formMethod==='UPI'?'selected':''?> >UPI</option><option value="Bank" <?=$formMethod==='Bank'?'selected':''?> >Bank</option><option value="Split" <?=$formMethod==='Split'?'selected':''?> >Split Payment (Bank/UPI + Cash)</option></select></label><div id="split-payment-section" hidden style="border:1px solid #cbd5e1;border-radius:10px;padding:12px;margin:10px 0;background:#f8fafc"><h3 style="margin:0 0 8px">Split Payment</h3><p class="hint">Example: Total Bill ₹3,00,000 → Bank/UPI ₹2,00,000 + Cash ₹1,00,000. OCR validates only the Bank/UPI proof amount. Cash remains pending for Main Admin approval.</p><label>Electronic Payment Type<select name="split_method" id="split_method"><option value="Bank">Bank</option><option value="UPI">UPI</option></select></label><label>Bank / UPI Amount (₹)<input type="number" name="split_electronic_amount" id="split_electronic_amount" min=".01" step=".01" placeholder="200000"></label><label>Cash Amount (₹)<input type="number" id="split_cash_amount" readonly placeholder="100000"></label></div><p class="hint" id="cash_pending_hint">Cash payments are saved as PENDING and require Main Admin approval after deposit confirmation.</p><label id="reference_label">UPI / Bank Transaction ID / UTR <span class="payment-required-mark" hidden>*</span><input name="reference_no" id="reference_no" maxlength="120" placeholder="Enter exact ID shown on receipt"></label><label id="proof_label">First Payment Proof (JPG, PNG, WEBP or PDF; max 5 MB) <span class="payment-required-mark" hidden>*</span><input type="file" name="deposit_proof" id="deposit_proof" accept="image/jpeg,image/png,image/webp,application/pdf"></label><div id="additional-proof-section" style="border:1px solid #cbd5e1;border-radius:10px;padding:14px;margin:12px 0;background:#f8fafc"><h3 style="margin-top:0">Additional Payment Proofs</h3><p class="hint">ஒவ்வொரு proof-க்கும் தனி Amount, UTR மற்றும் receipt upload செய்யவும். மொத்தம் Bill Amount-ஐ மீறக்கூடாது.</p><div id="additional-proof-rows"></div><button type="button" class="secondary-button" id="add-additional-proof">+ Add Payment Proof</button></div><label>Notes<input name="notes"></label><button type="submit">Save Payment & Generate Bill</button></form></section><script>function toggleMode(){let n=document.querySelector('[name=mode]:checked').value==='new';document.getElementById('new').hidden=!n;document.getElementById('old').hidden=n;document.getElementById('customer_name').disabled=!n;document.getElementById('customer_name').required=n;document.getElementById('phone').disabled=!n;document.querySelector('[name=email]').disabled=!n;document.querySelector('[name=address]').disabled=!n;const cid=document.getElementById('customer_id'),cs=document.getElementById('customer_search');cid.disabled=n;cid.required=!n;cs.disabled=n;cs.required=!n;if(n){cid.value='';cs.value='';const cardSel=document.getElementById('gold_card_id');const cardNew=document.getElementById('gold_new_card');if(cardSel){cardSel.innerHTML='<option value="0">＋ Create New Card</option>';cardSel.value='0';}if(cardNew)cardNew.value='1';closeCustomerResults(document.querySelector('[data-customer-search=single]'));}else{
  // Existing-customer mode: DO NOT rebuild/reset the Gold Card dropdown here.
  // This function is also called during form submit; resetting the select at
  // that moment removes the selected renewal card before the POST is sent.
  const cardSel=document.getElementById('gold_card_id');
  const cardNew=document.getElementById('gold_new_card');
  if(cardNew && cardSel && cardSel.value && cardSel.value!=='0') cardNew.value='0';
  setTimeout(()=>{if(!cs.value)cs.focus();},50);
}}
const customerSearchData = <?=json_encode($customerSearchData,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP|JSON_INVALID_UTF8_SUBSTITUTE) ?: '[]'?>;
function customerText(c){return `${c.code} — ${c.name}${c.phone?' — '+c.phone:''}`;}
function closeCustomerResults(box){if(!box)return;const r=box.querySelector('.customer-search-results');if(r)r.hidden=true;}
let goldCardLoadRequest=0;
async function loadGoldCardsForCustomer(customerId){
 const sel=document.getElementById('gold_card_id'), hidden=document.getElementById('gold_new_card'), scheme=document.getElementById('single_scheme_id');
 if(!sel||!hidden)return;
 const schemeText=(scheme?.options?.[scheme.selectedIndex]?.text||'').toLowerCase();
 const isGold=schemeText.includes('monthly gold card');
 const isRenewal=isGold && schemeText.includes('renewal');
 const isNewScheme=isGold && schemeText.includes('new') && !isRenewal;
 if(!isGold)return;
 const requestId=++goldCardLoadRequest;
 const previousSelected=String(sel.value||'');
 const serverCards=[...sel.options].filter(o=>o.value && o.value!=='0').map(o=>({id:o.value,card_number:o.textContent.split(' — ')[0],monthly_amount:o.dataset.monthly||''}));
 let nextCardNumber='';
 let cards=[];
 try{
   const branch=currentCollectionBranch();
   const res=await fetch('gold_monthly_cards.php?customer_id='+encodeURIComponent(customerId)+'&branch_id='+encodeURIComponent(branch)+'&_='+Date.now(),{credentials:'same-origin',cache:'no-store'});
   if(!res.ok) throw new Error('Gold card request failed');
   const data=await res.json();
   nextCardNumber=String(data.next_card_number||'');
   cards=Array.isArray(data.cards)?data.cards:[];
 }catch(e){
   // Keep the server-rendered card list if AJAX is unavailable.
   cards=serverCards;
 }
 if(requestId!==goldCardLoadRequest)return;
 // If the AJAX endpoint returned no cards, do not destroy cards already rendered by PHP.
 if(!cards.length && serverCards.length) cards=serverCards;
 sel.innerHTML='';
 const blank=document.createElement('option');
 blank.value='';
 blank.textContent='Select Gold Card';
 sel.appendChild(blank);
 cards.forEach(card=>{
   const o=document.createElement('option');
   o.value=String(card.id);
   o.textContent=String(card.card_number)+' — ₹'+Number(card.monthly_amount||0).toLocaleString('en-IN')+'/month';
   o.dataset.monthly=String(card.monthly_amount||'');
   sel.appendChild(o);
 });
 if(isRenewal){
   // Renewal always uses an existing card. Never offer Create New Card.
   hidden.value='0';
   if(cards.length){
     const preferred=previousSelected && [...sel.options].some(o=>o.value===previousSelected) ? previousSelected : '';
     sel.value=preferred;
     if(!sel.value) sel.selectedIndex=1;
   }else{
     const none=document.createElement('option');
     none.value='';
     none.textContent='No Gold Card found for this customer';
     sel.appendChild(none);
     sel.value='';
   }
   updateGoldCardPreview('');
   handleGoldCardSelection();
 }else{
   const create=document.createElement('option');
   create.value='0';
   create.textContent='＋ Create New Card'+(nextCardNumber?' ('+nextCardNumber+')':'');
   sel.appendChild(create);
   if(previousSelected && [...sel.options].some(o=>o.value===previousSelected)){
     sel.value=previousSelected;
     hidden.value=previousSelected==='0'?'1':'0';
   }else{
     sel.value='0';
     hidden.value='1';
   }
   updateGoldCardPreview(nextCardNumber);
 }
}
function updateGoldCardPreview(nextCardNumber){
 const box=document.getElementById('gold-card-auto-preview'), number=document.getElementById('gold-card-auto-number'), sel=document.getElementById('gold_card_id');
 if(!box||!number||!sel)return;
 if(sel.value==='0'){box.hidden=false;number.textContent=nextCardNumber||'Will be generated when saved';}
 else {box.hidden=true;number.textContent='';}
}
function handleGoldCardSelection(){
 const sel=document.getElementById('gold_card_id'), hidden=document.getElementById('gold_new_card'), inst=document.getElementById('gold_monthly_installment');
 if(!sel||!hidden)return;
 const opt=sel.options[sel.selectedIndex];
 if(sel.value==='0'){hidden.value='1';if(inst)inst.disabled=false;}
 else if(sel.value){hidden.value='0';const monthly=parseFloat(opt?.dataset?.monthly||'0');if(inst&&monthly){inst.value=String(Math.round(monthly));inst.disabled=true;}}
 else {hidden.value='0';if(inst)inst.disabled=false;}
 updateGoldCardPreview(sel.value==='0' ? ((opt?.textContent||'').match(/GMC\/[^)]+/)||[])[0]||'' : '');
 updateGoldMonthOptions();
}
function selectCustomerResult(box,c){const input=box.querySelector('.customer-search-input');const hidden=box.querySelector('input[type="hidden"]');input.value=customerText(c);hidden.value=c.id;closeCustomerResults(box);input.dispatchEvent(new Event('change',{bubbles:true}));if(box.dataset.customerSearch==='single'){loadGoldCardsForCustomer(c.id);}else{const row=box.closest('.multi-row');if(row)loadMultiGoldCards(row);}}
function renderCustomerResults(box,term=''){const results=box.querySelector('.customer-search-results');const q=term.trim().toLowerCase();const branch=currentCollectionBranch();results.replaceChildren();if(!branch){const empty=document.createElement('div');empty.className='customer-search-empty';empty.textContent='Select a branch first to search customers';results.appendChild(empty);results.hidden=false;return;}const matches=customerSearchData.filter(c=>c.branch_id===branch&&(!q||`${c.code} ${c.name} ${c.phone}`.toLowerCase().includes(q))).slice(0,40);if(!matches.length){const empty=document.createElement('div');empty.className='customer-search-empty';empty.textContent='No matching customer found in this branch';results.appendChild(empty);results.hidden=false;return;}matches.forEach(c=>{const item=document.createElement('button');item.type='button';item.className='customer-search-item';const top=document.createElement('strong');top.textContent=c.name||'Unnamed customer';const meta=document.createElement('span');meta.textContent=`${c.code}${c.phone?' • '+c.phone:''}`;item.append(top,meta);item.addEventListener('mousedown',e=>{e.preventDefault();selectCustomerResult(box,c);});results.appendChild(item);});results.hidden=false;}
function initCustomerSearch(box){if(!box||box.dataset.bound==='1')return;box.dataset.bound='1';const input=box.querySelector('.customer-search-input');const hidden=box.querySelector('input[type="hidden"]');input.addEventListener('input',()=>{hidden.value='';renderCustomerResults(box,input.value);});input.addEventListener('focus',()=>renderCustomerResults(box,input.value));input.addEventListener('keydown',e=>{if(e.key==='Escape')closeCustomerResults(box);});document.addEventListener('click',e=>{if(!box.contains(e.target))closeCustomerResults(box);});}
function initAllCustomerSearches(){document.querySelectorAll('[data-customer-search]').forEach(initCustomerSearch);}
function isMultiGoldScheme(row){
  const sel=row.querySelector('[name="multi_scheme_id[]"]');
  const text=(sel?.options?.[sel.selectedIndex]?.text||'').toLowerCase();
  return text.includes('monthly gold card');
}
function updateMultiGoldAmount(row){
  if(!isMultiGoldScheme(row)) return;
  const cardSel=row.querySelector('.multi-gold-card-id');
  const instSel=row.querySelector('.multi-gold-installment');
  const monthsSel=row.querySelector('.multi-gold-months');
  const amount=row.querySelector('[name="multi_amount[]"]');
  const selectedCard=cardSel?.value||'';
  const isExistingCard=selectedCard!=='' && selectedCard!=='0';
  if(instSel){
    instSel.disabled=isExistingCard;
    if(!isExistingCard && !instSel.value) instSel.value='1000';
  }
  const inst=parseFloat(instSel?.value||'0');
  const months=parseInt(monthsSel?.value||'1',10);
  if(amount && inst>0 && months>0) amount.value=(inst*months).toFixed(2);
  updateMultiTotal();
}
async function loadMultiGoldCards(row){
  const box=row.querySelector('.multi-gold-card-box');
  const cardSel=row.querySelector('.multi-gold-card-id');
  const newFlag=row.querySelector('.multi-gold-new-card');
  const preview=row.querySelector('.multi-gold-card-preview');
  const customerId=row.querySelector('.multi-customer-id')?.value||'';
  const scheme=row.querySelector('[name="multi_scheme_id[]"]');
  const schemeText=(scheme?.options?.[scheme.selectedIndex]?.text||'').toLowerCase();
  const isRenewal=schemeText.includes('monthly gold card') && schemeText.includes('renewal');
  if(!box||!cardSel||!newFlag) return;
  box.hidden=!isMultiGoldScheme(row);
  if(!isMultiGoldScheme(row)){
    cardSel.disabled=true; newFlag.disabled=true;
    if(preview) preview.hidden=true;
    return;
  }
  cardSel.disabled=false; newFlag.disabled=false;
  cardSel.innerHTML='<option value="">Select Gold Card</option>';
  if(!customerId || customerId==='new'){
    if(isRenewal){
      cardSel.value=''; newFlag.value='0';
      if(preview){preview.hidden=false;preview.querySelector('span').textContent='Renewal requires an existing Gold Card';}
    }else{
      const o=document.createElement('option');o.value='0';o.textContent='＋ Create New Card';cardSel.appendChild(o);
      cardSel.value='0'; newFlag.value='1';
      if(preview){preview.hidden=false;preview.querySelector('span').textContent='Will be generated when saved';}
    }
    updateMultiGoldAmount(row);
    return;
  }
  try{
    const branch=currentCollectionBranch();
    const res=await fetch('gold_monthly_cards.php?customer_id='+encodeURIComponent(customerId)+'&branch_id='+encodeURIComponent(branch)+'&_='+Date.now(),{credentials:'same-origin',cache:'no-store'});
    const data=await res.json();
    const cards=Array.isArray(data.cards)?data.cards:[];
    cards.forEach(c=>{
      const o=document.createElement('option');
      o.value=String(c.id);
      o.textContent=String(c.card_number)+(c.monthly_amount?' — ₹'+Number(c.monthly_amount).toLocaleString('en-IN')+'/month':'');
      o.dataset.monthly=String(c.monthly_amount||'');
      cardSel.appendChild(o);
    });
    if(isRenewal){
      cardSel.value='';
      newFlag.value='0';
      if(!cards.length){
        const none=document.createElement('option');none.value='';none.textContent='No Gold Card found for this customer';cardSel.appendChild(none);
        if(preview){preview.hidden=false;preview.querySelector('span').textContent='No existing card available for Renewal';}
      }else if(preview) preview.hidden=true;
    }else{
      const create=document.createElement('option');create.value='0';create.textContent='＋ Create New Card'+(data.next_card_number?' ('+data.next_card_number+')':'');cardSel.appendChild(create);
      cardSel.value='0';newFlag.value='1';
      if(preview){preview.hidden=false;preview.querySelector('span').textContent=String(data.next_card_number||'Will be generated when saved');}
    }
  }catch(e){
    if(isRenewal){
      cardSel.value='';newFlag.value='0';
      if(preview){preview.hidden=false;preview.querySelector('span').textContent='Unable to load existing Gold Cards';}
    }else{
      cardSel.innerHTML='<option value="0">＋ Create New Card</option>';cardSel.value='0';newFlag.value='1';
      if(preview){preview.hidden=false;preview.querySelector('span').textContent='Will be generated when saved';}
    }
  }
  updateMultiGoldAmount(row);
}
function updateMultiGoldUI(row){
  const box=row.querySelector('.multi-gold-card-box');
  if(!box) return;
  if(isMultiGoldScheme(row)) loadMultiGoldCards(row);
  else {
    box.hidden=true;
    row.querySelectorAll('.multi-gold-card-id,.multi-gold-installment,.multi-gold-months').forEach(el=>el.disabled=true);
    const nf=row.querySelector('.multi-gold-new-card');if(nf)nf.disabled=true;
  }
}
function setMultiType(row,type){const isNew=type==='new';const existing=row.querySelector('.multi-existing');const fresh=row.querySelector('.multi-new-customer');const searchInput=row.querySelector('.multi-customer-search-input');const hiddenCustomer=row.querySelector('.multi-customer-id');if(existing)existing.hidden=isNew;if(fresh)fresh.hidden=!isNew;if(searchInput&&hiddenCustomer){searchInput.disabled=isNew;searchInput.required=!isNew;/* Keep the hidden customer field enabled so every row is submitted. New rows use the sentinel value "new". */hiddenCustomer.disabled=false;hiddenCustomer.required=!isNew;if(isNew){searchInput.value='';hiddenCustomer.value='new';closeCustomerResults(searchInput.closest('[data-customer-search]'));}else if(hiddenCustomer.value==='new'){hiddenCustomer.value='';}}row.querySelectorAll('.multi-new-customer input,.multi-new-customer textarea').forEach(el=>{el.disabled=!isNew||document.querySelector('[name=bill_mode]:checked')?.value!=='multi';el.required=isNew&&el.name==='multi_new_name[]';});row.querySelector('[name="multi_scheme_id[]"]').disabled=false;row.querySelector('[name="multi_amount[]"]').disabled=false;row.querySelector('[name="multi_collection_person_name[]"]').disabled=false;row.querySelector('[name="multi_collection_position[]"]').disabled=false;const abm=row.querySelector('[name="multi_reporting_abm_display[]"]');if(abm)abm.disabled=false;row.querySelectorAll('.type-option').forEach(o=>o.classList.toggle('active',o.querySelector('input').checked));}
function updateMultiRow(row){const multi=document.querySelector('[name=bill_mode]:checked').value==='multi';row.querySelectorAll('input,select,textarea').forEach(el=>{if(el.type==='radio')el.disabled=!multi;});const checked=row.querySelector('input[type=radio][name^="multi_type_"]:checked');setMultiType(row,checked?checked.value:'new');if(!multi){row.querySelectorAll('input,select,textarea').forEach(el=>el.disabled=true);}}
function bindMultiRow(row,index){row.querySelectorAll('input[type=radio]').forEach(r=>r.addEventListener('change',()=>{setMultiType(row,r.value);updateMultiGoldUI(row);updateMultiTotal();}));const schemeSel=row.querySelector('[name="multi_scheme_id[]"]');if(schemeSel)schemeSel.addEventListener('change',()=>{updateMultiGoldUI(row);const inst=row.querySelector('.multi-gold-installment');if(inst&&isMultiGoldScheme(row)&&!inst.value)inst.value='1000';updateMultiGoldAmount(row);});const cardSel=row.querySelector('.multi-gold-card-id');if(cardSel)cardSel.addEventListener('change',()=>{const nf=row.querySelector('.multi-gold-new-card');const opt=cardSel.options[cardSel.selectedIndex];if(nf)nf.value=cardSel.value==='0'?'1':'0';const inst=row.querySelector('.multi-gold-installment');if(inst&&cardSel.value&&cardSel.value!=='0'&&opt?.dataset?.monthly){inst.value=String(Math.round(parseFloat(opt.dataset.monthly)));inst.disabled=true;}else if(inst)inst.disabled=false;const preview=row.querySelector('.multi-gold-card-preview');if(preview)preview.hidden=cardSel.value!=='0';updateMultiGoldAmount(row);});row.querySelectorAll('.multi-gold-installment,.multi-gold-months').forEach(el=>el.addEventListener('change',()=>updateMultiGoldAmount(row)));const remove=row.querySelector('.remove-customer-row');if(remove)remove.addEventListener('click',()=>{if(document.querySelectorAll('#multi-rows .multi-row').length>1){row.remove();renumberMultiRows();updateMultiTotal();}});updateMultiRow(row);updateMultiGoldUI(row);}
function renumberMultiRows(){document.querySelectorAll('#multi-rows .multi-row').forEach((row,i)=>{const title=row.querySelector('.multi-row-head strong');if(title)title.textContent='Customer '+(i+1);row.querySelectorAll('input[type=radio]').forEach(r=>r.name='multi_type_'+i);const remove=row.querySelector('.remove-customer-row');if(remove)remove.hidden=i===0;});}
function toggleBillMode(){const multi=document.querySelector('[name=bill_mode]:checked').value==='multi';document.getElementById('single-customer').hidden=multi;document.getElementById('multi-customer').hidden=!multi;const sharedCollection=document.getElementById('shared-collection-details');if(sharedCollection)sharedCollection.classList.toggle('is-hidden',multi);document.getElementById('single-amount-label').hidden=multi;document.querySelectorAll('#single-customer input,#single-customer select,#single-customer textarea').forEach(el=>el.disabled=multi);const singleScheme=document.getElementById('single_scheme_id');if(singleScheme){singleScheme.disabled=multi;singleScheme.required=!multi;}const singleAmount=document.querySelector('[name=amount]');singleAmount.disabled=multi;singleAmount.required=!multi;const sharedPerson=document.getElementById('collection_person_name');const sharedPosition=document.getElementById('collection_position');sharedPerson.disabled=multi;sharedPerson.required=!multi;sharedPosition.disabled=multi;sharedPosition.required=!multi;document.querySelectorAll('#multi-rows .multi-row').forEach(updateMultiRow);}
function updateMultiTotal(){let total=0;document.querySelectorAll('[name="multi_amount[]"]').forEach(x=>total+=Math.max(0,parseFloat(x.value)||0));document.getElementById('multi-total').textContent=total.toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2});document.querySelector('[name=amount]').value=total.toFixed(2);}
document.getElementById('add-customer-row').addEventListener('click',()=>{const rows=document.getElementById('multi-rows');const row=rows.querySelector('.multi-row').cloneNode(true);row.querySelectorAll('input,textarea').forEach(el=>{if(el.type==='radio')el.checked=el.value==='new';else el.value='';});row.querySelectorAll('select').forEach(el=>el.value='');row.querySelector('.multi-existing').hidden=true;row.querySelector('.multi-new-customer').hidden=false;row.querySelector('.remove-customer-row').hidden=false;rows.appendChild(row);renumberMultiRows();initAllCustomerSearches();bindMultiRow(row,rows.querySelectorAll('.multi-row').length-1);updateMultiTotal();});
document.getElementById('multi-rows').addEventListener('input',updateMultiTotal);document.getElementById('multi-rows').addEventListener('change',e=>{const row=e.target.closest('.multi-row');if(row)updateMultiRow(row);updateMultiTotal();});document.querySelectorAll('[name=bill_mode]').forEach(el=>el.addEventListener('change',toggleBillMode));bindMultiRow(document.querySelector('#multi-rows .multi-row'),0);initAllCustomerSearches();toggleBillMode();toggleMode();
document.querySelector('form').addEventListener('submit',e=>{
  /* Final client-side state sync: server-side validation remains authoritative.
     novalidate prevents hidden/conditional fields from blocking the POST with
     Chrome "Please fill out this field" and leaving the user on the same form. */
  try{toggleMode();}catch(_e){}
  try{toggleBillMode();}catch(_e){}
  if(document.querySelector('[name="bill_mode"]:checked')?.value!=='multi')return;
  const rows=[...document.querySelectorAll('#multi-rows .multi-row')];
  if(rows.length<2){e.preventDefault();alert('Please add at least two customer rows and select a scheme and amount for every row.');return;}
  let valid=true;
  rows.forEach(row=>{
    const type=row.querySelector('input[type=radio][name^="multi_type_"]:checked')?.value;
    const amount=parseFloat(row.querySelector('[name="multi_amount[]"]')?.value||'0');
    const id=row.querySelector('.multi-customer-id')?.value||'';
    const newName=row.querySelector('[name="multi_new_name[]"]')?.value.trim()||'';
    const schemeSel=row.querySelector('[name="multi_scheme_id[]"]');
    const scheme=schemeSel?.value||'';
    const schemeText=(schemeSel?.options?.[schemeSel.selectedIndex]?.text||'').toLowerCase();
    const isGold=schemeText.includes('monthly gold card');
    const isRenewal=isGold&&schemeText.includes('renewal');
    const card=row.querySelector('.multi-gold-card-id')?.value||'';
    if(!(amount>0)||!scheme||(type==='existing'&&!id)||(type==='new'&&newName==='')||(isRenewal&&(type==='new'||!card||card==='0')))valid=false;
  });
  if(!valid){e.preventDefault();alert('Please add at least two customer rows and select a scheme and amount for every row.');}
});
const collectionStaff = <?=json_encode(array_map(fn($u)=>['name'=>$u['full_name'],'position'=>$u['position']??'','branch'=>(int)$u['branch_id'],'abm'=>$u['abm_name']??'','abm_id'=>(int)($u['reporting_abm_id']??0)], $staff),JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP|JSON_INVALID_UTF8_SUBSTITUTE) ?: '[]'?>;
function currentCollectionBranch(){const branchField=document.querySelector('[name=branch_id]');return branchField?parseInt(branchField.value||'0',10):<?= (int)($_SESSION['branch_id'] ?? 0) ?>;}
function refreshCollectionPeople(){
  const branch=currentCollectionBranch();
  const list=document.getElementById('collection-person-list');
  if(list){list.replaceChildren();collectionStaff.filter(u=>branch>0&&u.branch===branch).forEach(u=>{const option=document.createElement('option');option.value=u.name;option.label=u.position+(u.abm?' — '+u.abm:'');list.appendChild(option);});}
  renderCollectionPeople('');
}
function renderCollectionPeople(term){
  const box=document.getElementById('collection-person-results'); if(!box)return;
  const q=(term||'').trim().toLowerCase(); const branch=currentCollectionBranch(); box.replaceChildren();
  const matches=collectionStaff.filter(u=>branch>0&&u.branch===branch&&(!q||`${u.name} ${u.position} ${u.abm||''}`.toLowerCase().includes(q))).slice(0,50);
  if(!matches.length){const empty=document.createElement('div');empty.className='collection-person-empty';empty.textContent=branch?'No active collection person found for this branch':'Select a branch first';box.appendChild(empty);box.hidden=false;return;}
  matches.forEach(u=>{const item=document.createElement('button');item.type='button';item.className='collection-person-item';const top=document.createElement('strong');top.textContent=u.name;const meta=document.createElement('span');meta.textContent=u.position+(u.abm?' • Reporting ABM: '+u.abm:'');item.append(top,meta);item.addEventListener('mousedown',e=>{e.preventDefault();const input=document.getElementById('collection_person_name');input.value=u.name;box.hidden=true;updateCollectionHierarchy();});box.appendChild(item);});box.hidden=false;
}
function updateCollectionHierarchy(){const name=document.getElementById('collection_person_name').value.trim().toLowerCase();const branch=currentCollectionBranch();const user=collectionStaff.find(u=>u.name.toLowerCase()===name&&u.branch===branch);const pos=document.getElementById('collection_position');const abm=document.getElementById('reporting_abm_display');if(user){pos.value=user.position;abm.value=(user.position==='SO'&&user.abm)?user.abm:'';if(user.position==='SO'&&!user.abm){abm.placeholder='No ABM assigned — update ABM / SO Directory';}}else{pos.value='';abm.value='';abm.placeholder='Select an SO with an assigned ABM';} }
const branchField=document.querySelector('[name=branch_id]');if(branchField)branchField.addEventListener('change',()=>{document.querySelectorAll('.customer-search-input').forEach(i=>{i.value='';const h=i.closest('[data-customer-search]')?.querySelector('input[type=hidden]');if(h)h.value='';});document.getElementById('collection_person_name').value='';document.getElementById('collection_position').value='';document.getElementById('reporting_abm_display').value='';refreshCollectionPeople();});
refreshCollectionPeople();
const collectionPersonInput=document.getElementById('collection_person_name');
if(collectionPersonInput){collectionPersonInput.addEventListener('input',()=>{renderCollectionPeople(collectionPersonInput.value);updateCollectionHierarchy();});collectionPersonInput.addEventListener('focus',()=>renderCollectionPeople(collectionPersonInput.value));document.addEventListener('click',e=>{const wrap=document.querySelector('.collection-person-search');const box=document.getElementById('collection-person-results');if(wrap&&box&&!wrap.contains(e.target))box.hidden=true;});}
document.getElementById('collection_position').addEventListener('change',updateCollectionHierarchy);function updateMultiCollectionHierarchy(row){if(!row)return;const name=(row.querySelector('[name="multi_collection_person_name[]"]').value||'').trim().toLowerCase();const user=collectionStaff.find(u=>u.name.toLowerCase()===name&&u.branch===currentCollectionBranch());const position=row.querySelector('[name="multi_collection_position[]"]');const abm=row.querySelector('[name="multi_reporting_abm_display[]"]');if(user){position.value=user.position;abm.value=(user.position==='SO'&&user.abm)?user.abm:'';abm.placeholder=(user.position==='SO'&&!user.abm)?'No ABM assigned — update ABM / SO Directory':'Auto-filled for SO';}else{position.value='';abm.value='';abm.placeholder='Auto-filled for SO';}}document.getElementById('multi-rows').addEventListener('input',e=>{if(e.target.matches('[name="multi_collection_person_name[]"]'))updateMultiCollectionHierarchy(e.target.closest('.multi-row'));});document.getElementById('multi-rows').addEventListener('change',e=>{if(e.target.matches('[name="multi_collection_position[]"]'))updateMultiCollectionHierarchy(e.target.closest('.multi-row'));});
if(document.querySelector('.payment-card .error')?.textContent.trim()){
  window.addEventListener('load',()=>{
    const errBox=document.querySelector('.payment-card .error');
    if(errBox){errBox.scrollIntoView({behavior:'smooth',block:'start'});}
    try{ alert('SAVE FAILED: ' + (errBox?.textContent.trim() || 'Unknown save error')); }catch(_e){}
  });
}
</script><?php require 'footer.php';?>

<style>

.collection-person-search{position:relative}.collection-person-results{position:absolute;left:0;right:0;top:calc(100% + 3px);z-index:1100;max-height:260px;overflow:auto;background:#fff;border:1px solid #cbd5e1;border-radius:9px;box-shadow:0 12px 28px rgba(15,23,42,.16);padding:4px}.collection-person-item{display:flex!important;flex-direction:column!important;align-items:flex-start!important;width:100%!important;text-align:left!important;background:#fff!important;color:#1e293b!important;border:0!important;border-bottom:1px solid #eef2f7!important;border-radius:6px!important;padding:9px 10px!important;margin:0!important;cursor:pointer!important}.collection-person-item:hover{background:#eff6ff!important}.collection-person-item strong{font-size:12px;color:#0f2f62}.collection-person-item span{font-size:10px;color:#64748b;margin-top:2px}.collection-person-empty{padding:12px;text-align:center;color:#64748b;font-size:11px}
.customer-search{position:relative}.customer-search-input{width:100%;box-sizing:border-box;background:#fff}.customer-search-results{position:absolute;left:0;right:0;top:calc(100% + 3px);z-index:1000;max-height:280px;overflow:auto;background:#fff;border:1px solid #cbd5e1;border-radius:9px;box-shadow:0 12px 28px rgba(15,23,42,.16);padding:4px}.customer-search-item{display:flex!important;flex-direction:column!important;align-items:flex-start!important;width:100%!important;text-align:left!important;background:#fff!important;color:#1e293b!important;border:0!important;border-bottom:1px solid #eef2f7!important;border-radius:6px!important;padding:9px 10px!important;margin:0!important;cursor:pointer!important}.customer-search-item:hover{background:#eff6ff!important}.customer-search-item strong{font-size:12px;color:#0f2f62}.customer-search-item span{font-size:10px;color:#64748b;margin-top:2px}.customer-search-empty{padding:12px;text-align:center;color:#64748b;font-size:11px}.customer-search-hint{display:block;color:#64748b;font-size:10px;margin-top:4px}.customer-search-results::-webkit-scrollbar{width:7px}.customer-search-results::-webkit-scrollbar-thumb{background:#cbd5e1;border-radius:10px}
/* Compact professional multi-customer billing UI */
.payment-card{max-width:980px;padding:18px 20px;margin:18px auto}.payment-card h1{font-size:22px;margin:0 0 14px}.payment-card h2{font-size:17px;margin:12px 0 6px}.payment-card label{font-size:11px;margin:7px 0;font-weight:750;min-width:0}.payment-card input,.payment-card select,.payment-card textarea{padding:8px 10px;margin-top:4px;border-radius:7px;font-size:12px;min-height:36px;min-width:0}.payment-card textarea{min-height:52px;resize:vertical}.choice-row{gap:8px;margin:8px 0 12px}.choice-row label{display:flex;align-items:center;gap:5px;padding:9px 12px;border:1px solid #d8e2f1;border-radius:8px;background:#f8fbff;margin:0;font-size:12px}.choice-row input{margin:0}.multi-row{display:block;margin:9px 0;padding:11px 12px;border:1px solid #d6def0;border-radius:10px;background:#fbfdff;box-shadow:0 2px 7px rgba(20,45,90,.05);overflow:visible}.multi-row-head{display:flex;align-items:center;justify-content:space-between;margin-bottom:7px;color:#18366a;font-size:12px}.multi-row-head strong{background:#eaf2ff;border-radius:6px;padding:5px 9px}.remove-customer-row{width:25px;height:25px;border:0!important;border-radius:6px!important;padding:0!important;margin:0!important;background:#fee2e2!important;color:#dc2626!important;font-size:17px!important;line-height:25px}.multi-customer-type{display:flex;gap:7px;margin:0 0 7px}.multi-customer-type .type-option{flex:0 0 auto;display:flex;align-items:center;gap:6px;margin:0!important;padding:6px 10px;border:1px solid #d6dfef;border-radius:7px;background:#fff;color:#334155;font-size:11px;cursor:pointer}.multi-customer-type .type-option.active{border-color:#6d28d9;background:#f3edff;color:#5b21b6;box-shadow:0 0 0 1px #8b5cf633}.multi-customer-type input{width:auto!important;min-height:0!important;margin:0!important}.multi-existing{margin-bottom:4px}.multi-new-customer{display:grid;grid-template-columns:minmax(0,1.2fr) minmax(0,1fr) minmax(0,1fr);gap:8px}.multi-new-customer label:last-child{grid-column:1/-1}.multi-row-fields{display:grid;grid-template-columns:minmax(170px,1.05fr) minmax(140px,.85fr) minmax(210px,1.35fr) minmax(130px,.85fr) minmax(180px,1.1fr);gap:8px;margin-top:1px}.multi-row-fields label{min-width:0}.multi-row-fields input,.multi-row-fields select{width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.multi-row-fields input[readonly]{background:#f1f5f9;color:#64748b}.multi-total-box{display:flex;align-items:center;justify-content:space-between;margin:9px 0 2px;padding:9px 12px;border-radius:8px;background:linear-gradient(100deg,#ecfdf3,#f5fff8);border:1px solid #b7ebc8;color:#166534;font-size:12px}.multi-total-box strong{font-size:16px}.secondary-button{background:linear-gradient(100deg,#334155,#475569)!important;color:#fff!important;border:0!important;border-radius:7px!important;padding:8px 12px!important;font-size:11px!important;margin:4px 0!important}.payment-card>form>hr{margin:14px 0;border:0;border-top:1px solid #e5ebf4}.payment-card>form>button:not(.secondary-button){padding:10px 16px;font-size:12px;border-radius:8px}.hint{font-size:10px;margin:5px 0;color:#718096}#shared-collection-details{transition:.15s ease}#shared-collection-details.is-hidden{display:none!important}@media(max-width:1200px){.multi-row-fields{grid-template-columns:repeat(3,minmax(0,1fr))}}@media(max-width:1050px){.multi-row-fields{grid-template-columns:repeat(2,minmax(0,1fr))}}@media(max-width:800px){.payment-card{margin:10px;padding:14px}.multi-new-customer{grid-template-columns:1fr 1fr}.multi-new-customer label:last-child{grid-column:1/-1}.multi-row-fields{grid-template-columns:1fr 1fr}}@media(max-width:560px){.multi-new-customer,.multi-row-fields{grid-template-columns:1fr}.multi-new-customer label:last-child{grid-column:auto}.multi-customer-type{flex-direction:column}.multi-customer-type .type-option{width:100%}}
</style><script>
(function(){
  const method=document.getElementById('payment_method');
  const billMode=()=>document.querySelector('[name="bill_mode"]:checked')?.value || 'single';
  const section=document.getElementById('additional-proof-section');
  const splitSection=document.getElementById('split-payment-section');
  const splitElectronic=document.getElementById('split_electronic_amount');
  const splitCash=document.getElementById('split_cash_amount');
  const rows=document.getElementById('additional-proof-rows');
  const addButton=document.getElementById('add-additional-proof');
  function updatePaymentProofFields(){
    if(!method) return;
    const isSplit=(method.value==='Split');
    const effectiveMethod=isSplit?(document.getElementById('split_method')?.value||'Bank'):method.value;
    const isBankTransfer=(effectiveMethod==='UPI'||effectiveMethod==='Bank');
    const single=(billMode()==='single');
    const cashHint=document.getElementById('cash_pending_hint');
    const ref=document.getElementById('reference_no');
    const proof=document.getElementById('deposit_proof');
    const amount=document.getElementById('proof_amount');
    const amountLabel=document.getElementById('proof-amount-label');
    const proofLabel=document.getElementById('proof_label');
    const referenceLabel=document.getElementById('reference_label');
    if(referenceLabel){
      const refText=referenceLabel.firstChild;
      if(refText) refText.nodeValue=(effectiveMethod==='Bank'?'Bank Challan / Deposit Reference No. (Optional) ':'UPI Transaction ID / UTR ');
      if(ref) ref.placeholder=(effectiveMethod==='Bank'?'Optional — enter if printed on the challan':'Enter exact ID shown on receipt');
    }
    if(cashHint) cashHint.style.display=(method.value==='Cash'||isSplit)?'':'none';
    if(splitSection){splitSection.hidden=!isSplit;splitSection.style.display=isSplit?'block':'none';}
    if(isSplit&&splitElectronic){const total=parseFloat(document.querySelector('[name="amount"]')?.value||'0');const ev=parseFloat(splitElectronic.value||'0');if(splitCash)splitCash.value=(total>ev&&ev>0)?(total-ev).toFixed(2):'';}
    if(amountLabel) amountLabel.style.display=(isBankTransfer&&single)?'':'none';
    if(amount) amount.required=isBankTransfer&&single;
    if(isSplit&&amount){amount.value=splitElectronic?.value||'';}
    if(ref) ref.required=(effectiveMethod==='UPI');
    if(proof) proof.required=isBankTransfer;
    document.querySelectorAll('.payment-required-mark').forEach(el=>el.hidden=!isBankTransfer);
    if(proofLabel) proofLabel.style.display=isBankTransfer?'':'none';
    if(referenceLabel) referenceLabel.style.display=isBankTransfer?'':'none';
    if(section){
      const show=isBankTransfer&&single;
      section.hidden=!show;
      section.style.display=show?'block':'none';
      if(rows) rows.querySelectorAll('input').forEach(el=>{el.disabled=!show;});
    }
    const total=document.querySelector('[name="amount"]');
    if(amount&&total&&!amount.value&&total.value) amount.value=total.value;
  }
  function addAdditionalProofRow(){
    if(!rows) return;
    const box=document.createElement('div');
    box.className='additional-proof-row';
    box.style.cssText='display:grid;grid-template-columns:1fr 1fr;gap:10px;padding:12px 0;border-top:1px solid #e2e8f0';
    box.innerHTML='<label>Proof Amount (₹)<input type="number" name="extra_proof_amount[]" min="0.01" step="0.01" required></label><label>Reference No. (Optional for Bank)<input name="extra_reference_no[]" maxlength="120"></label><label style="grid-column:1/-1">Receipt (JPG, PNG, WEBP or PDF; max 5 MB)<input type="file" name="extra_proof_file[]" accept="image/jpeg,image/png,image/webp,application/pdf" required></label><button type="button" class="secondary-button" style="justify-self:start">Remove proof</button>';
    box.querySelector('button').addEventListener('click',()=>box.remove());
    rows.appendChild(box);
    updatePaymentProofFields();
  }
  if(addButton) addButton.addEventListener('click',addAdditionalProofRow);
  if(method) method.addEventListener('change',updatePaymentProofFields);
  const splitMethodField=document.getElementById('split_method');if(splitMethodField)splitMethodField.addEventListener('change',updatePaymentProofFields);
  if(splitElectronic)splitElectronic.addEventListener('input',()=>{const amount=document.getElementById('proof_amount');if(amount)amount.value=splitElectronic.value;updatePaymentProofFields();});
  document.querySelectorAll('[name="bill_mode"]').forEach(el=>el.addEventListener('change',updatePaymentProofFields));
  const total=document.querySelector('[name="amount"]');
  if(total) total.addEventListener('input',()=>{const amount=document.getElementById('proof_amount');if(method?.value!=='Split'&&amount&&!amount.value)amount.value=total.value;updatePaymentProofFields();});
  updatePaymentProofFields();
})();
function updateGoldMonthOptions(){const sel=document.getElementById('single_scheme_id'),box=document.getElementById('gold-month-options');if(!sel||!box)return;const t=(sel.options[sel.selectedIndex]?.text||'').toLowerCase();const show=t.includes('monthly gold card');if(show){const mode=document.querySelector('[name="mode"]:checked')?.value||'new';const cid=document.getElementById('customer_id')?.value||'';const cardSel=document.getElementById('gold_card_id');const newHidden=document.getElementById('gold_new_card');const isRenewal=t.includes('renewal');if(mode==='new'){if(cardSel){cardSel.value='0';}if(newHidden)newHidden.value='1';}else if(cid&&cardSel){if(cardSel.options.length<=1){loadGoldCardsForCustomer(cid);}else if(!isRenewal){cardSel.value='0';if(newHidden)newHidden.value='1';updateGoldCardPreview('');}}}box.hidden=!show;const m=document.getElementById('gold_months');const inst=document.getElementById('gold_monthly_installment');const amount=document.querySelector('input[name="amount"]');const preview=document.getElementById('gold-total-preview');if(!show){if(m)m.value='1';if(inst)inst.value='5000';if(amount)amount.readOnly=false;return;}const monthly=parseFloat(inst?.value||'5000')||5000;const months=Math.max(1,Math.min(11,parseInt(m?.value||'1',10)||1));if(amount){amount.value=(monthly*months).toFixed(2);amount.readOnly=true;}if(preview){preview.textContent='₹'+monthly.toLocaleString('en-IN')+' × '+months+' month'+(months>1?'s':'')+' = Total Bill ₹'+(monthly*months).toLocaleString('en-IN');}}
const goldSchemeSelect=document.getElementById('single_scheme_id');const initialGoldCustomerId=document.getElementById('customer_id')?.value||'';if(initialGoldCustomerId && goldSchemeSelect){const initialGoldText=(goldSchemeSelect.options[goldSchemeSelect.selectedIndex]?.text||'').toLowerCase();if(initialGoldText.includes('monthly gold card') && document.getElementById('gold_card_id')?.options.length<=1){loadGoldCardsForCustomer(initialGoldCustomerId);}}const goldAmountInput=document.querySelector('input[name="amount"]');const goldInstallment=document.getElementById('gold_monthly_installment');const goldMonths=document.getElementById('gold_months');const goldCardSelect=document.getElementById('gold_card_id');if(goldCardSelect)goldCardSelect.addEventListener('change',handleGoldCardSelection);if(goldSchemeSelect){goldSchemeSelect.addEventListener('change',updateGoldMonthOptions);if(goldAmountInput)goldAmountInput.addEventListener('input',function(){const t=(goldSchemeSelect.options[goldSchemeSelect.selectedIndex]?.text||'').toLowerCase();if(!t.includes('monthly gold card'))return;});if(goldInstallment)goldInstallment.addEventListener('change',updateGoldMonthOptions);if(goldMonths)goldMonths.addEventListener('change',updateGoldMonthOptions);updateGoldMonthOptions();}
</script>
