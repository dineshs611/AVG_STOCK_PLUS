<?php
require_once __DIR__ . '/config.php';

$message = '';
$error = '';

try {
    // Create this initial account only when the users table has no rows.
    $count = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    if ($count > 0) {
        http_response_code(403);
        exit('Setup is locked because the users table already contains an account. Delete setup_admin.php.');
    }
} catch (Throwable $e) {
    http_response_code(500);
    exit('Could not read the users table. Confirm that the database schema has been imported.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['setup_token'] ?? '', $_POST['setup_token'] ?? '')) {
        $error = 'Invalid form token. Refresh the page and try again.';
    } else {
        $fullName = trim((string)($_POST['full_name'] ?? ''));
        $username = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $confirm  = (string)($_POST['confirm_password'] ?? '');

        if ($fullName === '' || !preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $username)) {
            $error = 'Enter a name and a username of 3–50 letters/numbers (._- allowed).';
        } elseif (strlen($password) < 6) {
            $error = 'Use a password with at least 6 characters.';
        } elseif ($password !== $confirm) {
            $error = 'Passwords do not match.';
        } else {
            try {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare(
                    'INSERT INTO users
                    (username, password_hash, full_name, role, position, reporting_abm_user_id, active, created_at, branch_id)
                    VALUES (:username, :password_hash, :full_name, :role, NULL, NULL, 1, NOW(), NULL)'
                );
                $stmt->execute([
                    ':username' => $username,
                    ':password_hash' => $hash,
                    ':full_name' => $fullName,
                    ':role' => 'admin',
                ]);
                $message = 'Admin account created. Delete setup_admin.php now, then sign in at login.php.';
            } catch (Throwable $e) {
                $error = 'Could not create account. Check that the users table columns match the expected schema.';
                error_log('[AVG STOCK PLUS Billing] Initial admin setup failed: ' . $e->getMessage());
            }
        }
    }
}

if (empty($_SESSION['setup_token'])) {
    $_SESSION['setup_token'] = bin2hex(random_bytes(32));
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>AVG STOCK PLUS — Initial Admin Setup</title>
<style>
*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;background:linear-gradient(135deg,#06275d,#0876d8,#4f1db5);font:15px Arial,sans-serif;color:#102a50;padding:20px}
.card{width:min(100%,480px);background:#fff;border-radius:18px;padding:30px;box-shadow:0 20px 60px #001b4d55}
h1{font-size:24px;margin:0 0 8px}p{color:#526985;line-height:1.5}.bar{height:5px;background:linear-gradient(90deg,#00c389,#ffb11b,#00a9ef,#a13df2);border-radius:20px;margin:-30px -30px 25px}
label{display:block;font-weight:700;margin:15px 0 7px}input{width:100%;padding:12px;border:1px solid #cbd9ed;border-radius:8px;font-size:15px}button{width:100%;margin-top:20px;padding:13px;border:0;border-radius:9px;color:#fff;font-weight:700;background:linear-gradient(90deg,#0797f2,#0754db);cursor:pointer}
.notice{padding:12px;border-radius:8px;background:#e8f8ef;color:#11643a;margin:15px 0}.error{padding:12px;border-radius:8px;background:#fff0f0;color:#a21e1e;margin:15px 0}.small{font-size:12px}
</style>
</head>
<body><main class="card">
<div class="bar"></div>
<h1>AVG STOCK PLUS</h1>
<p>Initial administrator account setup</p>
<?php if ($message !== ''): ?><div class="notice"><?=e($message)?></div><?php else: ?>
<?php if ($error !== ''): ?><div class="error"><?=e($error)?></div><?php endif; ?>
<p>Create the first administrator only. Use a strong password and keep it private.</p>
<form method="post" autocomplete="off">
<input type="hidden" name="setup_token" value="<?=e($_SESSION['setup_token'])?>">
<label for="full_name">Full name</label><input id="full_name" name="full_name" required maxlength="100">
<label for="username">Username</label><input id="username" name="username" required minlength="3" maxlength="50" pattern="[A-Za-z0-9_.-]+">
<label for="password">Password (6+ characters)</label><input id="password" type="password" name="password" required minlength="6" autocomplete="new-password">
<label for="confirm_password">Confirm password</label><input id="confirm_password" type="password" name="confirm_password" required minlength="12" autocomplete="new-password">
<button type="submit">Create Admin Account</button>
</form>
<?php endif; ?>
<p class="small">Security: once setup succeeds, immediately remove setup_admin.php from the server.</p>
</main></body></html>
