<?php
require_once __DIR__.'/common.php';
gateway_require_admin();
$pdo = gateway_db();
$error = '';
$createdToken = '';
$createdApiKey = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    gateway_verify_csrf();
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'create') {
        $label = trim((string) ($_POST['label'] ?? ''));
        if ($label === '' || gateway_utf8_length($label) > 80) {
            $error = 'Enter a device name of at most 80 characters.';
        } else {
            $createdToken = bin2hex(random_bytes(32));
            $statement = $pdo->prepare('INSERT INTO devices (label, token_hash, created_at) VALUES (?, ?, ?)');
            $statement->execute([$label, hash('sha256', $createdToken), time()]);
        }
    } elseif ($action === 'revoke') {
        $id = filter_var($_POST['device_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            $error = 'Invalid device.';
        } else {
            $pdo->prepare('UPDATE devices SET active = 0 WHERE id = ?')->execute([$id]);
        }
    } elseif ($action === 'create_api_key') {
        $label = trim((string) ($_POST['label'] ?? ''));
        if ($label === '' || gateway_utf8_length($label) > 80) {
            $error = 'Enter an API key label of at most 80 characters.';
        } else {
            $createdApiKey = bin2hex(random_bytes(32));
            $statement = $pdo->prepare('INSERT INTO api_keys (label, key_hash, created_at) VALUES (?, ?, ?)');
            $statement->execute([$label, hash('sha256', $createdApiKey), time()]);
        }
    } elseif ($action === 'revoke_api_key') {
        $id = filter_var($_POST['api_key_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            $error = 'Invalid API key.';
        } else {
            $pdo->prepare('UPDATE api_keys SET active = 0 WHERE id = ?')->execute([$id]);
        }
    } else {
        $error = 'Unknown action.';
    }
}

$devices = $pdo->query('SELECT id, label, device_id, active, last_seen, battery_level, app_version FROM devices ORDER BY created_at DESC')->fetchAll();
$apiKeys = $pdo->query('SELECT id, label, active, last_used, created_at FROM api_keys ORDER BY created_at DESC')->fetchAll();
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Devices &amp; API Keys · SMS gateway</title>
<style>body{font:16px system-ui,sans-serif;max-width:58rem;margin:2rem auto;padding:0 1rem;color:#172033}nav{display:flex;gap:1rem;align-items:center}.card{border:1px solid #ccd3de;border-radius:.7rem;padding:1rem;margin:1rem 0}.error{color:#9b1c1c}.token{overflow-wrap:anywhere;background:#f1f4f8;padding:.7rem;font-family:ui-monospace,monospace;font-size:.9rem}label{display:block;margin-top:.8rem}input{padding:.6rem;font:inherit;width:100%;max-width:24rem;box-sizing:border-box}button{padding:.55rem .8rem;margin-top:.6rem;cursor:pointer}.muted{color:#586477;font-size:.9rem}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:1rem}</style></head>
<body><nav><a href="monitor.php">Device monitor</a><a href="sendsms.php">Queue SMS</a><form method="post" action="logout.php"><input type="hidden" name="_csrf" value="<?= gateway_escape(gateway_csrf_token()) ?>"><button type="submit" style="margin-top:0">Sign out</button></form></nav>
<h1>Devices &amp; API keys</h1>
<?php if ($error !== ''): ?><p class="error" role="alert"><?= gateway_escape($error) ?></p><?php endif ?>
<?php if ($createdToken !== ''): ?><section class="card" role="status"><strong>Copy this device token now</strong><p class="token"><?= gateway_escape($createdToken) ?></p><p class="muted">The server stores only a SHA-256 hash. This token cannot be shown again.</p></section><?php endif ?>
<?php if ($createdApiKey !== ''): ?><section class="card" role="status"><strong>Copy this REST API key now</strong><p class="token"><?= gateway_escape($createdApiKey) ?></p><p class="muted">Use <code>Authorization: Bearer &lt;key&gt;</code> with <code>api.php</code>. This key cannot be shown again.</p></section><?php endif ?>

<div class="grid">
  <section class="card">
    <h2>Create device token</h2>
    <p class="muted">One unique token per Android phone.</p>
    <form method="post" action="devices.php">
      <input type="hidden" name="_csrf" value="<?= gateway_escape(gateway_csrf_token()) ?>">
      <input type="hidden" name="action" value="create">
      <label for="label">Device name</label>
      <input id="label" name="label" maxlength="80" placeholder="Office Phone 1" required>
      <button type="submit">Create device token</button>
    </form>
  </section>

  <section class="card">
    <h2>Create REST API key</h2>
    <p class="muted">For external apps calling <code>api.php</code>.</p>
    <form method="post" action="devices.php">
      <input type="hidden" name="_csrf" value="<?= gateway_escape(gateway_csrf_token()) ?>">
      <input type="hidden" name="action" value="create_api_key">
      <label for="api_label">API key label</label>
      <input id="api_label" name="label" maxlength="80" placeholder="Website OTP Backend" required>
      <button type="submit">Create API key</button>
    </form>
  </section>
</div>

<h2>Registered devices</h2>
<?php foreach ($devices as $device): ?><section class="card">
  <strong><?= gateway_escape($device['label']) ?></strong> <span class="muted">(ID: <?= (int) $device['id'] ?>)</span>
  <p class="muted"><?= $device['device_id'] ? 'Paired: '.gateway_escape(substr($device['device_id'], 0, 8)).'…' : 'Not paired yet' ?> · <?= $device['active'] ? 'Active' : 'Revoked' ?><?= $device['battery_level'] !== null ? ' · Battery: '.(int) $device['battery_level'].'%' : '' ?><?= $device['app_version'] ? ' · v'.gateway_escape($device['app_version']) : '' ?></p>
  <?php if ($device['active']): ?><form method="post" action="devices.php"><input type="hidden" name="_csrf" value="<?= gateway_escape(gateway_csrf_token()) ?>"><input type="hidden" name="action" value="revoke"><input type="hidden" name="device_id" value="<?= (int) $device['id'] ?>"><button type="submit">Revoke token</button></form><?php endif ?>
</section><?php endforeach ?>

<h2>REST API keys</h2>
<?php if ($apiKeys === []): ?><p class="muted">No API keys created yet.</p><?php endif ?>
<?php foreach ($apiKeys as $key): ?><section class="card">
  <strong><?= gateway_escape($key['label']) ?></strong>
  <p class="muted"><?= $key['active'] ? 'Active' : 'Revoked' ?> · <?= $key['last_used'] ? 'Last used: '.date('Y-m-d H:i', (int) $key['last_used']) : 'Never used' ?></p>
  <?php if ($key['active']): ?><form method="post" action="devices.php"><input type="hidden" name="_csrf" value="<?= gateway_escape(gateway_csrf_token()) ?>"><input type="hidden" name="action" value="revoke_api_key"><input type="hidden" name="api_key_id" value="<?= (int) $key['id'] ?>"><button type="submit">Revoke API key</button></form><?php endif ?>
</section><?php endforeach ?>
</body></html>
