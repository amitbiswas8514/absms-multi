<?php
require_once __DIR__.'/common.php';
gateway_admin_session();

if (! gateway_is_setup_complete()) {
    header('Location: setup.php', true, 303);
    exit;
}

if (! empty($_SESSION['admin_authenticated'])) {
    header('Location: index.php', true, 303);
    exit;
}

$error = '';
$passwordHash = gateway_admin_password_hash();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    gateway_verify_csrf();
    $password = (string) ($_POST['password'] ?? '');
    if (gateway_login_throttled()) {
        http_response_code(429);
        $error = 'Too many failed attempts. Wait ten minutes and try again.';
    } elseif (password_verify($password, $passwordHash)) {
        gateway_clear_login_failures();
        session_regenerate_id(true);
        $_SESSION['admin_authenticated'] = true;
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        header('Location: index.php', true, 303);
        exit;
    } else {
        gateway_record_login_failure();
        $error = 'Incorrect password. Please try again.';
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Sign in · ABSMS Multi</title>
<style>
  :root { color-scheme: dark; }
  * { box-sizing: border-box; }
  body { font-family: system-ui, -apple-system, sans-serif; background: #0B1120; color: #F8FAFC; margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 20px; }
  .card { width: 100%; max-width: 400px; background: #131C31; border: 1px solid #23304D; border-radius: 16px; padding: 28px; }
  h1 { margin: 0 0 6px; font-size: 22px; }
  p { margin: 0 0 18px; color: #94A3B8; font-size: 14px; }
  label { display: block; font-size: 12px; font-weight: 600; color: #94A3B8; margin: 12px 0 6px; }
  input { width: 100%; background: #0F172A; border: 1px solid #23304D; border-radius: 10px; padding: 11px 12px; color: #F8FAFC; font-size: 14px; outline: none; }
  input:focus { border-color: #10B981; }
  button { width: 100%; margin-top: 18px; background: #10B981; color: #fff; border: none; border-radius: 10px; padding: 12px; font-size: 15px; font-weight: 700; cursor: pointer; }
  button:hover { background: #059669; }
  .error { background: rgba(239,68,68,.15); border: 1px solid rgba(239,68,68,.4); color: #FCA5A5; border-radius: 10px; padding: 10px 12px; font-size: 13px; margin-bottom: 12px; }
</style>
</head>
<body>
  <div class="card">
    <h1>ABSMS Multi</h1>
    <p>Sign in to manage devices, API keys, and SMS queues.</p>
    <?php if ($error !== ''): ?><div class="error" role="alert"><?= gateway_escape($error) ?></div><?php endif ?>
    <form method="post" action="login.php">
      <input type="hidden" name="_csrf" value="<?= gateway_escape(gateway_csrf_token()) ?>">
      <label for="password">Admin password</label>
      <input id="password" type="password" name="password" autocomplete="current-password" required autofocus>
      <button type="submit">Sign in</button>
    </form>
  </div>
</body>
</html>
