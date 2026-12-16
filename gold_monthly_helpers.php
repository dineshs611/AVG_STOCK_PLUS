<?php
/**
 * Gold Monthly Card month allocation.
 *
 * A single payment can cover 1-11 monthly slots. For advance payments (for
 * example 2 or 3 renewal months together), the total bill is divided across
 * the selected number of months and the next unpaid calendar months are
 * marked individually. Existing paid months are never overwritten.
 */
function ensure_gold_monthly_table(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS gold_monthly_payment_months (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        payment_id INT NOT NULL,
        customer_id INT NOT NULL,
        branch_id INT NOT NULL,
        scheme_id INT NOT NULL,
        card_id BIGINT UNSIGNED NULL,
        month_start DATE NOT NULL,
        amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_gold_card_month (card_id, month_start),
        KEY idx_gold_payment (payment_id),
        KEY idx_gold_customer_branch (customer_id, branch_id),
        KEY idx_gold_card (card_id),
        KEY idx_gold_month (month_start)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    try { $pdo->exec("ALTER TABLE gold_monthly_payment_months CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"); } catch (Throwable $e) {}

    // Upgrade older installations without disturbing existing allocation rows.
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM gold_monthly_payment_months LIKE 'card_id'")->fetchAll();
        if (!$cols) {
            $pdo->exec("ALTER TABLE gold_monthly_payment_months ADD COLUMN card_id BIGINT UNSIGNED NULL AFTER scheme_id");
        }
    } catch (Throwable $e) {}

    // The old unique key was customer+branch+month, which prevented one
    // customer from owning two independent Gold Monthly Cards.
    try { $pdo->exec("ALTER TABLE gold_monthly_payment_months DROP INDEX uq_gold_customer_branch_month"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE gold_monthly_payment_months ADD UNIQUE KEY uq_gold_card_month (card_id, month_start)"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE gold_monthly_payment_months ADD INDEX idx_gold_card (card_id)"); } catch (Throwable $e) {}
}

function ensure_gold_month_count_column(PDO $pdo): void {
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM payments LIKE 'gold_month_count'")->fetchAll();
        if (!$cols) {
            $pdo->exec("ALTER TABLE payments ADD COLUMN gold_month_count TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER cash_status");
        }
    } catch (Throwable $e) {}
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM payments LIKE 'gold_monthly_installment'")->fetchAll();
        if (!$cols) {
            $pdo->exec("ALTER TABLE payments ADD COLUMN gold_monthly_installment DECIMAL(12,2) NOT NULL DEFAULT 5000.00 AFTER gold_month_count");
        }
    } catch (Throwable $e) {}
}


