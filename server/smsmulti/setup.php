<?php
declare(strict_types=1);

require_once __DIR__.'/common.php';
gateway_admin_session();

// Lock setup permanently once an admin password exists (via env or DB).
if (gateway_is_setup_complete()) {
    header('Location: login.php', true, 303);
    exit;
}

$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    gateway_verify_csrf();
    $password = (string) ($_POST['password'] ?? '');
    $confirm = (string) ($_POST['confirm_password'] ?? '');

    if (strlen($password) < 8) {
        $error = 'Password must be at least 8 characters long.';
    } elseif ($password !== $confirm) {
        $error = 'Passwords do not match.';
    } else {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        gateway_set_setting('admin_password_hash', $hash);
        session_regenerate_id(true);
        $_SESSION['admin_authenticated'] = true;
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        header('Location: index.php', true, 303);
        exit;
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>First-Time Setup · ABSMS Multi</title>
<style>
  :root { color-scheme: dark; }
  * { box-sizing: border-box; }
  body { font-family: system-ui, -apple-system, sans-serif; background: #0B1120; color: #F8FAFC; margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 20px; }
  .card { width: 100%; max-width: 420px; background: #131C31; border: 1px solid #23304D; border-radius: 16px; padding: 28px; }
  .badge { display: inline-block; background: rgba(16,185,129,.18); color: #10B981; border: 1px solid rgba(16,185,129,.4); font-size: 11px; font-weight: 700; padding: 4px 10px; border-radius: 999px; letter-spacing: .06em; }
  h1 { margin: 12px 0 6px; font-size: 22px; }
  p { margin: 0 0 18px; color: #94A3B8; font-size: 14px; line-height: 1.5; }
  label { display: block; font-size: 12px; font-weight: 600; color: #94A3B8; margin: 14px 0 6px; }
  input { width: 100%; background: #0F172A; border: 1px solid #23304D; border-radius: 10px; padding: 11px 12px; color: #F8FAFC; font-size: 14px; outline: none; }
  input:focus { border-color: #10B981; }
  button { width: 100%; margin-top: 20px; background: #10B981; color: #fff; border: none; border-radius: 10px; padding: 12px; font-size: 15px; font-weight: 700; cursor: pointer; }
  button:hover { background: #059669; }
  .error { background: rgba(239,68,68,.15); border: 1px solid rgba(239,68,68,.4); color: #FCA5A5; border-radius: 10px; padding: 10px 12px; font-size: 13px; margin-bottom: 12px; }
</style>
</head>
<body>
  <div class="card">
    <span class="badge">FIRST-TIME SETUP</span>
    <h1>Create Admin Password</h1>
    <p>No admin password is set yet. Choose a strong password (8+ characters) to lock your SMS gateway dashboard.</p>
    <?php if ($error !== ''): ?><div class="error" role="alert"><?= gateway_escape($error) ?></div><?php endif ?>
    <form method="post" action="setup.php">
      <input type="hidden" name="_csrf" value="<?= gateway_escape(gateway_csrf_token()) ?>">
      <label for="password">Admin password</label>
      <input id="password" type="password" name="password" minlength="8" autocomplete="new-password" required autofocus>
      <label for="confirm_password">Confirm password</label>
      <input id="confirm_password" type="password" name="confirm_password" minlength="8" autocomplete="new-password" required>
      <button type="submit">Save Password &amp; Open Dashboard</button>
    </form>
  </div>
</body>
</html>
