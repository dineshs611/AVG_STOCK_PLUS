<?php
require_once __DIR__ . '/config.php';

if (empty($_SESSION['uid'])) {
    header('Location: login.php');
    exit;
}

if (!function_exists('is_main_admin') || !is_main_admin()) {
    http_response_code(403);
    exit('Access denied.');
}

$title = 'Change Password';
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $current = (string)($_POST['current_password'] ?? '');
    $new     = (string)($_POST['new_password'] ?? '');
    $confirm = (string)($_POST['confirm_password'] ?? '');

    if ($current === '' || $new === '' || $confirm === '') {
        $error = 'Please fill in all password fields.';
    } elseif ($new !== $confirm) {
        $error = 'New password and confirmation password do not match.';
    } elseif (strlen($new) < 6) {
        $error = 'New password must be at least 6 characters.';
    } else {
        try {
            $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id=? LIMIT 1');
            $stmt->execute([(int)$_SESSION['uid']]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$user || !password_verify($current, (string)$user['password_hash'])) {
                $error = 'Current password is incorrect.';
            } else {
                $hash = password_hash($new, PASSWORD_DEFAULT);
                $update = $pdo->prepare('UPDATE users SET password_hash=? WHERE id=? LIMIT 1');
                $update->execute([$hash, (int)$_SESSION['uid']]);
                $message = 'Password changed successfully.';
            }
        } catch (Throwable $e) {
            $error = 'Unable to change password right now.';
        }
    }
}

require __DIR__ . '/header.php';
?>

<style>
.password-card{max-width:620px;margin:30px auto;background:#fff;border-radius:18px;padding:28px;box-shadow:0 10px 30px rgba(15,23,42,.08)}
.password-card h1{margin:0 0 8px;color:#172554}
.password-card .sub{margin:0 0 24px;color:#64748b}
.password-field{margin-bottom:16px}
.password-field label{display:block;font-weight:700;margin-bottom:7px;color:#334155}
.password-field input{width:100%;box-sizing:border-box;padding:12px 14px;border:1px solid #cbd5e1;border-radius:10px;font-size:15px}
.password-btn{border:0;border-radius:10px;padding:12px 20px;background:#1267d6;color:#fff;font-weight:700;cursor:pointer}
.password-message{padding:12px 14px;border-radius:10px;margin-bottom:18px;background:#ecfdf5;color:#047857}
.password-error{padding:12px 14px;border-radius:10px;margin-bottom:18px;background:#fef2f2;color:#b91c1c}
</style>

<div class="password-card">
  <h1>Change Password</h1>
  <p class="sub">Change the Main Admin login password.</p>

  <?php if ($message !== ''): ?>
    <div class="password-message"><?=e($message)?></div>
  <?php endif; ?>

  <?php if ($error !== ''): ?>
    <div class="password-error"><?=e($error)?></div>
  <?php endif; ?>

  <form method="post" autocomplete="off">
    <div class="password-field">
      <label for="current_password">Current Password</label>
      <input type="password" id="current_password" name="current_password" required>
    </div>

    <div class="password-field">
      <label for="new_password">New Password</label>
      <input type="password" id="new_password" name="new_password" minlength="6" required>
    </div>

    <div class="password-field">
      <label for="confirm_password">Confirm New Password</label>
      <input type="password" id="confirm_password" name="confirm_password" minlength="6" required>
    </div>

    <button type="submit" class="password-btn">Change Password</button>
  </form>
</div>

<?php require __DIR__ . '/footer.php'; ?>