function ensure_gold_card_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS gold_monthly_cards (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        card_number VARCHAR(60) NOT NULL,
        customer_id INT NOT NULL,
        branch_id INT NOT NULL,
        scheme_id INT NOT NULL,
        monthly_amount DECIMAL(12,2) NOT NULL,
        status ENUM('active','completed','closed') NOT NULL DEFAULT 'active',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_gold_card_number (card_number),
        KEY idx_gold_card_customer (customer_id, branch_id),
        KEY idx_gold_card_branch (branch_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS gold_monthly_card_counters (
        branch_id INT NOT NULL PRIMARY KEY,
        last_number INT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    try { $pdo->exec("ALTER TABLE gold_monthly_cards CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"); } catch(Throwable $e) {}
    try { $pdo->exec("ALTER TABLE gold_monthly_card_counters CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"); } catch(Throwable $e) {}

    // Payment records keep the selected card, while old bills are backfilled
    // into a card based on their customer/branch/monthly amount.
    try {
        $cols=$pdo->query("SHOW COLUMNS FROM payments LIKE 'gold_card_id'")->fetchAll();
        if(!$cols) $pdo->exec("ALTER TABLE payments ADD COLUMN gold_card_id BIGINT UNSIGNED NULL AFTER gold_monthly_installment");
    } catch(Throwable $e) {}

    try {
        $cols=$pdo->query("SHOW COLUMNS FROM gold_monthly_payment_months LIKE 'card_id'")->fetchAll();
        if(!$cols) $pdo->exec("ALTER TABLE gold_monthly_payment_months ADD COLUMN card_id BIGINT UNSIGNED NULL AFTER scheme_id");
    } catch(Throwable $e) {}

    // Backfill legacy Gold Monthly payments into reusable cards. If an older
    // database had different monthly amounts for the same customer, each
    // amount gets its own card so the histories do not merge.
    try {
        $q=$pdo->query("SELECT p.id,p.customer_id,p.branch_id,p.scheme_id,
                               COALESCE(p.gold_monthly_installment,0) AS monthly_amount,
                               COALESCE(p.total_bill_amount,p.amount) AS total_amount,
                               COALESCE(p.bill_date,DATE(p.paid_at),CURRENT_DATE) AS bill_date
                        FROM payments p
                        INNER JOIN schemes s ON s.id=p.scheme_id
                        WHERE p.customer_id IS NOT NULL AND p.branch_id IS NOT NULL
                          AND LOWER(TRIM(COALESCE(s.scheme_name,''))) LIKE '%monthly gold card%'
                          AND (p.gold_card_id IS NULL OR p.gold_card_id=0)
                        ORDER BY p.customer_id,p.branch_id,p.id");
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        foreach($rows as $r){
            $monthly=(float)$r['monthly_amount'];
            if(!valid_gold_monthly_installment($monthly)){
                $cnt=max(1,min(11,(int)($r['gold_month_count']??1)));
                $monthly=$cnt>0?round((float)$r['total_amount']/$cnt,2):0;
            }
            if(!valid_gold_monthly_installment($monthly)) $monthly=5000.00;
            $cardId=gold_get_or_create_card($pdo,(int)$r['customer_id'],(int)$r['branch_id'],(int)$r['scheme_id'],$monthly,null,(string)$r['bill_date']);
            $u=$pdo->prepare("UPDATE payments SET gold_card_id=? WHERE id=? AND (gold_card_id IS NULL OR gold_card_id=0)");
            $u->execute([$cardId,(int)$r['id']]);
        }
    } catch(Throwable $e) {}

    try {
        $pdo->exec("UPDATE gold_monthly_payment_months g
                    INNER JOIN payments p ON p.id=g.payment_id
                    SET g.card_id=p.gold_card_id
                    WHERE (g.card_id IS NULL OR g.card_id=0)
                      AND p.gold_card_id IS NOT NULL AND p.gold_card_id>0");
    } catch(Throwable $e) {}

    // Existing return records are linked to the card that owns the customer's
    // historical Gold Monthly payments. Old records remain valid.
    try {
        $cols=$pdo->query("SHOW COLUMNS FROM gold_monthly_return_payments LIKE 'card_id'")->fetchAll();
        if(!$cols) $pdo->exec("ALTER TABLE gold_monthly_return_payments ADD COLUMN card_id BIGINT UNSIGNED NULL AFTER branch_id");
        try { $pdo->exec("ALTER TABLE gold_monthly_return_payments DROP INDEX uq_gold_return_cycle"); } catch(Throwable $ignored) {}
        try { $pdo->exec("ALTER TABLE gold_monthly_return_payments ADD UNIQUE KEY uq_gold_return_card_cycle (card_id,cycle_number)"); } catch(Throwable $ignored) {}
        $pdo->exec("UPDATE gold_monthly_return_payments r
                    INNER JOIN (
                      SELECT customer_id,branch_id,MIN(gold_card_id) AS card_id
                      FROM payments
                      WHERE gold_card_id IS NOT NULL AND gold_card_id>0
                      GROUP BY customer_id,branch_id
                    ) x ON x.customer_id=r.customer_id AND x.branch_id=r.branch_id
                    SET r.card_id=x.card_id
                    WHERE r.card_id IS NULL OR r.card_id=0");
    } catch(Throwable $e) {}
}

function gold_get_or_create_card(PDO $pdo,int $customerId,int $branchId,int $schemeId,float $monthlyAmount,?int $requestedCardId=null,string $date=''): int {
    if($customerId<1 || $branchId<1 || $schemeId<1 || !valid_gold_monthly_installment($monthlyAmount)) {
        throw new RuntimeException('Invalid Gold Monthly Card details.');
    }
    $monthlyAmount=round($monthlyAmount,2);

    if($requestedCardId!==null && $requestedCardId>0){
        $q=$pdo->prepare("SELECT id,monthly_amount FROM gold_monthly_cards WHERE id=? AND customer_id=? AND branch_id=? LIMIT 1");
        $q->execute([$requestedCardId,$customerId,$branchId]);
        $card=$q->fetch(PDO::FETCH_ASSOC);
        if(!$card) throw new RuntimeException('Selected Gold Monthly Card was not found for this customer.');
        if(abs((float)$card['monthly_amount']-$monthlyAmount)>0.01){
            throw new RuntimeException('Selected Gold Monthly Card is ₹'.number_format((float)$card['monthly_amount'],0).' per month. Please select the matching scheme amount.');
        }
        return (int)$card['id'];
    }

    $branchCode='BR';
    try {
        $q=$pdo->prepare("SELECT branch_code FROM branches WHERE id=? LIMIT 1");
        $q->execute([$branchId]);
        $branchCode=preg_replace('/[^A-Za-z0-9]/','',(string)$q->fetchColumn()) ?: 'BR';
    } catch(Throwable $e) {}
    $branchCode=strtoupper(substr($branchCode,0,12));

    $ownTx=!$pdo->inTransaction();
    if($ownTx) $pdo->beginTransaction();
    try {
        $q=$pdo->prepare("SELECT last_number FROM gold_monthly_card_counters WHERE branch_id=? FOR UPDATE");
        $q->execute([$branchId]);
        $last=$q->fetchColumn();
        if($last===false){
            $pdo->prepare("INSERT INTO gold_monthly_card_counters(branch_id,last_number) VALUES(?,0)")->execute([$branchId]);
            $last=0;
        }

        // Reuse the first available card number for this branch. This is
        // important when the bill that created a card is deleted: the next
        // new card must be able to reuse the deleted number instead of
        // jumping from 001 -> 002 -> 003 forever.
        $next=1;
        $maxToCheck=max(1,(int)$last+1);
        for($candidate=1;$candidate<=$maxToCheck;$candidate++){
            $candidateNo='GMC/'.$branchCode.'/'.str_pad((string)$candidate,3,'0',STR_PAD_LEFT);
            $nq=$pdo->prepare("SELECT g.id, EXISTS(SELECT 1 FROM payments p WHERE p.gold_card_id=g.id) AS has_payment FROM gold_monthly_cards g WHERE g.card_number=? LIMIT 1");
            $nq->execute([$candidateNo]);
            $occupied=$nq->fetch(PDO::FETCH_ASSOC);
            if(!$occupied){
                $next=$candidate;
                break;
            }
            if((int)$occupied['has_payment']===0){
                // An orphan card can only exist when a previous bill save failed
                // after the card row was created. It must not permanently consume
                // the card number. Remove it so the same number can be reused.
                try {
                    $pdo->prepare("DELETE FROM gold_monthly_cards WHERE id=?")->execute([(int)$occupied['id']]);
                } catch(Throwable $cleanupIgnored) {}
                $next=$candidate;
                break;
            }
            $next=$candidate+1;
        }

        // Keep the counter at least as high as the largest number ever used.
        if($next>(int)$last){
            $pdo->prepare("UPDATE gold_monthly_card_counters SET last_number=? WHERE branch_id=?")->execute([$next,$branchId]);
        }
        $cardNo='GMC/'.$branchCode.'/'.str_pad((string)$next,3,'0',STR_PAD_LEFT);
        $cardCreatedAt = (!empty($date) && trim((string)$date) !== '') ? trim((string)$date) : date('Y-m-d H:i:s');
        if (strlen($cardCreatedAt) === 10) {
            $cardCreatedAt .= ' ' . date('H:i:s');
        }
        $ins=$pdo->prepare("INSERT INTO gold_monthly_cards (card_number,customer_id,branch_id,scheme_id,monthly_amount,created_at) VALUES(?,?,?,?,?,?)");
        $ins->execute([$cardNo,$customerId,$branchId,$schemeId,$monthlyAmount,$cardCreatedAt]);
        $id=(int)$pdo->lastInsertId();
        if($ownTx) $pdo->commit();
        return $id;
    } catch(Throwable $e){
        if($ownTx && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}



function gold_next_card_number(PDO $pdo,int $branchId): string {
    if($branchId<1) return '';
    $branchCode='BR';
    try{
        $q=$pdo->prepare("SELECT branch_code FROM branches WHERE id=? LIMIT 1");
        $q->execute([$branchId]);
        $branchCode=preg_replace('/[^A-Za-z0-9]/','',(string)$q->fetchColumn()) ?: 'BR';
    }catch(Throwable $e){}
    $branchCode=strtoupper(substr($branchCode,0,12));

    try{
        $q=$pdo->prepare("SELECT last_number FROM gold_monthly_card_counters WHERE branch_id=? LIMIT 1");
        $q->execute([$branchId]);
        $last=(int)($q->fetchColumn() ?: 0);
    }catch(Throwable $e){ $last=0; }

    $maxToCheck=max(1,$last+1);
    for($candidate=1;$candidate<=$maxToCheck;$candidate++){
        $cardNo='GMC/'.$branchCode.'/'.str_pad((string)$candidate,3,'0',STR_PAD_LEFT);
        try{
            $q=$pdo->prepare("SELECT g.id, EXISTS(SELECT 1 FROM payments p WHERE p.gold_card_id=g.id) AS has_payment FROM gold_monthly_cards g WHERE g.card_number=? LIMIT 1");
            $q->execute([$cardNo]);
            $occupied=$q->fetch(PDO::FETCH_ASSOC);
            if(!$occupied) return $cardNo;
            if((int)$occupied['has_payment']===0){
                try { $pdo->prepare("DELETE FROM gold_monthly_cards WHERE id=?")->execute([(int)$occupied['id']]); } catch(Throwable $cleanupIgnored) {}
                return $cardNo;
            }
        }catch(Throwable $e){
            return 'GMC/'.$branchCode.'/'.str_pad((string)($last+1),3,'0',STR_PAD_LEFT);
        }
    }
    return 'GMC/'.$branchCode.'/'.str_pad((string)($last+1),3,'0',STR_PAD_LEFT);
}

function gold_get_cards(PDO $pdo,int $customerId,int $branchId): array {
    if($customerId<1 || $branchId<1) return [];
    try {
        $q=$pdo->prepare("SELECT id,card_number,customer_id,branch_id,scheme_id,monthly_amount,status,created_at
                          FROM gold_monthly_cards WHERE customer_id=? AND branch_id=? ORDER BY id");
        $q->execute([$customerId,$branchId]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    } catch(Throwable $e) { return []; }
}

function valid_gold_monthly_installment(float $amount): bool {
    $amount = round($amount, 2);
    return $amount >= 1000.00 && $amount <= 5000.00 && abs($amount / 1000.0 - round($amount / 1000.0)) < 0.00001;
}

function gold_monthly_installment_from_payment(PDO $pdo, array $payment): float {
    $v = (float)($payment['gold_monthly_installment'] ?? 0);
    if (valid_gold_monthly_installment($v)) return round($v, 2);
    $count = max(1, min(11, (int)($payment['gold_month_count'] ?? 1)));
    $total = (float)($payment['total_bill_amount'] ?? ($payment['amount'] ?? 0));
    $derived = $count > 0 ? round($total / $count, 2) : 0;
    return valid_gold_monthly_installment($derived) ? $derived : 5000.00;
}

function is_gold_monthly_scheme(PDO $pdo, int $schemeId): bool {
    if ($schemeId < 1) return false;
    $s = $pdo->prepare("SELECT scheme_name FROM schemes WHERE id=? LIMIT 1");
    $s->execute([$schemeId]);
    $name = (string)$s->fetchColumn();
    return $name !== '' && stripos($name, 'monthly gold card') !== false;
}

// Gold Monthly Card standard monthly installment.
// The business rule is: ₹5,000 = 1 month, ₹10,000 = 2 months, ₹15,000 = 3 months, etc.
if (!defined('GOLD_MONTHLY_INSTALLMENT')) define('GOLD_MONTHLY_INSTALLMENT', 5000.00);

function gold_month_count_from_amount(float $totalAmount): int {
    $total = round($totalAmount, 2);
    if ($total <= 0) return 0;
    $units = $total / GOLD_MONTHLY_INSTALLMENT;
    $rounded = round($units);
    if (abs($units - $rounded) > 0.00001) return 0;
    return max(1, min(11, (int)$rounded));
}


/**
 * Repair/normalize existing Gold Monthly allocation rows from the actual
 * payment amount. This protects older bills created before advance-month
 * allocation was enabled (for example one ₹10,000 row).
 *
 * Rule: ₹5,000 = exactly one monthly slot. A ₹10,000 payment must therefore
 * occupy two consecutive unpaid slots at ₹5,000 each, ₹15,000 three slots, etc.
 */
function normalize_gold_payment_allocation(PDO $pdo, int $paymentId): void {
    if ($paymentId < 1) return;

    $q = $pdo->prepare("SELECT id,customer_id,branch_id,scheme_id,bill_date,paid_at,amount,total_bill_amount,payment_status,gold_month_count,gold_monthly_installment FROM payments WHERE id=? LIMIT 1");
    $q->execute([$paymentId]);
    $payment = $q->fetch(PDO::FETCH_ASSOC);
    if (!$payment || (string)($payment['payment_status'] ?? 'approved') !== 'approved') return;

    $amount = (float)($payment['total_bill_amount'] ?: $payment['amount']);
    $count = max(1, min(11, (int)($payment['gold_month_count'] ?? 1)));
    $monthlyInstallment = gold_monthly_installment_from_payment($pdo, $payment);
    if (!valid_gold_monthly_installment($monthlyInstallment) || abs($amount - ($monthlyInstallment * $count)) > 0.01 || (int)$payment['customer_id'] < 1 || (int)$payment['branch_id'] < 1 || (int)$payment['scheme_id'] < 1) return;

    $rowsQ = $pdo->prepare("SELECT id,month_start,amount FROM gold_monthly_payment_months WHERE payment_id=? ORDER BY month_start,id");
    $rowsQ->execute([$paymentId]);
    $rows = $rowsQ->fetchAll(PDO::FETCH_ASSOC);

    $cardId = (int)($payment['gold_card_id'] ?? 0);
    $allQ = $pdo->prepare("SELECT month_start FROM gold_monthly_payment_months WHERE customer_id=? AND branch_id=?" . ($cardId > 0 ? " AND card_id=".$cardId : "") . " ORDER BY month_start,id");
    $allQ->execute([(int)$payment['customer_id'], (int)$payment['branch_id']]);
    $allPaid = [];
    foreach ($allQ->fetchAll(PDO::FETCH_COLUMN) as $m) $allPaid[(string)$m] = true;

    // Existing rows for this payment are the first slots to normalize.
    $used = [];
    $base = round($monthlyInstallment, 2);
    $allocated = 0.0;
    $update = $pdo->prepare("UPDATE gold_monthly_payment_months SET amount=?,scheme_id=?,card_id=? WHERE id=?");
    foreach ($rows as $idx => $row) {
        if ($idx >= $count) break;
        $m = (string)$row['month_start'];
        $used[$m] = true;
        $slotAmount = ($idx === $count - 1) ? round($amount - $allocated, 2) : $base;
        if ($slotAmount <= 0) $slotAmount = $base;
        $update->execute([$slotAmount, (int)$payment['scheme_id'], $cardId ?: null, (int)$row['id']]);
        $allocated = round($allocated + $slotAmount, 2);
    }

    // If the old payment had too few rows, append the missing next unpaid months.
    $start = null;
    if ($rows) {
        $last = end($rows);
        $start = new DateTime(substr((string)$last['month_start'], 0, 7) . '-01');
        $start->modify('+1 month');
    } else {
        $anchor = (string)($payment['bill_date'] ?: substr((string)$payment['paid_at'], 0, 10));
        $start = new DateTime(substr($anchor, 0, 7) . '-01');
    }

    $ins = $pdo->prepare("INSERT INTO gold_monthly_payment_months (payment_id,customer_id,branch_id,scheme_id,card_id,month_start,amount) VALUES(?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE amount=VALUES(amount),scheme_id=VALUES(scheme_id),card_id=VALUES(card_id),payment_id=VALUES(payment_id)");
    $missing = $count - min($count, count($rows));
    $guard = 0;
    while ($missing > 0 && $guard < 240) {
        $ymd = $start->format('Y-m-01');
        if (!isset($allPaid[$ymd])) {
            $slotAmount = ($missing === 1) ? round($amount - $allocated, 2) : $base;
            if ($slotAmount <= 0) $slotAmount = $base;
            $ins->execute([(int)$paymentId,(int)$payment['customer_id'],(int)$payment['branch_id'],(int)$payment['scheme_id'],$cardId ?: null,$ymd,$slotAmount]);
            $allPaid[$ymd] = true;
            $allocated = round($allocated + $slotAmount, 2);
            $missing--;
        }
        $start->modify('+1 month');
        $guard++;
    }
}

/** Normalize all approved Gold Monthly payments currently present. */
function normalize_all_gold_monthly_allocations(PDO $pdo): void {
    if ($pdo->inTransaction()) return;
    try {
        ensure_gold_monthly_table($pdo);
        $q = $pdo->query("SELECT p.id FROM payments p INNER JOIN schemes s ON s.id=p.scheme_id WHERE LOWER(TRIM(COALESCE(s.scheme_name,''))) LIKE '%monthly gold card%' AND COALESCE(p.payment_status,'approved')='approved' ORDER BY p.id");
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) normalize_gold_payment_allocation($pdo, (int)$id);
    } catch (Throwable $e) {
        // Tracking must never fail because an older database has an incomplete allocation.
    }
}


/**
 * Reconcile one customer's Gold Monthly payment history into the 11-month
 * calendar. This is intentionally based on the actual approved payment
 * amounts, not on previously-created allocation rows. Therefore an older
 * ₹10,000 payment that was incorrectly stored as one ₹10,000 slot is repaired
 * to two ₹5,000 slots automatically.
 */
function reconcile_gold_monthly_customer_branch(PDO $pdo, int $customerId, int $branchId, ?int $cardId = null): void {
    if ($customerId < 1 || $branchId < 1) return;
    ensure_gold_monthly_table($pdo);
    $cardFilterSql = ($cardId !== null && $cardId > 0) ? " AND p.gold_card_id=".(int)$cardId : "";

    $q = $pdo->prepare("SELECT p.id,p.customer_id,p.branch_id,p.scheme_id,p.bill_date,p.paid_at,p.amount,p.total_bill_amount,p.gold_month_count,p.gold_monthly_installment
        FROM payments p INNER JOIN schemes s ON s.id=p.scheme_id
        WHERE p.customer_id=? AND p.branch_id=?
          AND LOWER(TRIM(COALESCE(s.scheme_name,''))) LIKE '%monthly gold card%'
          AND COALESCE(p.payment_status,'approved')='approved'".$cardFilterSql."
        ORDER BY COALESCE(p.bill_date,DATE(p.paid_at)),p.id");
    $q->execute([$customerId,$branchId]);
    $payments=$q->fetchAll(PDO::FETCH_ASSOC);
    if (!$payments) return;

    $expected=[];
    $cursor=null;
    foreach($payments as $pmt){
        $amount=(float)($pmt['total_bill_amount'] ?: $pmt['amount']);
        $count=max(1,min(11,(int)($pmt['gold_month_count'] ?? 1)));
        $monthlyInstallment=gold_monthly_installment_from_payment($pdo,$pmt);
        if(!valid_gold_monthly_installment($monthlyInstallment) || abs($amount-($monthlyInstallment*$count))>0.01) continue;
        $anchor=(string)($pmt['bill_date'] ?: substr((string)$pmt['paid_at'],0,10));
        if(!$cursor){
            $cursor=new DateTime(substr($anchor,0,7).'-01');
        }
        for($i=0;$i<$count;$i++){
            $ymd=$cursor->format('Y-m-01');
            $expected[]=[(int)$pmt['id'],$ymd,(int)$pmt['scheme_id'],$monthlyInstallment];
            $cursor->modify('+1 month');
        }
    }
    if(!$expected) return;

    $a=$pdo->prepare("SELECT payment_id,month_start,scheme_id,amount FROM gold_monthly_payment_months WHERE customer_id=? AND branch_id=?".($cardId!==null&&$cardId>0?" AND card_id=".(int)$cardId:"")." ORDER BY month_start,id");
    $a->execute([$customerId,$branchId]);
    $actual=$a->fetchAll(PDO::FETCH_ASSOC);
    $same=count($actual)===count($expected);
    if($same){
        foreach($expected as $i=>$e){
            $r=$actual[$i]??[];
            if((int)($r['payment_id']??0)!==$e[0] || substr((string)($r['month_start']??''),0,10)!==$e[1] || (int)($r['scheme_id']??0)!==$e[2] || abs((float)($r['amount']??0)-(float)$e[3])>0.01){$same=false;break;}
        }
    }
    if($same) return;

    // Allocation rows are derived data. Rebuild only when they do not match
    // the approved payment history; the actual payments themselves are never changed.
    $pdo->beginTransaction();
    try{
        $d=$pdo->prepare("DELETE FROM gold_monthly_payment_months WHERE customer_id=? AND branch_id=?".($cardId!==null&&$cardId>0?" AND card_id=".(int)$cardId:""));
        $d->execute([$customerId,$branchId]);
        $ins=$pdo->prepare("INSERT INTO gold_monthly_payment_months (payment_id,customer_id,branch_id,scheme_id,card_id,month_start,amount) VALUES(?,?,?,?,?,?,?)");
        foreach($expected as $e){
            $ins->execute([$e[0],$customerId,$branchId,$e[2],$cardId ?: null,$e[1],$e[3]]);
        }
        $pdo->commit();
    }catch(Throwable $e){
        if($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Reconcile every customer/branch combination that has approved Gold Monthly payments. */
function reconcile_all_gold_monthly_allocations(PDO $pdo): void {
    try{
        if(!$pdo->inTransaction()) {
            ensure_gold_monthly_table($pdo);
            ensure_gold_card_schema($pdo);
        }
        // Reconcile each independent Gold Monthly Card separately. This prevents
        // two cards belonging to the same customer from sharing one calendar.
        $q=$pdo->query("SELECT DISTINCT p.customer_id,p.branch_id,p.gold_card_id
            FROM payments p INNER JOIN schemes s ON s.id=p.scheme_id
            WHERE p.customer_id IS NOT NULL AND p.branch_id IS NOT NULL
              AND LOWER(TRIM(COALESCE(s.scheme_name,''))) LIKE '%monthly gold card%'
              AND COALESCE(p.payment_status,'approved')='approved'");
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
            reconcile_gold_monthly_customer_branch(
                $pdo,
                (int)$r['customer_id'],
                (int)$r['branch_id'],
                !empty($r['gold_card_id']) ? (int)$r['gold_card_id'] : null
            );
        }
    }catch(Throwable $e){
        // Never block the tracking page. Individual save/approval operations
        // still use allocate_gold_months() for new payments.
    }
}

function allocate_gold_months(
    PDO $pdo,
    int $paymentId,
    int $customerId,
    int $branchId,
    int $schemeId,
    string $billDate,
    float $totalAmount,
    int $monthCount = 1,
    ?float $monthlyInstallment = null
): void {
    if ($paymentId < 1 || $customerId < 1 || $branchId < 1 || $schemeId < 1) return;

    // Gold Monthly Card supports ₹1,000–₹5,000 monthly schemes in ₹1,000 steps.
    // Advance payments are represented by monthCount, while each calendar slot
    // keeps the customer's actual monthly scheme amount.
    $monthCount = max(1, min(11, (int)$monthCount));
    if ($monthlyInstallment === null || !valid_gold_monthly_installment((float)$monthlyInstallment)) {
        try {
            $qInst = $pdo->prepare("SELECT gold_monthly_installment,gold_month_count FROM payments WHERE id=? LIMIT 1");
            $qInst->execute([$paymentId]);
            $instRow = $qInst->fetch(PDO::FETCH_ASSOC) ?: [];
            $monthlyInstallment = gold_monthly_installment_from_payment($pdo, $instRow);
            if ((int)($instRow['gold_month_count'] ?? 0) > 0) $monthCount = max(1, min(11, (int)$instRow['gold_month_count']));
        } catch (Throwable $e) {
            $monthlyInstallment = 5000.00;
        }
    }
    $monthlyInstallment = round((float)$monthlyInstallment, 2);
    if (!valid_gold_monthly_installment($monthlyInstallment) || abs(round($totalAmount,2) - round($monthlyInstallment * $monthCount,2)) > 0.01) {
        throw new RuntimeException('Gold Monthly Card amount must match the selected monthly scheme amount and number of months. Monthly scheme: ₹1,000 to ₹5,000.');
    }
    // The payment page prepares this table before the save transaction starts.
    // Do not execute CREATE TABLE while a payment transaction is active because
    // MySQL DDL can implicitly commit the transaction.
    if (!$pdo->inTransaction()) {
        ensure_gold_monthly_table($pdo);
        ensure_gold_card_schema($pdo);
    }

    // Resolve the independent card attached to this payment. Older callers do
    // not need to pass a new argument; the payment row is the source of truth.
    $cardId = 0;
    try {
        $cq=$pdo->prepare("SELECT gold_card_id FROM payments WHERE id=? LIMIT 1");
        $cq->execute([$paymentId]);
        $cardId=(int)$cq->fetchColumn();
    } catch(Throwable $e) {}
    if($cardId<1){
        $cardId=gold_get_or_create_card($pdo,$customerId,$branchId,$schemeId,$monthlyInstallment,null,$billDate);
        try {
            $uq=$pdo->prepare("UPDATE payments SET gold_card_id=? WHERE id=? AND (gold_card_id IS NULL OR gold_card_id=0)");
            $uq->execute([$cardId,$paymentId]);
        } catch(Throwable $e) {}
    }

    // Find the earliest existing Gold Monthly month for this card. This is the start of the
    // customer's current 11-month sequence. If no month slots exist yet,
    // use the latest approved historical Gold Monthly bill as the anchor.
    $q = $pdo->prepare(
        "SELECT MIN(month_start)
         FROM gold_monthly_payment_months
         WHERE card_id=?"
    );
    $q->execute([$cardId]);
    $firstAllocated = (string)$q->fetchColumn();

    // Lock/read all existing month slots so we can always select the next
    // unpaid months rather than blindly using MAX(month_start). This fixes
    // renewal advance payments when a customer has an older missed month.
    $paidMonths = [];
    $q = $pdo->prepare(
        "SELECT month_start
         FROM gold_monthly_payment_months
         WHERE card_id=?
         ORDER BY month_start"
    );
    $q->execute([$cardId]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $m) {
        $paidMonths[(string)$m] = true;
    }

    if ($firstAllocated === '') {
        $q = $pdo->prepare(
            "SELECT MAX(COALESCE(p.bill_date,DATE(p.paid_at)))
             FROM payments p
             INNER JOIN schemes s ON s.id=p.scheme_id
             WHERE p.customer_id=? AND p.branch_id=? AND p.gold_card_id=?
               AND LOWER(TRIM(COALESCE(s.scheme_name,''))) LIKE '%monthly gold card%'
               AND COALESCE(p.payment_status,'approved')='approved'
               AND p.id<>?"
        );
        $q->execute([$customerId, $branchId, $cardId, $paymentId]);
        $historicalLast = (string)$q->fetchColumn();
    } else {
        $historicalLast = '';
    }

    if ($firstAllocated !== '') {
        // Start from the first recorded month and locate the earliest unpaid
        // slot. This keeps the 11-month calendar continuous even if a customer
        // skipped a month before making an advance renewal payment.
        $start = new DateTime(substr($firstAllocated, 0, 7) . '-01');
        $guard = 0;
        while (isset($paidMonths[$start->format('Y-m-01')]) && $guard < 240) {
            // Once all currently contiguous months are paid, this advances to
            // the next month and naturally starts the next renewal cycle.
            $start->modify('+1 month');
            $guard++;
        }
    } elseif ($historicalLast !== '') {
        $start = new DateTime(substr($historicalLast, 0, 7) . '-01');
        $start->modify('+1 month');
    } else {
        $start = new DateTime(substr($billDate, 0, 7) . '-01');
    }

    $total = round($totalAmount, 2);
    $base = round($monthlyInstallment, 2);
    $allocated = 0.0;

    $ins = $pdo->prepare(
        "INSERT INTO gold_monthly_payment_months
            (payment_id,customer_id,branch_id,scheme_id,card_id,month_start,amount)
         VALUES(?,?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE
            payment_id=VALUES(payment_id),
            scheme_id=VALUES(scheme_id),
            customer_id=VALUES(customer_id),
            branch_id=VALUES(branch_id),
            amount=VALUES(amount)"
    );

    $added = 0;
    $cursor = clone $start;
    $guard = 0;
    while ($added < $monthCount && $guard < 240) {
        $ymd = $cursor->format('Y-m-01');
        if (!isset($paidMonths[$ymd])) {
            $a = ($added === $monthCount - 1)
                ? round($total - $allocated, 2)
                : $base;
            $ins->execute([
                $paymentId,
                $customerId,
                $branchId,
                $schemeId,
                $cardId,
                $ymd,
                $a
            ]);
            $paidMonths[$ymd] = true;
            $allocated = round($allocated + $a, 2);
            $added++;
        }
        $cursor->modify('+1 month');
        $guard++;
    }

    if ($added !== $monthCount) {
        throw new RuntimeException('Could not allocate all selected Gold Monthly Card renewal months.');
    }
}
