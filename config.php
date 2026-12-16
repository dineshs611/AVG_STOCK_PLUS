<?php
/*
 * Agilavetri Billing database configuration.
 * Enter the exact credentials from Hostinger hPanel > Databases.
 * Prefer environment variables where available; never publish this file.
 */
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// OCR.space API key used by payment.php to read UPI/Bank deposit proofs.
// Paste your real key between the quotes, or set the OCR_SPACE_API_KEY environment variable.
if (!defined('OCR_SPACE_API_KEY')) {
    define('OCR_SPACE_API_KEY', 'K88420362288957');
}

$dbHost = getenv('AGILAVETRI_DB_HOST') ?: 'localhost';
$dbName = getenv('AGILAVETRI_DB_NAME') ?: 'u497402107_avgstockplus';
$dbUser = getenv('AGILAVETRI_DB_USER') ?: 'u497402107_avgstockplus';
$dbPass = getenv('AGILAVETRI_DB_PASS') ?: 'Avg8884566660@123';

try {
    $dsn = 'mysql:host=' . $dbHost . ';dbname=' . $dbName . ';charset=utf8mb4';
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_TIMEOUT            => 5,
    ]);
 } catch (PDOException $e) {
    http_response_code(500);
    exit('DATABASE ERROR: ' . $e->getMessage());

}

if (!function_exists('e')) {
function e($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}
}
if (!function_exists('login_required')) {
function login_required() {
    if (empty($_SESSION['uid'])) {
        header('Location: login.php');
        exit;
    }
}
}
if (!function_exists('admin_required')) {
function admin_required() {
    login_required();
    if (!in_array(($_SESSION['role'] ?? ''), ['main_admin', 'admin'], true)) {
        http_response_code(403);
        exit('Main Admin access required.');
    }
}
}
if (!function_exists('csrf')) {
function csrf() {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}
}
if (!function_exists('check_csrf')) {
function check_csrf() {
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        http_response_code(400);
        exit('Invalid form token.');
    }
}
}
if (!function_exists('money')) {
function money($n) {
    return '₹' . number_format((float)$n, 2);
}
}
if (!function_exists('customer_display_code')) {
function customer_display_code($id) {
    return 'AVG' . str_pad((string)(78600000 + (int)$id), 8, '0', STR_PAD_LEFT);
}
}
if (!function_exists('current_user_role')) {
function current_user_role() {
    global $pdo;
    $role = strtolower(trim((string)($_SESSION['role'] ?? 'staff')));
    if (!empty($_SESSION['uid']) && isset($pdo)) {
        try {
            $stmt = $pdo->prepare('SELECT role FROM users WHERE id=? LIMIT 1');
            $stmt->execute([(int)$_SESSION['uid']]);
            $dbRole = $stmt->fetchColumn();
            if ($dbRole !== false && $dbRole !== null && $dbRole !== '') {
                $role = strtolower(trim((string)$dbRole));
                $_SESSION['role'] = $role;
            }
        } catch (Throwable $ignored) {
            // Fall back to the role stored in the active session.
        }
    }
    return $role;
}
}
if (!function_exists('is_main_admin')) {
function is_main_admin() {
    $role = current_user_role();
    $normalizedRole = preg_replace('/[^a-z]/', '', $role);
    return in_array($normalizedRole, ['mainadmin', 'admin'], true);
}
}


if (!function_exists('is_director')) {
function is_director() {
    return current_user_role() === 'director';
}
}
if (!function_exists('director_assigned_branch_ids')) {
function director_assigned_branch_ids($userId = null) {
    global $pdo;
    $userId = $userId === null ? (int)($_SESSION['uid'] ?? 0) : (int)$userId;
    if (!$userId || !isset($pdo)) return [];
    try {
        // Safe fallback when the Director branch-assignment table is not present.
        $q = $pdo->prepare('SELECT branch_id FROM director_branch_assignments WHERE user_id=? ORDER BY branch_id');
        $q->execute([$userId]);
        return array_values(array_unique(array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN))));
    } catch (Throwable $e) {
        return [];
    }
}
}
if (!function_exists('is_branch_head')) {
function is_branch_head() { return current_user_role() === 'branch_head'; }
}
if (!function_exists('assigned_branch_ids')) {
function assigned_branch_ids($userId = null) {
    global $pdo;
    $userId = $userId === null ? (int)($_SESSION['uid'] ?? 0) : (int)$userId;
    if (!$userId || !isset($pdo)) return [];
    try {
        $q = $pdo->prepare('SELECT branch_id FROM branch_head_assignments WHERE user_id=? ORDER BY branch_id');
        $q->execute([$userId]);
        return array_values(array_unique(array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN))));
    } catch (Throwable $e) { return []; }
}
}
if (!function_exists('branch_head_can_access')) {
function branch_head_can_access($branchId) { return is_main_admin() || (is_branch_head() && in_array((int)$branchId, assigned_branch_ids(), true)); }
}

