<?php
/**
 * AVG STOCK PLUS - Firebase Cloud Messaging helper.
 * No composer package required. Uses Firebase HTTP v1 + service-account JWT.
 */

if (!function_exists('agilavetri_fcm_ensure_table')) {
function agilavetri_fcm_ensure_table(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS fcm_device_tokens (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        token VARCHAR(4096) NOT NULL,
        user_agent VARCHAR(500) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_fcm_user_token (user_id, token(191)),
        KEY idx_fcm_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
}

if (!function_exists('agilavetri_fcm_config')) {
function agilavetri_fcm_config(): array {
    $path = getenv('AGILAVETRI_FIREBASE_SERVICE_ACCOUNT') ?: (__DIR__ . '/firebase-service-account.json');
    $vapid = getenv('AGILAVETRI_FIREBASE_VAPID_KEY') ?: '';
    $config = [
        'service_account' => $path,
        'vapid_key' => $vapid,
        'project_id' => 'agilavetri-groups',
        'app_url' => defined('AGILAVETRI_APP_URL') ? AGILAVETRI_APP_URL : 'https://collection.vjtravels.online',
    ];
    if (is_file($path)) {
        $json = json_decode((string)file_get_contents($path), true);
        if (is_array($json)) {
            if (!empty($json['project_id'])) $config['project_id'] = (string)$json['project_id'];
            $config['service_json'] = $json;
        }
    }
    return $config;
}
}

if (!function_exists('agilavetri_base64url')) {
function agilavetri_base64url(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}
}

if (!function_exists('agilavetri_fcm_access_token')) {
function agilavetri_fcm_access_token(array $service): ?string {
    if (empty($service['client_email']) || empty($service['private_key'])) return null;
    $now = time();
    $header = agilavetri_base64url(json_encode(['alg'=>'RS256','typ'=>'JWT']));
    $claim = agilavetri_base64url(json_encode([
        'iss' => $service['client_email'],
        'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
        'aud' => 'https://oauth2.googleapis.com/token',
        'iat' => $now,
        'exp' => $now + 3600,
    ]));
    $unsigned = $header . '.' . $claim;
    $signature = '';
    $ok = openssl_sign($unsigned, $signature, $service['private_key'], OPENSSL_ALGO_SHA256);
    if (!$ok) return null;
    $jwt = $unsigned . '.' . agilavetri_base64url($signature);
    $ch = curl_init('https://oauth2.googleapis.com/token');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $jwt,
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
    ]);
    $response = curl_exec($ch);
    curl_close($ch);
    if ($response === false) return null;
    $data = json_decode($response, true);
    return is_array($data) && !empty($data['access_token']) ? (string)$data['access_token'] : null;
}
}

if (!function_exists('agilavetri_fcm_send_to_tokens')) {
function agilavetri_fcm_send_to_tokens(PDO $pdo, array $tokens, string $title, string $body, string $url): void {
    $cfg = agilavetri_fcm_config();
    if (empty($cfg['service_json']) || !function_exists('curl_init') || !function_exists('openssl_sign')) return;
    $accessToken = agilavetri_fcm_access_token($cfg['service_json']);
    if (!$accessToken) return;
    $projectId = $cfg['project_id'];
    $endpoint = 'https://fcm.googleapis.com/v1/projects/' . rawurlencode($projectId) . '/messages:send';
    $url = preg_match('#^https?://#i', $url) ? $url : rtrim($cfg['app_url'], '/') . '/' . ltrim($url, '/');
    foreach (array_values(array_unique(array_filter(array_map('strval', $tokens)))) as $token) {
        $payload = [
            'message' => [
                'token' => $token,
                'notification' => [
                    'title' => $title,
                    'body' => $body,
                ],
                'data' => [
                    'url' => $url,
                    'click_action' => $url,
                ],
                'webpush' => [
                    'fcm_options' => ['link' => $url],
                    'notification' => [
                        'title' => $title,
                        'body' => $body,
                        'icon' => 'assets/agilavetri-logo.png',
                    ],
                ],
            ],
        ];
        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $accessToken,
                'Content-Type: application/json; charset=UTF-8',
            ],
        ]);
        $response = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        // Remove invalid/stale tokens so future sends stay clean.
        if ($http >= 400 && is_string($response) && (strpos($response, 'UNREGISTERED') !== false || strpos($response, 'INVALID_ARGUMENT') !== false)) {
            try {
                $del = $pdo->prepare('DELETE FROM fcm_device_tokens WHERE token=?');
                $del->execute([$token]);
            } catch (Throwable $ignored) {}
        }
    }
}
}

if (!function_exists('agilavetri_notify_users')) {
function agilavetri_notify_users(PDO $pdo, array $userIds, string $title, string $body, string $url): void {
    try {
        agilavetri_fcm_ensure_table($pdo);
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), fn($v) => $v > 0)));
        if (!$ids) return;
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $q = $pdo->prepare("SELECT token FROM fcm_device_tokens WHERE user_id IN ($placeholders)");
        $q->execute($ids);
        $tokens = $q->fetchAll(PDO::FETCH_COLUMN);
        agilavetri_fcm_send_to_tokens($pdo, $tokens, $title, $body, $url);
    } catch (Throwable $ignored) {
        error_log('[AVG STOCK PLUS FCM] ' . $ignored->getMessage());
    }
}
}

if (!function_exists('agilavetri_notify_main_admins')) {
function agilavetri_notify_main_admins(PDO $pdo, string $title, string $body, string $url): void {
    try {
        $q = $pdo->query("SELECT id FROM users WHERE LOWER(REPLACE(REPLACE(TRIM(role),'_',''),'-','')) IN ('mainadmin','admin')");
        agilavetri_notify_users($pdo, array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)), $title, $body, $url);
    } catch (Throwable $ignored) {
        error_log('[AVG STOCK PLUS FCM] Main admin lookup failed: ' . $ignored->getMessage());
    }
}
}

if (!function_exists('agilavetri_notify_branch_heads')) {
function agilavetri_notify_branch_heads(PDO $pdo, int $branchId, string $title, string $body, string $url): void {
    try {
        $q = $pdo->prepare("SELECT DISTINCT u.id
            FROM users u
            INNER JOIN branch_head_assignments bha ON bha.user_id=u.id
            WHERE bha.branch_id=?");
        $q->execute([$branchId]);
        agilavetri_notify_users($pdo, array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)), $title, $body, $url);
    } catch (Throwable $ignored) {
        error_log('[AVG STOCK PLUS FCM] Branch head lookup failed: ' . $ignored->getMessage());
    }
}
}
