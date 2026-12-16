<?php
require_once __DIR__ . '/config.php';
login_required();
header('Content-Type: application/json; charset=utf-8');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['ok'=>false,'error'=>'POST required']); exit; }
$token = trim((string)($_POST['token'] ?? ''));
if ($token === '' || strlen($token) > 4096) { http_response_code(400); echo json_encode(['ok'=>false,'error'=>'Invalid token']); exit; }
try {
    require_once __DIR__ . '/firebase_push.php';
    agilavetri_fcm_ensure_table($pdo);
    $stmt = $pdo->prepare('INSERT INTO fcm_device_tokens(user_id,token,user_agent) VALUES(?,?,?) ON DUPLICATE KEY UPDATE user_id=VALUES(user_id),user_agent=VALUES(user_agent),updated_at=CURRENT_TIMESTAMP');
    $stmt->execute([(int)$_SESSION['uid'], $token, substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''),0,500)]);
    echo json_encode(['ok'=>true]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok'=>false,'error'=>'Could not save notification device.']);
}
