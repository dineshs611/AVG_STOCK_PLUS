<?php
/**
 * AVG STOCK PLUS - post-save secondary processing.
 *
 * This endpoint is intentionally separate from payment.php so XAMPP/Apache
 * does not keep the bill-save response open while commission/FCM work runs.
 * The bill itself has already been committed before this endpoint is called.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/firebase_push.php';
require_once __DIR__ . '/so_commission_helpers.php';

login_required();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$token = trim((string)($_GET['job'] ?? ''));
if ($token === '' || !preg_match('/^[a-f0-9]{48}$/i', $token)) {
    http_response_code(400);
    echo json_encode(['ok'=>false,'message'=>'Invalid post-save job.']);
    exit;
}

$jobs = $_SESSION['agilavetri_post_save_jobs'] ?? [];
$job = $jobs[$token] ?? null;

if (!is_array($job)) {
    // The job may already have been processed. Treat this as harmless.
    echo json_encode(['ok'=>true,'processed'=>false]);
    exit;
}

// Remove it before processing so a refresh/retry cannot duplicate notifications.
unset($_SESSION['agilavetri_post_save_jobs'][$token]);
session_write_close();

$createdIds = array_values(array_filter(array_map('intval', (array)($job['created_ids'] ?? []))));
$isSplit = !empty($job['is_split']);
$cashPending = (float)($job['cash_pending'] ?? 0);
$method = (string)($job['method'] ?? '');
$amount = (float)($job['amount'] ?? 0);
$branchId = (int)($job['branch_id'] ?? 0);
$branchCode = (string)($job['branch_code'] ?? '');
$receipt = (string)($job['receipt'] ?? '');

try {
    // Preserve the existing SO/OA commission synchronization exactly.
    if (function_exists('sync_so_commission_ledger') && $createdIds) {
        foreach ($createdIds as $paymentId) {
            try {
                sync_so_commission_ledger($pdo, $paymentId);
            } catch (Throwable $e) {
                error_log('[AVG STOCK PLUS Billing] Commission sync skipped after save: '.$e->getMessage());
            }
        }
    }

    // Preserve the existing cash-approval notifications exactly.
    $needsCashApproval = $isSplit ? ($cashPending > 0) : ($method === 'Cash');
    if ($needsCashApproval) {
        $notifyAmount = $isSplit ? $cashPending : $amount;
        $notifyBody = 'Cash approval required · '.$branchCode.' · '.money($notifyAmount).' · Bill '.($receipt !== '' ? $receipt : ('#'.($createdIds[0] ?? '')));
        if (function_exists('agilavetri_notify_main_admins')) {
            try {
                agilavetri_notify_main_admins($pdo, 'Cash Approval Required', $notifyBody, 'cash_approvals.php');
            } catch (Throwable $e) {
                error_log('[AVG STOCK PLUS Billing] Main admin notification skipped: '.$e->getMessage());
            }
        }
        if (function_exists('agilavetri_notify_branch_heads')) {
            try {
                agilavetri_notify_branch_heads($pdo, $branchId, 'Cash Approval Request', $notifyBody, 'cash_approvals.php');
            } catch (Throwable $e) {
                error_log('[AVG STOCK PLUS Billing] Branch head notification skipped: '.$e->getMessage());
            }
        }
    }

    echo json_encode(['ok'=>true,'processed'=>true]);
} catch (Throwable $e) {
    error_log('[AVG STOCK PLUS Billing] Post-save secondary processing failed: '.$e->getMessage());
    echo json_encode(['ok'=>true,'processed'=>false]);
}
