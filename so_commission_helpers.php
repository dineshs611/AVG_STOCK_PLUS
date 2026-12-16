<?php
require_once __DIR__ . '/config.php';
if (!function_exists('so_commission_rate')) {
function so_commission_rate(string $category): float {
    return match ($category) {
        'new_business' => 0.20,
        'monthly_card_renewal' => 0.20,
        'monthly_gold_card_renewal' => 0.15,
        default => 0.0,
    };
}
}
if (!function_exists('so_commission_category_from_scheme')) {
function so_commission_category_from_scheme(string $schemeName): ?string {
    $name = mb_strtolower(trim($schemeName), 'UTF-8');
    // These schemes never earn automatic wallet commission.
    if (str_contains($name, 'land scheme')) return null;
    if (str_contains($name, 'agilan chit') && str_contains($name, 'renewal')) return null;
    // Only Monthly Gold Card Renewal gets the special 15% rate.
    if (str_contains($name, 'gold card') && str_contains($name, 'renewal')) return 'monthly_gold_card_renewal';
    // All other eligible schemes are 20%; keep this category for reporting clarity.
    if (str_contains($name, 'monthly card renewal')) return 'monthly_card_renewal';
    return 'new_business';
}
}
if (!function_exists('sync_so_commission_ledger')) {
function sync_so_commission_ledger(PDO $pdo, int $paymentId): void {
    $q = $pdo->prepare("SELECT p.id, p.receipt_no, p.branch_id, p.collection_person_name, p.collection_position, p.amount, p.paid_at, p.commission_category, s.scheme_name FROM payments p LEFT JOIN schemes s ON s.id=p.scheme_id WHERE p.id=? LIMIT 1");
    $q->execute([$paymentId]);
    $p = $q->fetch(PDO::FETCH_ASSOC);
    if (!$p) {
        $del = $pdo->prepare('DELETE FROM so_commission_ledger WHERE payment_id=?');
        $del->execute([$paymentId]);
        return;
    }
    $derivedCategory = so_commission_category_from_scheme((string)($p['scheme_name'] ?? ''));
    if ($derivedCategory === null) {
        $del = $pdo->prepare('DELETE FROM so_commission_ledger WHERE payment_id=?');
        $del->execute([$paymentId]);
        return;
    }
    $category = $derivedCategory;
    $rate = so_commission_rate($category);
    $position = strtoupper(trim((string)($p['collection_position'] ?? '')));
    // SO and OA collections earn this wallet's commission; other positions remain untouched.
    if (!in_array($position, ['SO','OA'], true) || trim((string)($p['collection_person_name'] ?? '')) === '') {
        $del = $pdo->prepare('DELETE FROM so_commission_ledger WHERE payment_id=?');
        $del->execute([$paymentId]);
        return;
    }
    $commission = round((float)$p['amount'] * $rate, 2);
    $sql = "INSERT INTO so_commission_ledger (payment_id, receipt_no, branch_id, employee_name, position, commission_category, collection_amount, commission_rate, commission_amount, paid_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE receipt_no=VALUES(receipt_no), branch_id=VALUES(branch_id), employee_name=VALUES(employee_name), position=VALUES(position), commission_category=VALUES(commission_category), collection_amount=VALUES(collection_amount), commission_rate=VALUES(commission_rate), commission_amount=VALUES(commission_amount), paid_at=VALUES(paid_at)";
    $save = $pdo->prepare($sql);
    $save->execute([$paymentId, $p['receipt_no'], (int)$p['branch_id'], trim((string)$p['collection_person_name']), $position, $category, (float)$p['amount'], $rate, $commission, $p['paid_at']]);
}
}

?>
