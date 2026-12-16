<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/gold_monthly_helpers.php';
login_required();
header('Content-Type: application/json; charset=utf-8');

try {
    ensure_gold_monthly_table($pdo);
    ensure_gold_month_count_column($pdo);
    ensure_gold_card_schema($pdo);

    $customerId = (int)($_GET['customer_id'] ?? 0);
    $branchId   = (int)($_GET['branch_id'] ?? 0);
    if (!is_main_admin()) {
        $branchId = (int)($_SESSION['branch_id'] ?? 0);
    }

    if ($customerId < 1) {
        echo json_encode(['ok'=>true,'cards'=>[],'next_card_number'=>'']);
        exit;
    }

    $cards = [];

    // 1) Always read the card table directly. Do not join branches here:
    // a missing/changed branch display column must never make the dropdown empty.
    try {
        $q = $pdo->prepare("SELECT id, card_number, customer_id, branch_id, scheme_id,
                                   monthly_amount, status, created_at
                            FROM gold_monthly_cards
                            WHERE customer_id=?
                            ORDER BY id ASC");
        $q->execute([$customerId]);
        $cards = $q->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $cards = [];
    }

    // 2) If the card table is empty, recover the customer's card from the
    // actual Gold Monthly payment history. This works even when an older bill
    // was created before gold_card_id was introduced.
    if (!$cards) {
        try {
            $q = $pdo->prepare("SELECT p.id, p.customer_id, p.branch_id, p.scheme_id,
                                       p.amount,
                                       COALESCE(p.gold_monthly_installment,0) AS monthly_amount,
                                       COALESCE(p.gold_month_count,1) AS month_count,
                                       COALESCE(p.bill_date,DATE(p.paid_at),CURRENT_DATE) AS bill_date,
                                       COALESCE(p.gold_card_id,0) AS linked_card_id
                                FROM payments p
                                INNER JOIN schemes s ON s.id=p.scheme_id
                                WHERE p.customer_id=?
                                  AND LOWER(TRIM(COALESCE(s.scheme_name,''))) LIKE '%monthly gold card%'
                                ORDER BY p.id ASC");
            $q->execute([$customerId]);
            $legacy = $q->fetchAll(PDO::FETCH_ASSOC);

            foreach ($legacy as $row) {
                $legacyBranch = (int)($row['branch_id'] ?? 0);
                $schemeId = (int)($row['scheme_id'] ?? 0);
                if ($legacyBranch < 1 || $schemeId < 1) continue;

                $monthly = (float)($row['monthly_amount'] ?? 0);
                if (!valid_gold_monthly_installment($monthly)) {
                    $months = max(1, min(11, (int)($row['month_count'] ?? 1)));
                    $monthly = round((float)($row['amount'] ?? 0) / $months, 2);
                }
                if (!valid_gold_monthly_installment($monthly)) continue;

                $cardId = (int)($row['linked_card_id'] ?? 0);
                if ($cardId > 0) {
                    try {
                        $cq = $pdo->prepare("SELECT id FROM gold_monthly_cards WHERE id=? AND customer_id=? LIMIT 1");
                        $cq->execute([$cardId, $customerId]);
                        $cardId = (int)($cq->fetchColumn() ?: 0);
                    } catch (Throwable $ignored) { $cardId = 0; }
                }

                if ($cardId < 1) {
                    // Prefer an existing card with the same customer/branch/monthly amount.
                    try {
                        $cq = $pdo->prepare("SELECT id FROM gold_monthly_cards
                                             WHERE customer_id=? AND branch_id=? AND ABS(monthly_amount-?) < 0.01
                                             ORDER BY id ASC LIMIT 1");
                        $cq->execute([$customerId, $legacyBranch, $monthly]);
                        $cardId = (int)($cq->fetchColumn() ?: 0);
                    } catch (Throwable $ignored) {}
                }

                if ($cardId < 1) {
                    $cardId = gold_get_or_create_card(
                        $pdo,
                        $customerId,
                        $legacyBranch,
                        $schemeId,
                        $monthly,
                        null,
                        (string)($row['bill_date'] ?? '')
                    );
                }

                try {
                    $u = $pdo->prepare("UPDATE payments SET gold_card_id=? WHERE id=? AND (gold_card_id IS NULL OR gold_card_id=0)");
                    $u->execute([$cardId, (int)$row['id']]);
                } catch (Throwable $ignored) {}
            }
        } catch (Throwable $repairError) {
            // Return any cards that were already present; don't make the page fail.
        }
    }

    // 3) Re-read after recovery.
    try {
        $q = $pdo->prepare("SELECT id, card_number, customer_id, branch_id, scheme_id,
                                   monthly_amount, status, created_at
                            FROM gold_monthly_cards
                            WHERE customer_id=?
                            ORDER BY id ASC");
        $q->execute([$customerId]);
        $cards = $q->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $cards = [];
    }

    $nextCardNumber = '';
    if ($branchId > 0) {
        try { $nextCardNumber = gold_next_card_number($pdo, $branchId); } catch (Throwable $ignored) {}
    }

    echo json_encode([
        'ok'=>true,
        'cards'=>$cards,
        'next_card_number'=>$nextCardNumber
    ], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'ok'=>false,
        'error'=>'Unable to load Gold Cards: '.$e->getMessage(),
        'cards'=>[],
        'next_card_number'=>''
    ], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}
