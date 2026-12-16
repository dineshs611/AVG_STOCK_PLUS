<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/gold_coin_auto.php';
login_required();

/*
 * Gold Coin Saving Scheme
 * 16-member monthly shuffle + company fixed return workflow.
 * This module keeps winner history; members are marked EXITED instead of deleted.
 */

try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS gold_coin_groups (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        group_code VARCHAR(40) NOT NULL,
        group_name VARCHAR(150) NOT NULL,
        branch_id INT NOT NULL,
        monthly_contribution DECIMAL(14,2) NOT NULL DEFAULT 0,
        fixed_gold_grams DECIMAL(14,2) NOT NULL DEFAULT 0,
        total_members TINYINT UNSIGNED NOT NULL DEFAULT 16,
        start_month DATE NOT NULL,
        status ENUM('OPEN','ACTIVE','COMPLETED','CANCELLED') NOT NULL DEFAULT 'OPEN',
        created_by INT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id), UNIQUE KEY uq_land_group_code (group_code),
        KEY idx_land_group_branch (branch_id), KEY idx_land_group_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS gold_coin_members (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        group_id INT UNSIGNED NOT NULL,
        member_no TINYINT UNSIGNED NOT NULL,
        customer_id INT NOT NULL,
        status ENUM('ACTIVE','WINNER','RETURN_PENDING','EXITED','REMOVED') NOT NULL DEFAULT 'ACTIVE',
        joined_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        exited_at DATETIME NULL,
        exit_cycle TINYINT UNSIGNED NULL,
        PRIMARY KEY (id), UNIQUE KEY uq_land_member_no (group_id, member_no),
        UNIQUE KEY uq_land_customer (group_id, customer_id),
        KEY idx_land_member_group_status (group_id,status), KEY idx_land_member_customer (customer_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS gold_coin_cycles (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        group_id INT UNSIGNED NOT NULL,
        cycle_no TINYINT UNSIGNED NOT NULL,
        cycle_month DATE NOT NULL,
        winner_member_id BIGINT UNSIGNED NULL,
        winner_customer_id INT NULL,
        gold_grams DECIMAL(14,2) NOT NULL DEFAULT 0,
        status ENUM('READY','WINNER_SELECTED','RETURN_PAID') NOT NULL DEFAULT 'READY',
        selected_at DATETIME NULL,
        gold_delivered_at DATETIME NULL,
        gold_delivery_reference VARCHAR(120) NULL,
        selected_by INT NULL,
        gold_delivered_by INT NULL,
        notes VARCHAR(500) NULL,
        PRIMARY KEY (id), UNIQUE KEY uq_land_cycle (group_id,cycle_no), KEY idx_land_cycle_status (group_id,status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS gold_coin_monthly_schedule (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        group_id INT UNSIGNED NOT NULL,
        cycle_no TINYINT UNSIGNED NOT NULL,
        cycle_month DATE NOT NULL,
        contribution_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
        gold_grams DECIMAL(14,2) NOT NULL DEFAULT 0,
        status ENUM('OPEN','LOCKED','COMPLETED') NOT NULL DEFAULT 'OPEN',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id), UNIQUE KEY uq_land_month_schedule (group_id,cycle_no),
        KEY idx_land_month_group (group_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
} catch (Throwable $e) {
    http_response_code(500);
    exit('Gold Coin Saving database setup failed: ' . e($e->getMessage()));
}

/*
 * Backward-compatible schema repair. Older Gold Coin Saving installations may already
 * have the tables with an earlier column set. CREATE TABLE IF NOT EXISTS does not
 * modify an existing table, so add any missing columns before the page queries run.
 */
try {
    $schemaColumns = function($table) use ($pdo) {
        $out = [];
        $st = $pdo->query('SHOW COLUMNS FROM `' . str_replace('`','', $table) . '`');
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) { $out[$row['Field']] = true; }
        return $out;
    };
    $ensureColumn = function($table, $column, $definition) use ($pdo, $schemaColumns) {
        $cols = $schemaColumns($table);
        if (!isset($cols[$column])) {
            $pdo->exec('ALTER TABLE `' . str_replace('`','', $table) . '` ADD COLUMN `' . str_replace('`','', $column) . '` ' . $definition);
        }
    };

    $ensureColumn('gold_coin_groups', 'group_code', "VARCHAR(40) NOT NULL DEFAULT ''");
    $ensureColumn('gold_coin_groups', 'group_name', "VARCHAR(150) NOT NULL DEFAULT ''");
    $ensureColumn('gold_coin_groups', 'branch_id', "INT NOT NULL DEFAULT 0");
    $ensureColumn('gold_coin_groups', 'monthly_contribution', "DECIMAL(14,2) NOT NULL DEFAULT 0");
    $ensureColumn('gold_coin_groups', 'variable_contribution', "TINYINT(1) NOT NULL DEFAULT 0");
    $ensureColumn('gold_coin_members', 'contribution_amount', "DECIMAL(14,2) NOT NULL DEFAULT 0");
    $ensureColumn('gold_coin_members', 'payment_id', "BIGINT UNSIGNED NULL");
    $ensureColumn('gold_coin_groups', 'fixed_gold_grams', "DECIMAL(14,2) NOT NULL DEFAULT 0");
    $ensureColumn('gold_coin_groups', 'total_members', "TINYINT UNSIGNED NOT NULL DEFAULT 16");
    $ensureColumn('gold_coin_groups', 'start_month', "DATE NOT NULL DEFAULT '2000-01-01'");
    $ensureColumn('gold_coin_groups', 'status', "ENUM('OPEN','ACTIVE','COMPLETED','CANCELLED') NOT NULL DEFAULT 'OPEN'");
    $ensureColumn('gold_coin_groups', 'created_by', "INT NULL");
    $ensureColumn('gold_coin_groups', 'created_at', "DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP");
    $ensureColumn('gold_coin_groups', 'updated_at', "DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP");

    $ensureColumn('gold_coin_members', 'group_id', "INT UNSIGNED NOT NULL");
    $ensureColumn('gold_coin_members', 'member_no', "TINYINT UNSIGNED NOT NULL DEFAULT 1");
    $ensureColumn('gold_coin_members', 'customer_id', "INT NOT NULL");
    $ensureColumn('gold_coin_members', 'status', "ENUM('ACTIVE','WINNER','RETURN_PENDING','EXITED','REMOVED') NOT NULL DEFAULT 'ACTIVE'");
    $ensureColumn('gold_coin_members', 'joined_at', "DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP");
    $ensureColumn('gold_coin_members', 'exited_at', "DATETIME NULL");
    $ensureColumn('gold_coin_members', 'exit_cycle', "TINYINT UNSIGNED NULL");

    $ensureColumn('gold_coin_cycles', 'group_id', "INT UNSIGNED NOT NULL");
    $ensureColumn('gold_coin_cycles', 'cycle_no', "TINYINT UNSIGNED NOT NULL DEFAULT 1");
    $ensureColumn('gold_coin_cycles', 'cycle_month', "DATE NOT NULL DEFAULT '2000-01-01'");
    $ensureColumn('gold_coin_cycles', 'winner_member_id', "BIGINT UNSIGNED NULL");
    $ensureColumn('gold_coin_cycles', 'winner_customer_id', "INT NULL");
    $ensureColumn('gold_coin_cycles', 'gold_grams', "DECIMAL(14,2) NOT NULL DEFAULT 0");
    $ensureColumn('gold_coin_cycles', 'status', "ENUM('READY','WINNER_SELECTED','RETURN_PAID') NOT NULL DEFAULT 'READY'");
    $ensureColumn('gold_coin_cycles', 'selected_at', "DATETIME NULL");
    $ensureColumn('gold_coin_cycles', 'gold_delivered_at', "DATETIME NULL");
    $ensureColumn('gold_coin_cycles', 'gold_delivery_reference', "VARCHAR(120) NULL");
    $ensureColumn('gold_coin_cycles', 'selected_by', "INT NULL");
    $ensureColumn('gold_coin_cycles', 'gold_delivered_by', "INT NULL");
    $ensureColumn('gold_coin_cycles', 'notes', "VARCHAR(500) NULL");
    // Monthly schedule: contribution is fixed for every member; gold coin reward changes by month.
    $pdo->exec("CREATE TABLE IF NOT EXISTS gold_coin_monthly_schedule (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        group_id INT UNSIGNED NOT NULL,
        cycle_no TINYINT UNSIGNED NOT NULL,
        cycle_month DATE NOT NULL,
        contribution_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
        gold_grams DECIMAL(14,2) NOT NULL DEFAULT 0,
        status ENUM('OPEN','LOCKED','COMPLETED') NOT NULL DEFAULT 'OPEN',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id), UNIQUE KEY uq_land_month_schedule (group_id,cycle_no),
        KEY idx_land_month_group (group_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $ensureColumn('gold_coin_monthly_schedule', 'gold_grams', "DECIMAL(14,2) NOT NULL DEFAULT 0");
} catch (Throwable $e) {
    http_response_code(500);
    exit('Gold Coin Saving schema migration failed: ' . e($e->getMessage()));
}

try { gold_coin_repair_membership_unique_indexes($pdo); } catch (Throwable $ignoredGoldIndexRepair) {}

$title = 'Gold Coin Saving Scheme';
$msg = '';
$msgType = 'success';

function gold_can_branch($branchId) {
    $branchId = (int)$branchId;
    if (is_main_admin()) return true;
    if (is_branch_head()) return in_array($branchId, assigned_branch_ids(), true);
    if (is_director()) return in_array($branchId, director_assigned_branch_ids(), true);
    return $branchId > 0 && $branchId === current_branch_id();
}
function gold_branch_id_for_user($requested) {
    $requested = (int)$requested;
    if (is_main_admin()) return $requested;
    return current_branch_id();
}
function gold_month_label($date) { return date('M Y', strtotime($date)); }
function gold_grams($grams) { return rtrim(rtrim(number_format((float)$grams,3,'.',''), '0'), '.') . ' g'; }
// Gold Coin Saving reward mapping: ₹11,000 = 1g, ₹24,000 = 2g, ... ₹1,20,000 = 10g.
// Keep all other existing business logic unchanged.
function gold_reward_grams($amount) {
    $amount = (float)$amount;
    if (abs($amount - 11000.00) < 0.01) return 1.000;
    return round($amount / 12000, 3);
}

/*
 * DISPLAY ONLY:
 * The business/database value remains ₹12,000 internally.
 * For screen display, ₹12,000 is shown as ₹11,000 as requested.
 */
function gold_display_amount($amount) {
    $amount = (float)$amount;
    if (abs($amount - 12000.00) < 0.01) return 11000.00;
    return $amount;
}
function gold_display_money($amount) {
    return money(gold_display_amount($amount));
}
/**
 * Reconcile Gold Coin Saving memberships with the actual billing records.
 *
 * If a Gold Coin Saving bill is deleted from New Payment / Bill, the customer must
 * also disappear from the current group's member list. We intentionally only
 * remove ACTIVE memberships here; WINNER / RETURN_PENDING / EXITED records are
 * historical records and must remain for winner history and audit purposes.
 *
 * Older installations may not have payment_id populated, so the fallback checks
 * for another existing Gold Coin Saving payment for the same customer, branch and
 * exact group amount. This also means deleting one of several bills for the same
 * customer will not remove that customer while another matching bill still exists.
 */
/**
 * Backfill approved Gold Coin Saving bills that were saved before automatic
 * group enrollment was working. This is intentionally limited to approved bills
 * and is idempotent by payment_id/customer membership.
 */
function gold_sync_approved_bills(PDO $pdo): void {
    try {
        $q=$pdo->query("SELECT p.id,p.branch_id,p.customer_id,p.amount,p.total_bill_amount,p.bill_date,p.paid_at
            FROM payments p
            JOIN schemes s ON s.id=p.scheme_id
            WHERE p.payment_status='approved'
              AND s.active=1
              AND s.scheme_name LIKE '%Gold Coin%'
            ORDER BY p.id ASC");
        $payments=$q->fetchAll(PDO::FETCH_ASSOC);
        foreach($payments as $p){
            $paymentId=(int)$p['id'];
            if($paymentId<=0) continue;

            $hasMembership=false;
            try{
                $mq=$pdo->prepare("SELECT id FROM gold_coin_members WHERE payment_id=? LIMIT 1");
                $mq->execute([$paymentId]);
                $hasMembership=(bool)$mq->fetchColumn();
            }catch(Throwable $ignored){}

            if($hasMembership) continue;

            try{
                $pdo->beginTransaction();
                gold_coin_auto_enroll_from_payment(
                    $pdo,
                    (int)$p['branch_id'],
                    (int)$p['customer_id'],
                    (float)($p['total_bill_amount'] ?: $p['amount']),
                    (string)($p['bill_date'] ?: substr((string)$p['paid_at'],0,10) ?: date('Y-m-d')),
                    (int)($_SESSION['uid'] ?? 0),
                    $paymentId
                );
                $pdo->commit();
            }catch(Throwable $syncError){
                if($pdo->inTransaction()) $pdo->rollBack();
                error_log('[Gold Coin Saving] Approved bill sync skipped for payment '.$paymentId.': '.$syncError->getMessage());
            }
        }
    } catch(Throwable $e) {
        error_log('[Gold Coin Saving] Approved bill backfill failed: '.$e->getMessage());
    }
}

function gold_reconcile_deleted_bill_memberships(PDO $pdo) {
    try {
        $cols = [];
        $st = $pdo->query('SHOW COLUMNS FROM payments');
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cols[$row['Field']] = true;
        }
        if (!isset($cols['customer_id'])) return;

        $hasBranch = isset($cols['branch_id']);
        $hasAmount = isset($cols['amount']);
        $schemeCol = null;
        foreach (['scheme','scheme_name','scheme_type'] as $candidate) {
            if (isset($cols[$candidate])) { $schemeCol = $candidate; break; }
        }

        // If the payments table has no usable amount field, payment_id is still
        // enough for memberships created by newer versions of the billing flow.
        $members = $pdo->query("SELECT m.id,m.group_id,m.customer_id,m.payment_id,g.branch_id,g.monthly_contribution
            FROM gold_coin_members m
            JOIN gold_coin_groups g ON g.id=m.group_id
            WHERE m.status='ACTIVE'")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($members as $m) {
            $paymentExists = false;

            if (!empty($m['payment_id']) && isset($cols['id'])) {
                $q = $pdo->prepare('SELECT id FROM payments WHERE id=? LIMIT 1');
                $q->execute([(int)$m['payment_id']]);
                $paymentExists = (bool)$q->fetchColumn();
            }

            if (!$paymentExists) {
                $where = ['customer_id=?'];
                $args = [(int)$m['customer_id']];

                if ($hasBranch) {
                    $where[] = 'branch_id=?';
                    $args[] = (int)$m['branch_id'];
                }
                if ($hasAmount) {
                    $where[] = 'ABS(amount-?) < 0.01';
                    $args[] = (float)$m['monthly_contribution'];
                }
                if ($schemeCol) {
                    $where[] = "`$schemeCol` LIKE ?";
                    $args[] = '%Gold Coin Saving%';
                }

                $sql = 'SELECT id FROM payments WHERE ' . implode(' AND ', $where) . ' ORDER BY id DESC LIMIT 1';
                $q = $pdo->prepare($sql);
                $q->execute($args);
                $paymentExists = (bool)$q->fetchColumn();
            }

            if (!$paymentExists) {
                $u = $pdo->prepare("UPDATE gold_coin_members
                    SET status='REMOVED', exited_at=COALESCE(exited_at,NOW())
                    WHERE id=? AND status='ACTIVE'");
                $u->execute([(int)$m['id']]);
            }
        }
    } catch (Throwable $e) {
        // Reconciliation must never stop the billing/gold-saving page. Existing
        // membership and winner logic remains untouched if an older DB schema
        // does not expose the expected payment columns.
    }
}

function gold_redirect($gid = 0, $msg = '') {
    $url = 'gold_coin_saving.php';
    $params = [];
    if ($gid) $params['group_id'] = $gid;
    if ($msg !== '') $params['msg'] = $msg;
    if ($params) $url .= '?' . http_build_query($params);
    header('Location: ' . $url);
    exit;
}

if (isset($_GET['msg'])) $msg = (string)$_GET['msg'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'create_group') {
            $name = trim($_POST['group_name'] ?? '');
            $branchId = gold_branch_id_for_user($_POST['branch_id'] ?? 0);
            $monthly = (float)($_POST['monthly_contribution'] ?? 0);
            // Display-only mapping: ₹11,000 on screen still represents the existing
            // internal ₹12,000 Gold Coin Saving scheme value.
            if (abs($monthly - 11000.00) < 0.01) $monthly = 12000.00;
            $currentReturn = (float)($_POST['current_gold_grams'] ?? 0);
            $start = trim($_POST['start_month'] ?? '');
            if ($monthly <= 0) throw new RuntimeException('Monthly contribution must be greater than 0.');
            if ($currentReturn < 0) throw new RuntimeException('Gold coin reward must be 0 or greater.');
            if ($name === '' || !$branchId || !$start) throw new RuntimeException('Please fill all group details correctly.');
            $return = $currentGoldGrams ?? gold_reward_grams($monthly);
            if (!gold_can_branch($branchId)) throw new RuntimeException('You do not have permission for this branch.');
            // The group name is the business identity for a branch. Never create a
            // second unfinished group with the same name, even if an older record was
            // incorrectly left ACTIVE with fewer than 16 members.
            $allowedAmounts=[12000.00,24000.00,36000.00,48000.00,60000.00,72000.00,84000.00,96000.00,108000.00,120000.00];
            $amountOk=false; foreach($allowedAmounts as $av){ if(abs($monthly-$av)<0.01){$monthly=$av;$amountOk=true;break;} }
            if(!$amountOk) throw new RuntimeException('Gold Coin Saving group amount must be ₹11,000, ₹24,000, ₹36,000, ₹48,000, ₹60,000, ₹72,000, ₹84,000, ₹96,000, ₹1,08,000 or ₹1,20,000.');
            $currentGoldGrams = gold_reward_grams($monthly);
            $dupQ = $pdo->prepare("SELECT g.*,
                (SELECT COUNT(*) FROM gold_coin_members m WHERE m.group_id=g.id AND m.status<>'REMOVED') AS member_count,
                (SELECT COUNT(*) FROM gold_coin_cycles c WHERE c.group_id=g.id) AS cycle_count
                FROM gold_coin_groups g
                WHERE g.branch_id=? AND ABS(g.monthly_contribution-?)<0.01
                  AND g.status NOT IN ('COMPLETED','CANCELLED')
                ORDER BY g.id ASC LIMIT 1");
            $dupQ->execute([$branchId, $monthly]);
            $existing = $dupQ->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                $existingMembers = (int)$existing['member_count'];
                $existingCycles = (int)$existing['cycle_count'];
                if ($existingMembers >= (int)$existing['total_members']) {
                    gold_redirect((int)$existing['id'], 'The group name ' . $existing['group_name'] . ' already belongs to ' . $existing['group_code'] . ' and is full (' . $existingMembers . '/' . $existing['total_members'] . '). No duplicate group was created.');
                }
                if ($existingCycles > 0) {
                    gold_redirect((int)$existing['id'], 'The group name ' . $existing['group_name'] . ' is already in progress as ' . $existing['group_code'] . '. No duplicate group was created.');
                }
                $pdo->prepare("UPDATE gold_coin_groups SET status='OPEN', monthly_contribution=?, fixed_gold_grams=?, start_month=? WHERE id=?")
                    ->execute([$monthly,$return,$start,(int)$existing['id']]);
                $sq = $pdo->prepare("INSERT INTO gold_coin_monthly_schedule(group_id,cycle_no,cycle_month,contribution_amount,gold_grams,status) VALUES(?,?,?,?,?,'OPEN') ON DUPLICATE KEY UPDATE contribution_amount=VALUES(contribution_amount), gold_grams=VALUES(gold_grams), status='OPEN'");
                $sq->execute([(int)$existing['id'],1,$start,$monthly,$return]);
                gold_redirect((int)$existing['id'], 'Existing group ' . $existing['group_code'] . ' opened. No separate group was created. Continue adding members to this same group.');
            }
            $dt = DateTime::createFromFormat('Y-m-d', $start);
            if (!$dt) throw new RuntimeException('Invalid start month.');
            $bq = $pdo->prepare('SELECT branch_code FROM branches WHERE id=? AND active=1 LIMIT 1');
            $bq->execute([$branchId]);
            $branchCode = strtoupper(trim((string)$bq->fetchColumn()));
            if ($branchCode === '') throw new RuntimeException('Active branch not found.');
            $safeBranch = preg_replace('/[^A-Z0-9]/', '', $branchCode);
            $prefix = 'GCS/' . $safeBranch . '/' . (int)$monthly . '/';
            $sq = $pdo->prepare('SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(group_code,'/',-1) AS UNSIGNED)),0) FROM gold_coin_groups WHERE branch_id=? AND group_code LIKE ?');
            $sq->execute([$branchId, $prefix . '%']);
            $seq = (int)$sq->fetchColumn() + 1;
            $code = $prefix . str_pad((string)$seq, 3, '0', STR_PAD_LEFT);
            $q = $pdo->prepare('INSERT INTO gold_coin_groups(group_code,group_name,branch_id,monthly_contribution,fixed_gold_grams,total_members,start_month,created_by) VALUES(?,?,?,?,?,16,?,?)');
            $q->execute([$code,$name,$branchId,$monthly,$return,$start,(int)$_SESSION['uid']]);
            $gid = (int)$pdo->lastInsertId();
            $startDt = new DateTime($start);
            $sq = $pdo->prepare('INSERT INTO gold_coin_monthly_schedule(group_id,cycle_no,cycle_month,contribution_amount,gold_grams,status) VALUES(?,?,?,?,?,?)');
            $sq->execute([$gid,1,$startDt->format('Y-m-d'),$monthly,$currentReturn,'OPEN']);
            gold_redirect($gid, 'Group created. The monthly contribution is fixed for all members. Enter/update only the current month gold coin reward when needed.');
        }

        if ($action === 'save_schedule') {
            $gid = (int)($_POST['group_id'] ?? 0);
            $gq = $pdo->prepare('SELECT * FROM gold_coin_groups WHERE id=? LIMIT 1');
            $gq->execute([$gid]);
            $g = $gq->fetch();
            if (!$g || !gold_can_branch($g['branch_id'])) throw new RuntimeException('Group access denied.');
            $return = gold_reward_grams($g['monthly_contribution']);
            if ($g['status'] === 'COMPLETED' || $g['status'] === 'CANCELLED') throw new RuntimeException('This group is already completed/cancelled.');
            $return = gold_reward_grams($g['monthly_contribution']);
            if ($return < 0) throw new RuntimeException('Gold coin reward must be 0 or greater.');
            $cycleNoQ = $pdo->prepare('SELECT COALESCE(MAX(cycle_no),0)+1 FROM gold_coin_cycles WHERE group_id=?');
            $cycleNoQ->execute([$gid]);
            $cycleNo = (int)$cycleNoQ->fetchColumn();
            if ($cycleNo > 16) throw new RuntimeException('This group has completed all 16 cycles.');
            $dt = new DateTime($g['start_month']);
            $dt->modify('+' . ($cycleNo - 1) . ' months');
            $month = $dt->format('Y-m-d');
            $ins = $pdo->prepare("INSERT INTO gold_coin_monthly_schedule(group_id,cycle_no,cycle_month,contribution_amount,gold_grams,status) VALUES(?,?,?,?,?,'OPEN') ON DUPLICATE KEY UPDATE contribution_amount=VALUES(contribution_amount), gold_grams=VALUES(gold_grams), status=IF(status='LOCKED',status,'OPEN')");
            $ins->execute([$gid,$cycleNo,(string)$month,(float)$g['monthly_contribution'],$return]);
            $pdo->prepare('UPDATE gold_coin_groups SET fixed_gold_grams=? WHERE id=?')->execute([$return,$gid]);
            gold_redirect($gid, 'Current month gold coin reward updated: ' . gold_grams($return) . ' for ' . gold_month_label($month) . '.');
        }

        if ($action === 'select_winner') {
            if (!is_main_admin()) throw new RuntimeException('Only Main Admin can select the monthly Gold Coin Saving winner.');
            $gid = (int)($_POST['group_id'] ?? 0);
            $memberId = (int)($_POST['member_id'] ?? 0);
            $return = 0;
            if ($gid <= 0 || $memberId <= 0) throw new RuntimeException('Please select a winner.');
            $pdo->beginTransaction();
            $gq = $pdo->prepare('SELECT * FROM gold_coin_groups WHERE id=? FOR UPDATE');
            $gq->execute([$gid]);
            $g = $gq->fetch();
            if (!$g || !gold_can_branch($g['branch_id'])) throw new RuntimeException('Group access denied.');
            $return = gold_reward_grams($g['monthly_contribution']);

            // Winner selection is allowed whenever the group actually contains the
            // configured number of non-removed members. Older records may have a
            // stale OPEN/status value even though the screen correctly shows 16/16.
            $memberCountQ = $pdo->prepare("SELECT COUNT(*) FROM gold_coin_members WHERE group_id=? AND status<>'REMOVED'");
            $memberCountQ->execute([$gid]);
            $memberCountForWinner = (int)$memberCountQ->fetchColumn();
            $requiredMembers = (int)$g['total_members'];
            if ($memberCountForWinner < $requiredMembers) {
                throw new RuntimeException('Group must have ' . $requiredMembers . ' members before selecting a winner.');
            }
            if ($g['status'] !== 'ACTIVE') {
                $pdo->prepare("UPDATE gold_coin_groups SET status='ACTIVE' WHERE id=?")->execute([$gid]);
                $g['status'] = 'ACTIVE';
            }

            $pendingQ = $pdo->prepare("SELECT id FROM gold_coin_cycles WHERE group_id=? AND status='WINNER_SELECTED' LIMIT 1 FOR UPDATE");
            $pendingQ->execute([$gid]);
            if ($pendingQ->fetch()) throw new RuntimeException('Previous gold coin reward is still pending. Mark the gold coin delivery as completed before selecting the next winner.');

            $cycleNoQ = $pdo->prepare('SELECT COALESCE(MAX(cycle_no),0)+1 FROM gold_coin_cycles WHERE group_id=?');
            $cycleNoQ->execute([$gid]);
            $cycleNo = (int)$cycleNoQ->fetchColumn();
            if ($cycleNo > 16) throw new RuntimeException('This group has completed all 16 cycles.');

            $start = new DateTime($g['start_month']);
            $start->modify('+' . ($cycleNo - 1) . ' months');
            $cycleMonth = $start->format('Y-m-d');

            // A member may have an older/non-ACTIVE status because of previous data fixes,
            // but if the member is still part of this group and has never won a cycle,
            // the Main Admin must be able to select that member as the monthly winner.
            // This keeps the 16-member group intact while preventing the same member
            // from being selected twice.
            $mq = $pdo->prepare("SELECT m.id,m.member_no,m.customer_id,m.status
                FROM gold_coin_members m
                WHERE m.id=? AND m.group_id=? AND m.status<>'REMOVED'
                  AND NOT EXISTS (
                    SELECT 1 FROM gold_coin_cycles c
                    WHERE c.group_id=m.group_id AND c.winner_member_id=m.id
                  )
                FOR UPDATE");
            $mq->execute([$memberId, $gid]);
            $winner = $mq->fetch();
            if (!$winner) throw new RuntimeException('The selected customer is not available for this month. The customer may have already won or may have been removed from the group.');

            // Save this month's gold coin reward together with the winner selection.
            $insSchedule = $pdo->prepare("INSERT INTO gold_coin_monthly_schedule(group_id,cycle_no,cycle_month,contribution_amount,gold_grams,status)
                VALUES(?,?,?,?,?,'OPEN')
                ON DUPLICATE KEY UPDATE contribution_amount=VALUES(contribution_amount), gold_grams=VALUES(gold_grams), status=IF(status='LOCKED',status,'OPEN')");
            $insSchedule->execute([$gid,$cycleNo,(string)$cycleMonth,(float)$g['monthly_contribution'],$return]);

            $iq = $pdo->prepare("INSERT INTO gold_coin_cycles
                (group_id,cycle_no,cycle_month,winner_member_id,winner_customer_id,gold_grams,status,selected_at,selected_by)
                VALUES(?,?,?,?,?,?, 'WINNER_SELECTED', NOW(), ?)");
            $iq->execute([$gid,$cycleNo,$cycleMonth,$winner['id'],$winner['customer_id'],$return,(int)$_SESSION['uid']]);

            $pdo->prepare("UPDATE gold_coin_monthly_schedule SET status='LOCKED', gold_grams=? WHERE group_id=? AND cycle_no=?")
                ->execute([$return,$gid,$cycleNo]);
            $pdo->prepare("UPDATE gold_coin_groups SET fixed_gold_grams=? WHERE id=?")
                ->execute([$return,$gid]);
            $pdo->prepare("UPDATE gold_coin_members SET status='RETURN_PENDING' WHERE id=? AND group_id=?")
                ->execute([$winner['id'],$gid]);

            $pdo->commit();
            gold_redirect($gid, 'Winner selected: Member ' . str_pad((string)$winner['member_no'],2,'0',STR_PAD_LEFT) . '. Gold coin reward ' . gold_grams($return) . ' is now pending.');
        }

        if ($action === 'edit_group') {
            if (!is_main_admin()) throw new RuntimeException('Only Main Admin can edit Gold Coin Saving groups.');
            $gid=(int)($_POST['group_id']??0); $name=trim($_POST['group_name']??'');
            $branchId=gold_branch_id_for_user($_POST['branch_id']??0); $monthly=(float)($_POST['monthly_contribution']??0);
            // Display-only mapping: ₹11,000 on screen still represents the existing
            // internal ₹12,000 Gold Coin Saving scheme value.
            if (abs($monthly - 11000.00) < 0.01) $monthly = 12000.00;
            $return=gold_reward_grams($monthly); $start=trim($_POST['start_month']??'');
            if($gid<=0 || $name==='' || $branchId<=0 || $monthly<=0 || $return<0 || !$start) throw new RuntimeException('Please enter valid group details.');
            $gq=$pdo->prepare('SELECT * FROM gold_coin_groups WHERE id=? LIMIT 1'); $gq->execute([$gid]); $g=$gq->fetch();
            if(!$g || !gold_can_branch($g['branch_id'])) throw new RuntimeException('Group access denied.');
            $mcq=$pdo->prepare("SELECT COUNT(*) FROM gold_coin_members WHERE group_id=? AND status<>'REMOVED'"); $mcq->execute([$gid]); $memberCount=(int)$mcq->fetchColumn();
            $ccq=$pdo->prepare('SELECT COUNT(*) FROM gold_coin_cycles WHERE group_id=?'); $ccq->execute([$gid]); $cycleCount=(int)$ccq->fetchColumn();
            if($memberCount>0 || $cycleCount>0) throw new RuntimeException('This group already has members or shuffle history. Use View / Manage to update the current month return.');
            if(!gold_can_branch($branchId)) throw new RuntimeException('You do not have permission for the selected branch.');
            $dup=$pdo->prepare("SELECT id FROM gold_coin_groups WHERE id<>? AND branch_id=? AND LOWER(TRIM(group_name))=LOWER(TRIM(?)) AND status NOT IN ('COMPLETED','CANCELLED') LIMIT 1");
            $dup->execute([$gid,$branchId,$name]); if($dup->fetch()) throw new RuntimeException('Another active/open group already uses this group name in the selected branch.');
            $dt=DateTime::createFromFormat('Y-m-d',$start); if(!$dt) throw new RuntimeException('Invalid start month.');
            $pdo->prepare("UPDATE gold_coin_groups SET group_name=?,branch_id=?,monthly_contribution=?,fixed_gold_grams=?,start_month=?,status='OPEN' WHERE id=?")->execute([$name,$branchId,$monthly,$return,$start,$gid]);
            $pdo->prepare("INSERT INTO gold_coin_monthly_schedule(group_id,cycle_no,cycle_month,contribution_amount,gold_grams,status) VALUES(?,?,?,?,?,'OPEN') ON DUPLICATE KEY UPDATE cycle_month=VALUES(cycle_month), contribution_amount=VALUES(contribution_amount), gold_grams=VALUES(gold_grams), status='OPEN'")->execute([$gid,1,$start,$monthly,$return]);
            gold_redirect($gid,'Group details updated successfully.');
        }

        if ($action === 'delete_group') {
            // Main Admin only. Force-delete only the Gold Coin Saving group data.
            // The customer master record and original billing/payment records
            // are NOT deleted by this action.
            if (!is_main_admin()) throw new RuntimeException('Only Main Admin can delete Gold Coin Saving groups.');
            $gid=(int)($_POST['group_id']??0);
            if($gid<=0) throw new RuntimeException('Invalid Gold Coin Saving group.');
            $gq=$pdo->prepare('SELECT * FROM gold_coin_groups WHERE id=? LIMIT 1');
            $gq->execute([$gid]); $g=$gq->fetch();
            if(!$g || !gold_can_branch($g['branch_id'])) throw new RuntimeException('Group access denied.');

            $pdo->beginTransaction();
            // Delete dependent records first so groups with members, removed
            // members, winner history, or monthly schedules can also be deleted.
            $pdo->prepare('DELETE FROM gold_coin_monthly_schedule WHERE group_id=?')->execute([$gid]);
            $pdo->prepare('DELETE FROM gold_coin_cycles WHERE group_id=?')->execute([$gid]);
            $pdo->prepare('DELETE FROM gold_coin_members WHERE group_id=?')->execute([$gid]);
            $pdo->prepare('DELETE FROM gold_coin_groups WHERE id=?')->execute([$gid]);
            $pdo->commit();
            gold_redirect(0,'Gold Coin Saving group deleted successfully. Customer and billing/payment records were not deleted.');
        }

        if ($action === 'add_member') {
            $gid = (int)($_POST['group_id'] ?? 0);
            $customerId = (int)($_POST['customer_id'] ?? 0);
            if ($gid <= 0) throw new RuntimeException('Please select a Gold Coin Saving group.');
            if ($customerId <= 0) throw new RuntimeException('Please select a customer.');

            // Lock the selected group while adding a member. This guarantees that
            // the 16-member limit cannot be exceeded even if two requests arrive
            // at almost the same time.
            $pdo->beginTransaction();
            $gq = $pdo->prepare('SELECT * FROM gold_coin_groups WHERE id=? LIMIT 1 FOR UPDATE');
            $gq->execute([$gid]);
            $g = $gq->fetch();
            if (!$g) throw new RuntimeException('Selected group was not found.');
            if (!gold_can_branch($g['branch_id'])) throw new RuntimeException('You do not have permission for this group.');
            $countQ = $pdo->prepare("SELECT COUNT(*) FROM gold_coin_members WHERE group_id=? AND status<>'REMOVED'");
            $countQ->execute([$gid]);
            $count = (int)$countQ->fetchColumn();

            // Older versions could leave an empty/incomplete group marked ACTIVE.
            // Re-open it automatically so the Add Member button and the POST action
            // use the same exact group until it reaches 16 members.
            if ($count < (int)$g['total_members'] && $g['status'] === 'ACTIVE') {
                $cycleCheck = $pdo->prepare('SELECT COUNT(*) FROM gold_coin_cycles WHERE group_id=?');
                $cycleCheck->execute([$gid]);
                if ((int)$cycleCheck->fetchColumn() === 0) {
                    $pdo->prepare("UPDATE gold_coin_groups SET status='OPEN' WHERE id=?")->execute([$gid]);
                    $g['status'] = 'OPEN';
                }
            }

            if ($g['status'] !== 'OPEN') throw new RuntimeException('This group is already full/active. No more members can be added to this group.');

            if ($count >= (int)$g['total_members']) {
                $pdo->prepare("UPDATE gold_coin_groups SET status='ACTIVE' WHERE id=?")->execute([$gid]);
                throw new RuntimeException('This group already has 16 members. It is now ACTIVE and cannot accept another member.');
            }

            // Resolve the customer's branch the same way the main billing module does.
            // Older customers may have customers.branch_id = NULL, while their
            // historical payment records still contain the correct branch_id.
            $cq = $pdo->prepare("SELECT c.id,c.customer_name,c.phone,
                COALESCE(c.branch_id,
                    (SELECT p0.branch_id FROM payments p0
                     WHERE p0.customer_id=c.id AND p0.branch_id IS NOT NULL
                     ORDER BY p0.paid_at ASC,p0.id ASC LIMIT 1)
                ) AS resolved_branch_id
                FROM customers c WHERE c.id=? LIMIT 1");
            $cq->execute([$customerId]);
            $c = $cq->fetch();
            if (!$c) throw new RuntimeException('Customer not found.');
            $resolvedBranch = (int)($c['resolved_branch_id'] ?? 0);
            if ($resolvedBranch > 0 && $resolvedBranch !== (int)$g['branch_id']) {
                throw new RuntimeException('Customer belongs to a different branch. Please select a customer from the selected branch.');
            }
            // Some older customers were created before customers.branch_id was added
            // and have no historical payment branch either. For a Main Admin, safely
            // assign such an unassigned customer to the selected Gold Coin Saving group branch
            // so the customer can be enrolled instead of silently failing the membership flow.
            if ($resolvedBranch === 0) {
                $uq = $pdo->prepare("UPDATE customers SET branch_id=? WHERE id=? AND (branch_id IS NULL OR branch_id=0)");
                $uq->execute([(int)$g['branch_id'], $customerId]);
            }

            $dq = $pdo->prepare("SELECT id,status FROM gold_coin_members WHERE group_id=? AND customer_id=? LIMIT 1");
            $dq->execute([$gid,$customerId]);
            $existingMember = $dq->fetch(PDO::FETCH_ASSOC);
            if ($existingMember && ($existingMember['status'] ?? '') !== 'REMOVED') {
                throw new RuntimeException('This customer is already in the selected group.');
            }

            $usedQ = $pdo->prepare("SELECT member_no FROM gold_coin_members WHERE group_id=? AND status<>'REMOVED' ORDER BY member_no");
            $usedQ->execute([$gid]);
            $used = array_map('intval', $usedQ->fetchAll(PDO::FETCH_COLUMN));
            $memberNo = 1;
            while (in_array($memberNo, $used, true)) $memberNo++;

            if ($existingMember && ($existingMember['status'] ?? '') === 'REMOVED') {
                $iq = $pdo->prepare("UPDATE gold_coin_members SET member_no=?,status='ACTIVE',joined_at=NOW(),exited_at=NULL,exit_cycle=NULL WHERE id=? AND group_id=?");
                $iq->execute([$memberNo,(int)$existingMember['id'],$gid]);
            } else {
                $iq = $pdo->prepare("INSERT INTO gold_coin_members(group_id,member_no,customer_id,status) VALUES(?,?,?,'ACTIVE')");
                $iq->execute([$gid,$memberNo,$customerId]);
            }

            // Verify that the membership row was committed against the EXACT
            // selected group. If the count did not increase, stop and show an
            // error instead of silently displaying 0/16.
            $verifyQ = $pdo->prepare("SELECT COUNT(*) FROM gold_coin_members WHERE group_id=? AND status<>'REMOVED'");
            $verifyQ->execute([$gid]);
            $newCount = (int)$verifyQ->fetchColumn();
            if ($newCount <= $count) {
                throw new RuntimeException('Member was not saved to the selected group. Please retry.');
            }

            if ($newCount >= (int)$g['total_members']) {
                $pdo->prepare("UPDATE gold_coin_groups SET status='ACTIVE' WHERE id=?")->execute([$gid]);
            }
            $pdo->commit();

            gold_redirect($gid, $newCount >= 16
                ? '16 members added to ' . $g['group_name'] . '. This group is now ACTIVE and no more members can be added.'
                : 'Member added to ' . $g['group_name'] . '. Current members: ' . $newCount . '/16.');
        }

        if ($action === 'remove_member') {
            $gid=(int)($_POST['group_id']??0);$mid=(int)($_POST['member_id']??0);
            $gq=$pdo->prepare('SELECT * FROM gold_coin_groups WHERE id=? LIMIT 1');$gq->execute([$gid]);$g=$gq->fetch();
            if(!$g || !gold_can_branch($g['branch_id'])) throw new RuntimeException('Group access denied.');
            if($g['status']!=='OPEN') throw new RuntimeException('Members cannot be removed after the group becomes ACTIVE.');
            $q=$pdo->prepare("UPDATE gold_coin_members SET status='REMOVED' WHERE id=? AND group_id=? AND status='ACTIVE'");$q->execute([$mid,$gid]);
            gold_redirect($gid,'Member removed before activation.');
        }

        if ($action === 'run_shuffle') {
            if (!is_main_admin()) throw new RuntimeException('Only Main Admin can update the Gold Coin Saving winner list.');
            $gid=(int)($_POST['group_id']??0);
            $pdo->beginTransaction();
            $gq=$pdo->prepare('SELECT * FROM gold_coin_groups WHERE id=? FOR UPDATE');$gq->execute([$gid]);$g=$gq->fetch();
            if(!$g || !gold_can_branch($g['branch_id'])) throw new RuntimeException('Group access denied.');
            if($g['status']!=='ACTIVE') throw new RuntimeException('Group must have exactly 16 members and be ACTIVE before shuffling.');
            $countQ=$pdo->prepare("SELECT COUNT(*) FROM gold_coin_members WHERE group_id=? AND status IN ('ACTIVE','WINNER','RETURN_PENDING')");$countQ->execute([$gid]);$activeCount=(int)$countQ->fetchColumn();
            if($activeCount < 1) throw new RuntimeException('No active members remain.');
            $pendingQ=$pdo->prepare("SELECT id,cycle_no FROM gold_coin_cycles WHERE group_id=? AND status='WINNER_SELECTED' LIMIT 1 FOR UPDATE");$pendingQ->execute([$gid]);
            if($pendingQ->fetch()) throw new RuntimeException('Previous gold coin reward is still pending. Mark the return as paid before the next shuffle.');
            $cycleNoQ=$pdo->prepare('SELECT COALESCE(MAX(cycle_no),0)+1 FROM gold_coin_cycles WHERE group_id=?');$cycleNoQ->execute([$gid]);$cycleNo=(int)$cycleNoQ->fetchColumn();
            if($cycleNo>16) throw new RuntimeException('This group has completed all 16 cycles.');
            $start=new DateTime($g['start_month']);$start->modify('+' . ($cycleNo-1) . ' months');$cycleMonth=$start->format('Y-m-d');
            $sq=$pdo->prepare('SELECT contribution_amount,gold_grams FROM gold_coin_monthly_schedule WHERE group_id=? AND cycle_no=? LIMIT 1 FOR UPDATE');
            $sq->execute([$gid,$cycleNo]);$scheduleRow=$sq->fetch(PDO::FETCH_ASSOC);
            if (!$scheduleRow || (float)$scheduleRow['contribution_amount'] <= 0) throw new RuntimeException('Monthly contribution amount is not configured for ' . gold_month_label($cycleMonth) . '.');
            $scheduleReturn=gold_reward_grams($scheduleRow['contribution_amount']);
            $mq=$pdo->prepare("SELECT id,member_no,customer_id FROM gold_coin_members WHERE group_id=? AND status='ACTIVE' ORDER BY member_no FOR UPDATE");$mq->execute([$gid]);$members=$mq->fetchAll();
            if(!$members) throw new RuntimeException('No ACTIVE members available for this shuffle.');
            $winner=$members[random_int(0,count($members)-1)];
            $iq=$pdo->prepare('INSERT INTO gold_coin_cycles(group_id,cycle_no,cycle_month,winner_member_id,winner_customer_id,gold_grams,status,selected_at,selected_by) VALUES(?,?,?,?,?,?,\'WINNER_SELECTED\',NOW(),?)');
            $iq->execute([$gid,$cycleNo,$cycleMonth,$winner['id'],$winner['customer_id'],$scheduleReturn,(int)$_SESSION['uid']]);
            $pdo->prepare("UPDATE gold_coin_monthly_schedule SET status='LOCKED' WHERE group_id=? AND cycle_no=?")->execute([$gid,$cycleNo]);
            $pdo->prepare("UPDATE gold_coin_members SET status='RETURN_PENDING' WHERE id=? AND group_id=?")->execute([$winner['id'],$gid]);
            $pdo->commit();
            gold_redirect($gid,'Winner selected: Member ' . str_pad((string)$winner['member_no'],2,'0',STR_PAD_LEFT) . '. Gold coin delivery is now pending.');
        }

        if ($action === 'mark_return_paid') {
            $gid=(int)($_POST['group_id']??0);$cycleId=(int)($_POST['cycle_id']??0);$ref=trim($_POST['gold_delivery_reference']??'');$notes=trim($_POST['notes']??'');
            $pdo->beginTransaction();
            $q=$pdo->prepare('SELECT c.*,g.branch_id,g.status AS group_status FROM gold_coin_cycles c JOIN gold_coin_groups g ON g.id=c.group_id WHERE c.id=? AND c.group_id=? FOR UPDATE');$q->execute([$cycleId,$gid]);$cycle=$q->fetch();
            if(!$cycle || !gold_can_branch($cycle['branch_id'])) throw new RuntimeException('Gold coin delivery record access denied.');
            if($cycle['status']!=='WINNER_SELECTED') throw new RuntimeException('This gold coin delivery is already completed or invalid.');
            $pdo->prepare("UPDATE gold_coin_cycles SET status='RETURN_PAID',gold_delivered_at=NOW(),gold_delivered_by=?,gold_delivery_reference=?,notes=? WHERE id=?")->execute([(int)$_SESSION['uid'],$ref,$notes,$cycleId]);
            $pdo->prepare("UPDATE gold_coin_members SET status='EXITED',exited_at=NOW(),exit_cycle=? WHERE id=? AND group_id=?")->execute([(int)$cycle['cycle_no'],(int)$cycle['winner_member_id'],$gid]);
            $pdo->prepare("UPDATE gold_coin_monthly_schedule SET status='COMPLETED' WHERE group_id=? AND cycle_no=?")->execute([$gid,(int)$cycle['cycle_no']]);
            $remainingQ=$pdo->prepare("SELECT COUNT(*) FROM gold_coin_members WHERE group_id=? AND status='ACTIVE'");$remainingQ->execute([$gid]);$remaining=(int)$remainingQ->fetchColumn();
            if($remaining===0){$pdo->prepare("UPDATE gold_coin_groups SET status='COMPLETED' WHERE id=?")->execute([$gid]);}
            $pdo->commit();
            gold_redirect($gid,$remaining===0?'Gold coin delivered. Group completed.':'Gold coin delivered. Winner has exited and is excluded from the next shuffle. Active members remaining: '.$remaining.'.');
        }
    } catch (Throwable $e) {
        if($pdo->inTransaction()) $pdo->rollBack();
        $msg=$e->getMessage();$msgType='error';
    }
}

$branches=[];
try {
    if(is_main_admin()) $branches=$pdo->query("SELECT id,branch_name,branch_code FROM branches WHERE active=1 ORDER BY branch_name")->fetchAll();
    elseif(is_branch_head()) { $ids=assigned_branch_ids(); if($ids){$in=implode(',',array_fill(0,count($ids),'?'));$q=$pdo->prepare("SELECT id,branch_name,branch_code FROM branches WHERE active=1 AND id IN ($in) ORDER BY branch_name");$q->execute($ids);$branches=$q->fetchAll();} }
    elseif(is_director()) { $ids=director_assigned_branch_ids(); if($ids){$in=implode(',',array_fill(0,count($ids),'?'));$q=$pdo->prepare("SELECT id,branch_name,branch_code FROM branches WHERE active=1 AND id IN ($in) ORDER BY branch_name");$q->execute($ids);$branches=$q->fetchAll();} }
    else { $q=$pdo->prepare('SELECT id,branch_name,branch_code FROM branches WHERE active=1 AND id=?');$q->execute([current_branch_id()]);$branches=$q->fetchAll(); }
} catch(Throwable $e) {$branches=[];}

// Backfill approved Gold Coin bills that were saved before automatic enrollment was fixed.
gold_sync_approved_bills($pdo);

// Keep the displayed member list synchronized with bill deletions.
gold_reconcile_deleted_bill_memberships($pdo);

$selectedGid=(int)($_GET['group_id']??0);
$groups=[];
if($branches){
  // Repair duplicate OPEN groups created by the previous amount-based logic.
  // Gold Coin Saving is one scheme per branch, so all approved bill amounts share
  // the same current OPEN group until it reaches 16 members.
  foreach($branches as $repairBranch){
    $repairBid=(int)$repairBranch['id'];
    try{
      $pdo->beginTransaction();
      $oq=$pdo->prepare("SELECT g.*,(SELECT COUNT(*) FROM gold_coin_members m WHERE m.group_id=g.id AND m.status<>'REMOVED') AS member_count
        FROM gold_coin_groups g WHERE g.branch_id=? AND g.status='OPEN' ORDER BY g.id ASC FOR UPDATE");
      $oq->execute([$repairBid]); $openRepair=$oq->fetchAll();
      $target=null;
      foreach($openRepair as $cand){
        $cc=(int)$cand['member_count'];
        if($cc >= (int)$cand['total_members']){
          $pdo->prepare("UPDATE gold_coin_groups SET status='ACTIVE' WHERE id=?")->execute([(int)$cand['id']]);
          continue;
        }
        if($target===null){
          $target=$cand;
          $pdo->prepare("UPDATE gold_coin_groups SET variable_contribution=1 WHERE id=?")->execute([(int)$target['id']]);
          continue;
        }
        $memQ=$pdo->prepare("SELECT * FROM gold_coin_members WHERE group_id=? AND status<>'REMOVED' ORDER BY member_no,id FOR UPDATE");
        $memQ->execute([(int)$cand['id']]);
        foreach($memQ->fetchAll() as $old){
          $cntQ=$pdo->prepare("SELECT COUNT(*) FROM gold_coin_members WHERE group_id=? AND status<>'REMOVED'");
          $cntQ->execute([(int)$target['id']]); $tc=(int)$cntQ->fetchColumn();
          if($tc >= (int)$target['total_members']) break;
          $dupQ=$pdo->prepare("SELECT id FROM gold_coin_members WHERE group_id=? AND customer_id=? LIMIT 1");
          $dupQ->execute([(int)$target['id'],(int)$old['customer_id']]);
          if($dupQ->fetchColumn()){
            $pdo->prepare("DELETE FROM gold_coin_members WHERE id=?")->execute([(int)$old['id']]);
            continue;
          }
          $nextQ=$pdo->prepare("SELECT COALESCE(MAX(member_no),0)+1 FROM gold_coin_members WHERE group_id=? AND status<>'REMOVED'");
          $nextQ->execute([(int)$target['id']]); $nextNo=(int)$nextQ->fetchColumn();
          $pdo->prepare("UPDATE gold_coin_members SET group_id=?,member_no=? WHERE id=?")->execute([(int)$target['id'],$nextNo,(int)$old['id']]);
        }
        $remQ=$pdo->prepare("SELECT COUNT(*) FROM gold_coin_members WHERE group_id=? AND status<>'REMOVED'");
        $remQ->execute([(int)$cand['id']]); $remaining=(int)$remQ->fetchColumn();
        $histQ=$pdo->prepare("SELECT COUNT(*) FROM gold_coin_cycles WHERE group_id=?");
        $histQ->execute([(int)$cand['id']]); $history=(int)$histQ->fetchColumn();
        if($remaining===0 && $history===0){
          $pdo->prepare("DELETE FROM gold_coin_monthly_schedule WHERE group_id=?")->execute([(int)$cand['id']]);
          $pdo->prepare("DELETE FROM gold_coin_groups WHERE id=?")->execute([(int)$cand['id']]);
        }
      }
      $pdo->commit();
    }catch(Throwable $repairErr){ if($pdo->inTransaction())$pdo->rollBack(); }
  }
  $allowedIds=array_map('intval',array_column($branches,'id'));
  $in=implode(',',array_fill(0,count($allowedIds),'?'));
  $pdo->exec("UPDATE gold_coin_groups g SET g.status='OPEN' WHERE g.status='ACTIVE' AND (SELECT COUNT(*) FROM gold_coin_members m WHERE m.group_id=g.id AND m.status<>'REMOVED') < 16 AND NOT EXISTS (SELECT 1 FROM gold_coin_cycles c WHERE c.group_id=g.id)");
  $q=$pdo->prepare("SELECT g.*,b.branch_name,b.branch_code,
    (SELECT COUNT(*) FROM gold_coin_members m WHERE m.group_id=g.id AND m.status<>'REMOVED') AS member_count,
    (SELECT COUNT(*) FROM gold_coin_members m WHERE m.group_id=g.id AND m.status='ACTIVE') AS active_count,
    (SELECT COUNT(*) FROM gold_coin_cycles c WHERE c.group_id=g.id AND c.status='RETURN_PAID') AS paid_cycles,
    (SELECT COUNT(*) FROM gold_coin_cycles c WHERE c.group_id=g.id AND c.status='WINNER_SELECTED') AS pending_cycles
    FROM gold_coin_groups g JOIN branches b ON b.id=g.branch_id WHERE g.branch_id IN ($in) ORDER BY g.id DESC");$q->execute($allowedIds);$groups=$q->fetchAll();
}

$group=null;$members=[];$cycles=[];$customers=[];$pendingCycle=null;$monthlySchedule=[];$openGroups=[];
if($selectedGid){
  $q=$pdo->prepare('SELECT g.*,b.branch_name,b.branch_code FROM gold_coin_groups g JOIN branches b ON b.id=g.branch_id WHERE g.id=? LIMIT 1');$q->execute([$selectedGid]);$group=$q->fetch();
  if($group && gold_can_branch($group['branch_id'])){
    // Weight-only repair for existing groups: keep every other group/billing rule unchanged.
    // This corrects older ₹11,000/₹12,000 first-cycle records that were stored as 0.92g.
    $fixedReward = gold_reward_grams($group['monthly_contribution']);
    if (abs((float)($group['fixed_gold_grams'] ?? 0) - $fixedReward) > 0.0005) {
        $pdo->prepare('UPDATE gold_coin_groups SET fixed_gold_grams=? WHERE id=?')->execute([$fixedReward,$selectedGid]);
        $group['fixed_gold_grams'] = $fixedReward;
    }
    $pdo->prepare('UPDATE gold_coin_monthly_schedule SET gold_grams=? WHERE group_id=? AND ABS(contribution_amount-?)<0.01 AND gold_grams<>?')
        ->execute([$fixedReward,$selectedGid,(float)$group['monthly_contribution'],$fixedReward]);
    $pdo->prepare('UPDATE gold_coin_cycles SET gold_grams=? WHERE group_id=? AND ABS((SELECT monthly_contribution FROM gold_coin_groups WHERE id=gold_coin_cycles.group_id)-?)<0.01 AND gold_grams<>?')
        ->execute([$fixedReward,$selectedGid,(float)$group['monthly_contribution'],$fixedReward]);
    // Always count members directly from gold_coin_members. Do not use count($members)
    // from a customer JOIN because a missing/changed customer row could make a real
    // membership record disappear from the displayed 0/16 count.
    $q=$pdo->prepare("SELECT m.*,c.customer_name,c.phone,c.customer_code FROM gold_coin_members m LEFT JOIN customers c ON c.id=m.customer_id WHERE m.group_id=? AND m.status<>'REMOVED' ORDER BY m.member_no");$q->execute([$selectedGid]);$members=$q->fetchAll();
    $memberCountQ=$pdo->prepare("SELECT COUNT(*) FROM gold_coin_members WHERE group_id=? AND status<>'REMOVED'");
    $memberCountQ->execute([$selectedGid]);
    $memberCountNow=(int)$memberCountQ->fetchColumn();
    // Safety sync: if an older database already has 16 members but the group status
    // was not updated, lock it immediately so a 21st member cannot be added.
    if ($memberCountNow >= (int)$group['total_members'] && $group['status'] === 'OPEN') {
        $pdo->prepare("UPDATE gold_coin_groups SET status='ACTIVE' WHERE id=? AND status='OPEN'")->execute([$selectedGid]);
        $group['status'] = 'ACTIVE';
    } elseif ($memberCountNow < (int)$group['total_members'] && $group['status'] === 'ACTIVE') {
        $cq = $pdo->prepare("SELECT COUNT(*) FROM gold_coin_cycles WHERE group_id=?");
        $cq->execute([$selectedGid]);
        if ((int)$cq->fetchColumn() === 0) {
            $pdo->prepare("UPDATE gold_coin_groups SET status='OPEN' WHERE id=? AND status='ACTIVE'")->execute([$selectedGid]);
            $group['status'] = 'OPEN';
        }
    }
    $q=$pdo->prepare("SELECT c.*,m.member_no,cu.customer_name,cu.phone,COALESCE(s.contribution_amount,0) AS contribution_amount, COALESCE(s.gold_grams,c.gold_grams) AS schedule_return FROM gold_coin_cycles c JOIN gold_coin_members m ON m.id=c.winner_member_id JOIN customers cu ON cu.id=c.winner_customer_id LEFT JOIN gold_coin_monthly_schedule s ON s.group_id=c.group_id AND s.cycle_no=c.cycle_no WHERE c.group_id=? ORDER BY c.cycle_no DESC");$q->execute([$selectedGid]);$cycles=$q->fetchAll();
    $q=$pdo->prepare("SELECT * FROM gold_coin_monthly_schedule WHERE group_id=? ORDER BY cycle_no");$q->execute([$selectedGid]);$monthlySchedule=$q->fetchAll();
    foreach($cycles as $cy){if($cy['status']==='WINNER_SELECTED'){$pendingCycle=$cy;break;}}
    $q=$pdo->prepare("SELECT c.id,c.customer_name,c.phone,c.customer_code,
        COALESCE(c.branch_id,
            (SELECT p0.branch_id FROM payments p0
             WHERE p0.customer_id=c.id AND p0.branch_id IS NOT NULL
             ORDER BY p0.paid_at ASC,p0.id ASC LIMIT 1)
        ) AS resolved_branch_id
        FROM customers c
        WHERE (
            COALESCE(c.branch_id,
                (SELECT p1.branch_id FROM payments p1
                 WHERE p1.customer_id=c.id AND p1.branch_id IS NOT NULL
                 ORDER BY p1.paid_at ASC,p1.id ASC LIMIT 1)
            )=?
            OR COALESCE(c.branch_id,
                (SELECT p2.branch_id FROM payments p2
                 WHERE p2.customer_id=c.id AND p2.branch_id IS NOT NULL
                 ORDER BY p2.paid_at ASC,p2.id ASC LIMIT 1)
            ) IS NULL
        )
        ORDER BY c.customer_name");
    $q->execute([$group['branch_id']]);$customers=$q->fetchAll();
    // Show only OPEN groups in the member-assignment selector. A full 16/16 group
    // becomes ACTIVE automatically and is therefore never offered for new members.
    $oq=$pdo->prepare("SELECT id,group_code,group_name,member_count FROM (
        SELECT g.id,g.group_code,g.group_name,
               (SELECT COUNT(*) FROM gold_coin_members m WHERE m.group_id=g.id AND m.status<>'REMOVED') AS member_count
        FROM gold_coin_groups g
        WHERE g.branch_id=? AND g.status='OPEN'
    ) x WHERE member_count < 16 ORDER BY id DESC");
    $oq->execute([(int)$group['branch_id']]);$openGroups=$oq->fetchAll();
  } else {$group=null;$msg='Group not found or you do not have access.';$msgType='error';}
}

require 'header.php';
?>
<style>
.gold-hero{background:linear-gradient(135deg,#0d63d7,#5b21b6);color:#fff;border-radius:20px;padding:28px 30px;margin-bottom:18px;box-shadow:0 12px 30px rgba(30,64,175,.18)}
.gold-hero h1{margin:0 0 8px;font-size:30px}.gold-hero p{margin:0;opacity:.92}.gold-grid{display:grid;grid-template-columns:340px 1fr;gap:18px}.gold-card{background:#fff;border:1px solid #dbe5f2;border-radius:16px;padding:18px;box-shadow:0 7px 20px rgba(15,23,42,.06)}.gold-card h2,.gold-card h3{margin-top:0}.gold-form label{display:block;font-weight:700;margin:12px 0 5px}.gold-form input,.gold-form select,.gold-form textarea{width:100%;box-sizing:border-box;padding:11px 12px;border:1px solid #cbd5e1;border-radius:9px;background:#fff}.gold-btn{border:0;border-radius:9px;padding:10px 15px;font-weight:800;cursor:pointer;background:#1268d9;color:#fff}.gold-btn.green{background:#129447}.gold-btn.orange{background:#e67e00}.gold-btn.red{background:#dc2626}.gold-btn.gray{background:#475569}.gold-btn:disabled{opacity:.5;cursor:not-allowed}.gold-note{padding:12px;border-radius:10px;background:#f0f7ff;color:#23446c;margin:10px 0}.gold-ok{padding:12px;border-radius:10px;background:#e9f9ef;color:#146c35;margin:10px 0}.gold-error{padding:12px;border-radius:10px;background:#feecec;color:#a61b1b;margin:10px 0}.gold-stats{display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin:15px 0}.gold-stat{padding:15px;border-radius:12px;background:#f8fafc;border:1px solid #e2e8f0}.gold-stat b{display:block;font-size:24px;margin-top:5px}.gold-schedule-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:7px;margin-top:4px}.gold-month-input{border:1px solid #e2e8f0;background:#f8fafc;border-radius:8px;padding:7px}.gold-month-input span{display:block;font-size:11px;font-weight:800;color:#475569;margin-bottom:4px}.gold-month-input input{padding:7px 8px!important;font-weight:700}.gold-schedule-table{width:100%;border-collapse:collapse}.gold-schedule-table th,.gold-schedule-table td{padding:8px;border-bottom:1px solid #e5e7eb}.gold-schedule-table th{background:#f1f5f9;text-align:left}.gold-schedule-table input{max-width:150px;padding:8px;border:1px solid #cbd5e1;border-radius:7px}.gold-table{width:100%;border-collapse:collapse}.gold-table th,.gold-table td{padding:10px;border-bottom:1px solid #e5e7eb;text-align:left;vertical-align:top}.gold-table th{background:#f1f5f9}.gold-badge{display:inline-block;padding:5px 9px;border-radius:999px;font-size:12px;font-weight:800}.active-b{background:#dcfce7;color:#166534}.pending-b{background:#fef3c7;color:#92400e}.exit-b{background:#e2e8f0;color:#475569}.winner-b{background:#dbeafe;color:#1d4ed8}.gold-actions{display:flex;gap:8px;flex-wrap:wrap}.cycle-box{border:1px solid #dbe5f2;border-radius:12px;padding:15px;margin:10px 0;background:#fbfdff}.cycle-box.pending{border-color:#f59e0b;background:#fffaf0}.cycle-box.paid{border-color:#22c55e;background:#f0fdf4}.small{font-size:12px;color:#64748b}.gold-select-link{display:inline-block;margin-bottom:6px}.gold-scroll{overflow:auto}@media(max-width:900px){.gold-grid{grid-template-columns:1fr}.gold-stats{grid-template-columns:repeat(2,1fr)}}
</style>
<script>document.addEventListener("DOMContentLoaded",function(){var a=document.querySelector("[name=monthly_contribution]");var w=document.getElementById("gold_weight_create");if(a&&w){var f=function(){var v=parseFloat(a.value||0);var g=Math.abs(v-11000)<0.01?1:(v/12000);w.value=g.toFixed(3);};a.addEventListener("input",f);f();}});</script>

<div class="gold-hero"><h1>Gold Coin Saving Scheme</h1><p>16-member monthly shuffle • fixed gold coin reward • winner exit • complete group history</p></div>
<?php if($msg!==''): ?><div class="<?= $msgType==='error'?'gold-error':'gold-ok' ?>"><?=e($msg)?></div><?php endif; ?>

<div class="gold-grid">
<section class="gold-card">
<h2>Create Group</h2>
<form class="gold-form" method="post">
<input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="create_group">
<label>Group Name</label><input name="group_name" value="Gold Coin Group <?=date('Y-m')?>" required>
<div class="small" style="margin-top:6px">For each branch, each bill amount has its own group series. ₹11,000 bills go only to the ₹11,000 group; ₹24,000 bills go only to the ₹24,000 group, and so on. A new group starts after that amount group reaches 16/16.</div>
<label>Branch</label><select name="branch_id" required><option value="">Select branch</option><?php foreach($branches as $b): ?><option value="<?=$b['id']?>"><?=e($b['branch_name'].' ('.$b['branch_code'].')')?></option><?php endforeach; ?></select>
<label>Member Bill Amount / Group Setting (₹)</label>
<input type="number" name="monthly_contribution" min="1" step="0.01" value="11000" required>
<div class="small" style="margin-top:6px">Each group is fixed to one bill amount. Allowed amounts: ₹11,000 / ₹24,000 / ₹36,000 / ₹48,000 / ₹60,000 / ₹72,000 / ₹84,000 / ₹96,000 / ₹1,08,000 / ₹1,20,000. Example: the ₹24,000 group accepts only ₹24,000 Gold Coin Saving bills and awards 2g.</div>
<label>Gold Coin Weight</label>
<input type="number" name="current_gold_grams" id="gold_weight_create" min="0.001" step="0.001" value="1.000" readonly required>
<div class="small" style="margin-top:6px">Fixed automatically: ₹11,000=1g, ₹24,000=2g, ₹36,000=3g ... ₹1,20,000=10g.</div>
<label>Total Members</label><input type="number" value="16" readonly>
<label>Start Month</label><input type="date" name="start_month" value="<?=date('Y-m-01')?>" required>
<br><button class="gold-btn" type="submit">Create / Open Group</button>
</form>
<?php $editGid=(int)($_GET['edit_group']??0); $editGroup=null; if($editGid){$eq=$pdo->prepare('SELECT * FROM gold_coin_groups WHERE id=? LIMIT 1');$eq->execute([$editGid]);$editGroup=$eq->fetch(); if($editGroup && !gold_can_branch($editGroup['branch_id'])) $editGroup=null;} ?>
<?php if($editGroup && is_main_admin()): ?>
<hr style="margin:18px 0;border:0;border-top:1px solid #e5e7eb">
<h3>Edit Group</h3><div class="small">Only empty groups can be edited. Groups with members/history use View / Manage for current-month return updates.</div>
<form class="gold-form" method="post">
<input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="edit_group"><input type="hidden" name="group_id" value="<?=$editGroup['id']?>">
<label>Group Name</label><input name="group_name" value="<?=e($editGroup['group_name'])?>" required>
<label>Branch</label><select name="branch_id" required><?php foreach($branches as $b): ?><option value="<?=$b['id']?>" <?=((int)$b['id']===(int)$editGroup['branch_id']?'selected':'')?>><?=e($b['branch_name'].' ('.$b['branch_code'].')')?></option><?php endforeach; ?></select>
<label>Member Bill Amount / Group Setting (₹)</label><input type="number" name="monthly_contribution" min="0.01" step="0.01" value="<?=e(number_format(gold_display_amount((float)$editGroup['monthly_contribution']),2,'.',''))?>" required>
<label>Gold Coin Weight</label><input type="number" name="current_gold_grams" min="0.001" step="0.001" value="<?=e(number_format((float)($editGroup['fixed_gold_grams']??0),3,'.',''))?>" readonly required>>
<label>Start Month</label><input type="date" name="start_month" value="<?=e($editGroup['start_month'])?>" required>
<br><button class="gold-btn green" type="submit">Save Group Changes</button> <a class="gold-btn gray" href="gold_coin_saving.php">Cancel</a>
</form>
<?php endif; ?>
<div class="gold-note"><b>Rule:</b> Each amount has a separate group series for each branch. A ₹11,000 bill can never enter a ₹24,000 group. Each amount group becomes ACTIVE only after exactly 16 members are added.</div>
</section>

<section class="gold-card">
<div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
<h2 style="margin:0">Groups</h2>
<a class="gold-btn green" href="gold_coin_saving_report.php">📊 Gold Coin Saving Excel Report</a>
</div>
<div class="gold-scroll"><table class="gold-table"><tr><th>Group</th><th>Branch</th><th>Member Bill Amount</th><th>Current Return</th><th>Members</th><th>Status</th><th>Action</th></tr>
<?php if(!$groups): ?><tr><td colspan="7">No Gold Coin Saving groups created.</td></tr><?php endif; ?>
<?php foreach($groups as $g): ?><tr><td><b><?=e($g['group_code'])?></b><br><span class="small"><?=e($g['group_name'])?></span></td><td><?=e($g['branch_name'].' ('.$g['branch_code'].')')?></td><td><?=((float)$g['monthly_contribution']>0 ? gold_display_money($g['monthly_contribution']) : '—')?></td><td><?=gold_grams($g['fixed_gold_grams'])?></td><td><?=$g['member_count']?> / <?=e((int)$g['total_members'])?><br><span class="small">Active: <?=$g['active_count']?></span></td><td><span class="gold-badge <?=($g['status']==='ACTIVE'?'active-b':($g['status']==='COMPLETED'?'exit-b':'pending-b'))?>"><?=e($g['status'])?></span><?php if($g['pending_cycles']): ?><br><span class="gold-badge pending-b">GOLD PENDING</span><?php endif; ?></td><td><div class="gold-actions"><a class="gold-btn gray gold-select-link" href="gold_coin_saving.php?group_id=<?=$g['id']?>">Customer Details</a><a class="gold-btn" href="gold_coin_saving.php?group_id=<?=$g['id']?>">View / Manage</a><?php if(is_main_admin()): ?><a class="gold-btn" href="gold_coin_saving.php?edit_group=<?=$g['id']?>">Edit</a><form method="post" style="display:inline" onsubmit="return confirm('Delete this Gold Coin Saving group permanently? Customer and billing/payment records will not be deleted.');"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="delete_group"><input type="hidden" name="group_id" value="<?=$g['id']?>"><button class="gold-btn red" type="submit">Delete</button></form><?php endif; ?></div></td></tr><?php endforeach; ?></table></div>
</section>
</div>

<?php if($group): ?>
<div class="gold-card" style="margin-top:18px">
<h2><?=e($group['group_code'].' — '.$group['group_name'])?></h2>
<?php if($group['status']==='OPEN' && $memberCountNow < (int)$group['total_members']): ?>

<?php endif; ?>
<div class="gold-note" style="margin-top:0"><b>Selected Group:</b> <?=e($group['group_name'])?> (<?=e($group['group_code'])?>) — <b><?=$memberCountNow?> / <?=e((int)$group['total_members'])?></b> members saved in this group.</div>
<div class="gold-stats">
<div class="gold-stat">Total Members<b><?=$memberCountNow?> / <?=e((int)$group['total_members'])?></b></div>
<div class="gold-stat">Active Members<b><?=$group['status']==='COMPLETED'?0:count(array_filter($members,fn($m)=>$m['status']==='ACTIVE'))?></b></div>
<div class="gold-stat">Paid Cycles<b><?=count(array_filter($cycles,fn($c)=>$c['status']==='RETURN_PAID'))?></b></div>
<div class="gold-stat">Gold Pending<b><?= $pendingCycle ? 1 : 0 ?></b></div>
</div>

<div class="gold-card" style="margin:0 0 18px;background:#fbfdff">
<h3 style="margin-bottom:8px">Gold Coin Reward — Current Month Only</h3>
<?php
$currentCycleNo = $pendingCycle ? (int)$pendingCycle['cycle_no'] : (count($cycles) + 1);
if ($currentCycleNo > 16) $currentCycleNo = 16;
$currentDt = new DateTime($group['start_month']);
$currentDt->modify('+' . ($currentCycleNo - 1) . ' months');
$currentSchedule = null;
foreach ($monthlySchedule as $ss) { if ((int)$ss['cycle_no'] === $currentCycleNo) { $currentSchedule = $ss; break; } }
$currentReturn = $currentSchedule ? gold_reward_grams($currentSchedule['contribution_amount']) : gold_reward_grams($group['monthly_contribution']);
$currentLocked = $currentSchedule && $currentSchedule['status'] === 'LOCKED';
?>
<div class="gold-note"><b>Month <?=$currentCycleNo?> — <?=e($currentDt->format('M Y'))?></b><br>This is an amount-specific Gold Coin Saving group. This group accepts <b>₹<?=number_format(gold_display_amount((float)$group['monthly_contribution']),0)?> bills only</b>. A different bill amount is stored in its own amount group.</div>
<?php if(is_main_admin() && !$pendingCycle && $currentCycleNo <= 16 && !$currentLocked): ?>
<form method="post" class="gold-form">
<input type="hidden" name="csrf" value="<?=e(csrf())?>">
<input type="hidden" name="action" value="select_winner">
<input type="hidden" name="group_id" value="<?=$group['id']?>">
<div class="gold-grid" style="grid-template-columns:1fr 1fr">
<div>
<label>Winner Customer for <?=e($currentDt->format('M Y'))?></label>
<select name="member_id" required>
<option value="">Select winner customer</option>
<?php
// Winner candidates are all non-removed members who have NOT already won a cycle.
// Do not rely only on status='ACTIVE' here because older group records may contain
// valid members with a stale/non-active status after a previous delete/data repair.
$winnerCandidates = [];
$wonMemberIds = [];
foreach ($cycles as $wc) {
    if (!empty($wc['winner_member_id'])) $wonMemberIds[(int)$wc['winner_member_id']] = true;
}
foreach ($members as $wm) {
    if (($wm['status'] ?? '') === 'REMOVED') continue;
    if (isset($wonMemberIds[(int)$wm['id']])) continue;
    $winnerCandidates[] = $wm;
}
?>
<?php foreach($winnerCandidates as $wm): ?>
<option value="<?=$wm['id']?>"><?=e($wm['customer_name']??('Customer #'.$wm['customer_id']))?> — <?=e($wm['phone']??'')?> (Member <?=str_pad((string)$wm['member_no'],2,'0',STR_PAD_LEFT)?>)</option>
<?php endforeach; ?>
</select>
<?php if (empty($winnerCandidates)): ?>
<div class="small" style="margin-top:6px;color:#b45309">No eligible customer is available for this month. Check the group members and previous winner history.</div>
<?php endif; ?>
</div>
<div>
<label>Gold Coin Weight for <?=e($currentDt->format('M Y'))?></label>
<input type="number" name="winner_gold_grams" min="0.001" step="0.001" value="<?=e(number_format($currentReturn,3,'.',''))?>" readonly required>
</div>
</div>
<div class="gold-note" style="margin-top:12px;background:#ecfdf5;border-color:#86efac;color:#166534">
<b>Save Winner + Gold Reward:</b> Select the customer who is the winner for this month. The gold weight is fixed automatically from the group amount and both are saved in the monthly history.
</div>
<br><button class="gold-btn green" type="submit" onclick="return confirm('Save this customer as the winner and lock this month gold reward?');">✓ Save Winner & Return Amount</button>
</form>
<?php elseif($pendingCycle): ?>
<div class="gold-note" style="background:#fff7ed;border-color:#fdba74;color:#9a3412">
<b>Current Month Winner:</b> <?=e($pendingCycle['customer_name']??'')?> — <b>Gold: <?=gold_grams(gold_reward_grams($pendingCycle['contribution_amount'] ?? $group['monthly_contribution']))?></b>. The gold coin delivery is pending. Mark it as DELIVERED below before moving to the next month.
</div>
<?php elseif($currentLocked): ?>
<div class="gold-note">This month's gold reward is already locked/processed. The next month's return will be entered after the current cycle is completed.</div>
<?php endif; ?>
<div class="small" style="margin-top:10px">Previous months remain in the history below. You do not need to enter all 16 months in advance.</div>
</div>

<?php if($group['status']==='OPEN' && $memberCountNow < (int)$group['total_members']): ?>
<div class="gold-note" style="background:#ecfdf5;border-color:#86efac;color:#166534">
<b>Automatic Member Enrollment:</b> Customers are added to this Gold Coin Saving group automatically when a Gold Coin Saving Scheme bill is successfully saved from <b>New Payment / Bill</b>.
<br><br>
Allowed bill amounts: <b>₹11,000, ₹24,000, ₹36,000, ₹48,000, ₹60,000, ₹72,000, ₹84,000, ₹96,000, ₹1,08,000 and ₹1,20,000</b>. The system uses the customer's selected branch <b>and exact bill amount</b>, adds the customer to that amount's current OPEN group, and starts the next group for that same amount after 16 members.
</div>
<div class="gold-card" style="margin:0 0 18px;background:#fbfdff">
<h3 style="margin-bottom:8px">Group Customer Details</h3>
<div class="gold-note"><b>Branch:</b> <?=e($group['branch_name']??'')?> &nbsp; | &nbsp; <b>Group:</b> <?=e($group['group_code'])?> &nbsp; | &nbsp; <b>Bill Amount:</b> <?=gold_display_money($group['monthly_contribution'])?></div>
<div class="gold-scroll"><table class="gold-table"><tr><th>No.</th><th>Customer Name</th><th>Phone Number</th><th>Customer Code</th><th>Bill Amount</th><th>Status</th></tr><?php foreach($members as $m): ?><tr><td><b><?=str_pad($m['member_no'],2,'0',STR_PAD_LEFT)?></b></td><td><b><?=e($m['customer_name']??'Customer #'.$m['customer_id'])?></b></td><td><?=e($m['phone']??'')?></td><td><?=e($m['customer_code']??'—')?></td><td><?=gold_display_money((float)($m['contribution_amount']??$group['monthly_contribution']))?></td><td><span class="gold-badge <?=in_array($m['status'],['ACTIVE'],true)?'active-b':(in_array($m['status'],['WINNER','RETURN_PENDING'],true)?'pending-b':'exit-b')?>"><?=e($m['status'])?></span></td></tr><?php endforeach; ?><?php if(!$members): ?><tr><td colspan="6">No customers have been added to this group yet.</td></tr><?php endif; ?></table></div>
</div>
<?php else: ?>
<div class="gold-note"><b>Group Full:</b> <?=$memberCountNow?> / <?=e((int)$group['total_members'])?> members. This group is <b>ACTIVE</b>; new members cannot be added to it. Each month, run the shuffle once. The previous month's gold coin delivery must be marked DELIVERED before the next shuffle.</div>
<div class="gold-actions">
<?php if(is_main_admin() && !$pendingCycle && $group['status']==='ACTIVE'): ?>
<div class="gold-note" style="background:#eff6ff;border-color:#93c5fd;color:#1e3a8a"><b>Winner Selection:</b> Use the <b>Gold Coin Reward — Current Month Only</b> section above to select the exact customer winner and enter the gold coin reward amount.</div>
<?php elseif(!is_main_admin()): ?>
<div class="gold-note"><b>Winner List:</b> Only Main Admin can update/select the monthly winner.</div>
<?php else: ?>
<button class="gold-btn orange" disabled>Winner Gold Pending</button>
<?php endif; ?>
</div>
<?php endif; ?>
</div>

<div class="gold-card" style="margin-top:18px">
<h2>Members & Winner History</h2>
<div class="gold-scroll"><table class="gold-table"><tr><th>No.</th><th>Customer Name</th><th>Phone Number</th><th>Status</th><th>Exit Cycle</th><th>Exit Date</th></tr><?php foreach($members as $m): ?><tr><td><?=str_pad($m['member_no'],2,'0',STR_PAD_LEFT)?></td><td><b><?=e($m['customer_name'])?></b></td><td><?=e($m['phone'])?></td><td><span class="gold-badge <?=in_array($m['status'],['ACTIVE'],true)?'active-b':(in_array($m['status'],['WINNER','RETURN_PENDING'],true)?'pending-b':'exit-b')?>"><?=e($m['status'])?></span></td><td><?=e($m['exit_cycle']??'—')?></td><td><?=e($m['exited_at']??'—')?></td></tr><?php endforeach; ?></table></div>
</div>

<div class="gold-card" style="margin-top:18px">
<h2>Monthly Winner & Return History</h2>
<?php if(!$cycles): ?>
<div class="gold-note">No monthly winner has been selected yet. Once 16 members are ACTIVE, select the winner and enter the gold coin reward amount above.</div>
<?php else: ?>
<div class="gold-scroll">
<table class="gold-table">
<tr><th>Month</th><th>Winner Customer</th><th>Member</th><th>Gold Coin</th><th>Status</th></tr>
<?php foreach(array_reverse($cycles) as $hc): ?>
<tr>
<td><b><?=e(gold_month_label($hc['cycle_month']))?></b></td>
<td><b><?=e($hc['customer_name']??'')?></b><br><span class="small"><?=e($hc['phone']??'')?></span></td>
<td><?=str_pad((string)$hc['member_no'],2,'0',STR_PAD_LEFT)?></td>
<td><b><?=gold_grams(gold_reward_grams($hc['contribution_amount'] ?? $group['monthly_contribution']))?></b></td>
<td><span class="gold-badge <?= $hc['status']==='WINNER_SELECTED'?'pending-b':'active-b' ?>"><?=e($hc['status']==='WINNER_SELECTED'?'GOLD PENDING':'GOLD DELIVERED')?></span></td>
</tr>
<?php endforeach; ?>
</table>
</div>
<?php endif; ?>
<?php foreach(array_reverse($cycles) as $c): ?>
<div class="cycle-box <?= $c['status']==='WINNER_SELECTED'?'pending':'paid' ?>">
<div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap"><div><b>Cycle <?=$c['cycle_no']?> — <?=e(gold_month_label($c['cycle_month']))?></b><br>Member Bill Amounts: <b>₹11,000 – ₹1,20,000</b><br>Winner: <b>Member <?=str_pad($c['member_no'],2,'0',STR_PAD_LEFT)?></b> — <?=e($c['customer_name'])?></div><div><b>Gold: <?=gold_grams(gold_reward_grams($c['contribution_amount'] ?? $group['monthly_contribution']))?></b><br><span class="gold-badge <?= $c['status']==='WINNER_SELECTED'?'pending-b':'active-b' ?>"><?=e($c['status']==='WINNER_SELECTED'?'GOLD PENDING':'GOLD DELIVERED')?></span></div></div>
<?php if($c['status']==='WINNER_SELECTED'): ?><hr><form class="gold-form" method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="mark_return_paid"><input type="hidden" name="group_id" value="<?=$group['id']?>"><input type="hidden" name="cycle_id" value="<?=$c['id']?>"><div class="gold-grid" style="grid-template-columns:1fr 1fr"><div><label>Gold Delivery Reference</label><input name="gold_delivery_reference" placeholder="UTR / transaction reference"></div><div><label>Notes</label><input name="notes" placeholder="Optional notes"></div></div><br><button class="gold-btn green" type="submit" onclick="return confirm('Confirm that the gold coin reward has been paid? The winner will be marked EXITED and excluded from the next shuffle.');">✓ Mark Gold Coin Delivered & Exit Winner</button></form><?php else: ?><div class="small" style="margin-top:8px">Paid: <?=e($c['gold_delivered_at']??'')?><?php if(!empty($c['gold_delivery_reference'])): ?> • Ref: <?=e($c['gold_delivery_reference'])?><?php endif; ?></div><?php endif; ?>
</div>
<?php endforeach; ?>
</div>
<?php endif; ?>
<?php require 'footer.php'; ?>