if (!function_exists('current_branch_id')) {
function current_branch_id() {
    return isset($_SESSION['branch_id']) && $_SESSION['branch_id'] !== ''
        ? (int)$_SESSION['branch_id'] : 0;
}
}


/* -------------------- AUDIT TRAIL --------------------
 * The audit table is created automatically when database permissions allow it.
 * Generic request logging records authenticated POST actions and sanitized form
 * values. Modules can call audit_log() with before/after snapshots for exact diffs.
 */
if (!function_exists('audit_log')) {
function audit_log($module, $action, $entityType = null, $entityId = null, $before = null, $after = null, $note = null) {
    global $pdo;
    if (!isset($pdo) || empty($_SESSION['uid'])) return false;
    try {
        $clean = function ($value) use (&$clean) {
            if (is_array($value)) {
                $out = [];
                foreach ($value as $k => $v) {
                    if (preg_match('/password|passwd|secret|token|csrf|otp|api.?key|credential/i', (string)$k)) continue;
                    $out[$k] = $clean($v);
                }
                return $out;
            }
            if (is_object($value)) return '[object]';
            if (is_string($value) && strlen($value) > 1500) return substr($value, 0, 1500) . '...[truncated]';
            if (is_scalar($value) || $value === null) return $value;
            return '[unsupported]';
        };
        $beforeJson = $before === null ? null : json_encode($clean($before), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $afterJson = $after === null ? null : json_encode($clean($after), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $stmt = $pdo->prepare('INSERT INTO audit_logs (user_id, user_name, user_role, branch_id, module, action, entity_type, entity_id, before_data, after_data, note, ip_address, user_agent, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())');
        return $stmt->execute([
            (int)($_SESSION['uid'] ?? 0),
            (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User'),
            (string)($_SESSION['role'] ?? ''),
            !empty($_SESSION['branch_id']) ? (int)$_SESSION['branch_id'] : null,
            substr((string)$module, 0, 100), substr((string)$action, 0, 120),
            $entityType ? substr((string)$entityType, 0, 100) : null,
            $entityId !== null ? (string)$entityId : null,
            $beforeJson, $afterJson, $note ? substr((string)$note, 0, 1000) : null,
            substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
            substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500)
        ]);
    } catch (Throwable $e) {
        // Audit logging must never break billing or collection operations.
        return false;
    }
}
}

if (!function_exists('audit_register_request_logger')) {
function audit_register_request_logger() {
    static $registered = false;
    if ($registered) return;
    $registered = true;
    register_shutdown_function(function () {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || empty($_SESSION['uid'])) return;
        $status = http_response_code();
        if ($status !== false && $status >= 400) return;
        $payload = $_POST;
        foreach (array_keys($payload) as $key) {
            if (preg_match('/password|passwd|secret|token|csrf|otp|api.?key|credential/i', (string)$key)) unset($payload[$key]);
        }
        $action = trim((string)($payload['action'] ?? $payload['do'] ?? $payload['task'] ?? $payload['operation'] ?? 'Form submitted'));
        $page = basename((string)($_SERVER['SCRIPT_NAME'] ?? 'unknown'));
        audit_log($page, 'POST: ' . $action, 'HTTP Request', null, null, $payload,
            'Authenticated form/action request completed without an HTTP error. Submitted fields are recorded; exact database old/new values require an explicit audit_log() call in that module.');
    });
}
}

// Best-effort schema setup. If CREATE permission is unavailable, import
// audit_trail_setup.sql from phpMyAdmin; application functions remain unaffected.
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS audit_logs (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT NULL,
        user_name VARCHAR(190) NOT NULL,
        user_role VARCHAR(80) NULL,
        branch_id BIGINT NULL,
        module VARCHAR(100) NOT NULL,
        action VARCHAR(120) NOT NULL,
        entity_type VARCHAR(100) NULL,
        entity_id VARCHAR(100) NULL,
        before_data LONGTEXT NULL,
        after_data LONGTEXT NULL,
        note VARCHAR(1000) NULL,
        ip_address VARCHAR(45) NULL,
        user_agent VARCHAR(500) NULL,
        created_at DATETIME NOT NULL,
        KEY idx_audit_created (created_at),
        KEY idx_audit_user (user_id, created_at),
        KEY idx_audit_branch (branch_id, created_at),
        KEY idx_audit_module (module, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    audit_register_request_logger();
} catch (Throwable $auditSetupError) {
    // Do not block the application if audit table setup is not permitted.
}

?>
