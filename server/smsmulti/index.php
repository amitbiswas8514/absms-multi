<?php
declare(strict_types=1);

require_once __DIR__.'/common.php';
gateway_require_admin();

$pdo = gateway_db();
$now = time();

$statsRow = $pdo->query(
    "SELECT
        COUNT(*) AS total_sms,
        SUM(CASE WHEN status = 'unsent' THEN 1 ELSE 0 END) AS pending_sms,
        SUM(CASE WHEN status = 'processing' THEN 1 ELSE 0 END) AS processing_sms,
        SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) AS sent_sms,
        SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed_sms
     FROM sms"
)->fetch() ?: [];

$devices = $pdo->query(
    "SELECT d.id, d.label, d.device_id, d.active, d.last_seen, d.battery_level, d.app_version,
            SUM(CASE WHEN s.status = 'unsent' THEN 1 ELSE 0 END) AS pending_count,
            SUM(CASE WHEN s.status = 'sent' THEN 1 ELSE 0 END) AS sent_count,
            SUM(CASE WHEN s.status = 'failed' THEN 1 ELSE 0 END) AS failed_count
     FROM devices d
     LEFT JOIN sms s ON s.target_device_id = d.id
     GROUP BY d.id
     ORDER BY d.created_at DESC"
)->fetchAll();

$onlineCount = 0;
foreach ($devices as $d) {
    if ($d['active'] && $d['last_seen'] !== null && ($now - (int) $d['last_seen']) < 30) {
        $onlineCount++;
    }
}

$apiKeyCount = (int) $pdo->query('SELECT COUNT(*) FROM api_keys WHERE active = 1')->fetchColumn();

$recent = $pdo->query(
    'SELECT s.id, d.label AS device_label, s.phone, s.message, s.status, s.attempts, s.error_message, s.created_at
     FROM sms s
     JOIN devices d ON d.id = s.target_device_id
     ORDER BY s.id DESC
     LIMIT 15'
)->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Dashboard · ABSMS Multi</title>
<style>
  :root { color-scheme: dark; }
  * { box-sizing: border-box; }
  body { font-family: system-ui, -apple-system, sans-serif; background: #0B1120; color: #F8FAFC; margin: 0; padding: 24px; }
  .wrap { max-width: 1080px; margin: 0 auto; }
  header { display: flex; justify-content: space-between; align-items: center; gap: 16px; flex-wrap: wrap; margin-bottom: 24px; }
  .brand h1 { margin: 0; font-size: 22px; }
  .brand p { margin: 3px 0 0; color: #94A3B8; font-size: 13px; }
  nav { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
  nav a, nav button { background: #131C31; border: 1px solid #23304D; color: #F8FAFC; text-decoration: none; padding: 9px 14px; border-radius: 10px; font-size: 13px; font-weight: 600; cursor: pointer; }
  nav a:hover, nav button:hover { border-color: #10B981; }
  nav a.primary { background: #10B981; border-color: #10B981; color: #fff; }
  nav a.primary:hover { background: #059669; }
  nav form { margin: 0; }

  .kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 14px; margin-bottom: 20px; }
  .kpi { background: #131C31; border: 1px solid #23304D; border-radius: 14px; padding: 16px 18px; }
  .kpi .val { font-size: 26px; font-weight: 800; }
  .kpi .lbl { color: #64748B; font-size: 11px; font-weight: 700; letter-spacing: .07em; margin-top: 4px; text-transform: uppercase; }
  .green { color: #10B981; }
  .blue { color: #3B82F6; }
  .amber { color: #F59E0B; }
  .red { color: #EF4444; }

  .card { background: #131C31; border: 1px solid #23304D; border-radius: 16px; padding: 18px 20px; margin-bottom: 20px; }
  .card h2 { margin: 0 0 14px; font-size: 15px; color: #CBD5E1; display: flex; justify-content: space-between; align-items: center; }
  .devices { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 12px; }
  .dev { background: #0F172A; border: 1px solid #23304D; border-radius: 12px; padding: 14px; }
  .dev-top { display: flex; justify-content: space-between; align-items: center; gap: 8px; }
  .dev-name { font-weight: 700; font-size: 14px; }
  .pill { display: inline-block; padding: 3px 9px; border-radius: 999px; font-size: 10px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; }
  .pill-on { background: rgba(16,185,129,.2); color: #10B981; }
  .pill-off { background: rgba(100,116,139,.25); color: #94A3B8; }
  .pill-err { background: rgba(239,68,68,.2); color: #EF4444; }
  .pill-warn { background: rgba(245,158,11,.2); color: #F59E0B; }
  .muted { color: #64748B; font-size: 12px; margin-top: 6px; }
  .mini-stats { display: flex; gap: 10px; margin-top: 10px; font-size: 12px; color: #94A3B8; }

  .table-wrap { overflow-x: auto; }
  table { width: 100%; border-collapse: collapse; font-size: 13px; }
  th, td { text-align: left; padding: 9px 10px; border-bottom: 1px solid #1E293B; }
  th { color: #64748B; font-size: 11px; text-transform: uppercase; letter-spacing: .05em; }
  .msg { max-width: 280px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; color: #CBD5E1; }
  .empty { color: #64748B; font-size: 13px; padding: 10px 0; }
  .footer { text-align: center; color: #475569; font-size: 12px; margin-top: 8px; }
</style>
</head>
<body>
<div class="wrap">
  <header>
    <div class="brand">
      <h1>ABSMS Multi Dashboard</h1>
      <p>Multi-device Android SMS Gateway · Auto-refreshes every 10s</p>
    </div>
    <nav>
      <a class="primary" href="sendsms.php">+ Queue SMS</a>
      <a href="devices.php">Devices &amp; API Keys (<?= $apiKeyCount ?>)</a>
      <a href="monitor.php">Live Monitor</a>
      <form method="post" action="logout.php">
        <input type="hidden" name="_csrf" value="<?= gateway_escape(gateway_csrf_token()) ?>">
        <button type="submit">Sign out</button>
      </form>
    </nav>
  </header>

  <section class="kpis">
    <div class="kpi"><div class="val green"><?= $onlineCount ?> / <?= count($devices) ?></div><div class="lbl">Devices Online</div></div>
    <div class="kpi"><div class="val amber"><?= (int) ($statsRow['pending_sms'] ?? 0) ?></div><div class="lbl">Pending Queue</div></div>
    <div class="kpi"><div class="val green"><?= (int) ($statsRow['sent_sms'] ?? 0) ?></div><div class="lbl">Sent SMS</div></div>
    <div class="kpi"><div class="val red"><?= (int) ($statsRow['failed_sms'] ?? 0) ?></div><div class="lbl">Failed SMS</div></div>
    <div class="kpi"><div class="val blue"><?= $apiKeyCount ?></div><div class="lbl">Active API Keys</div></div>
  </section>

  <section class="card">
    <h2>Registered Devices <a href="devices.php" style="font-size:12px;color:#10B981;text-decoration:none;">Manage →</a></h2>
    <?php if ($devices === []): ?>
      <div class="empty">No devices registered yet. Create a device token in <a href="devices.php" style="color:#10B981;">Devices &amp; API Keys</a> and pair your Android app.</div>
    <?php else: ?>
      <div class="devices">
        <?php foreach ($devices as $d):
          $online = $d['active'] && $d['last_seen'] !== null && ($now - (int) $d['last_seen']) < 30;
          $pillCls = $online ? 'pill-on' : ($d['active'] ? 'pill-off' : 'pill-err');
          $pillTxt = $online ? 'Online' : ($d['active'] ? 'Offline' : 'Revoked');
        ?>
          <div class="dev">
            <div class="dev-top">
              <span class="dev-name"><?= gateway_escape($d['label']) ?> (#<?= (int) $d['id'] ?>)</span>
              <span class="pill <?= $pillCls ?>"><?= $pillTxt ?></span>
            </div>
            <div class="muted">
              <?= $d['device_id'] ? 'ID: '.gateway_escape(substr($d['device_id'], 0, 8)).'…' : 'Not paired yet' ?>
              <?= $d['battery_level'] !== null ? ' · Battery: '.(int) $d['battery_level'].'%' : '' ?>
              <?= $d['app_version'] ? ' · v'.gateway_escape($d['app_version']) : '' ?>
            </div>
            <div class="mini-stats">
              <span>Pending: <strong><?= (int) ($d['pending_count'] ?? 0) ?></strong></span>
              <span class="green">Sent: <strong><?= (int) ($d['sent_count'] ?? 0) ?></strong></span>
              <span class="red">Failed: <strong><?= (int) ($d['failed_count'] ?? 0) ?></strong></span>
            </div>
          </div>
        <?php endforeach ?>
      </div>
    <?php endif ?>
  </section>

  <section class="card">
    <h2>Recent SMS Activity <a href="sendsms.php" style="font-size:12px;color:#10B981;text-decoration:none;">Queue SMS →</a></h2>
    <?php if ($recent === []): ?>
      <div class="empty">No SMS messages queued yet.</div>
    <?php else: ?>
      <div class="table-wrap">
        <table>
          <thead><tr><th>ID</th><th>Device</th><th>Phone</th><th>Message</th><th>Status</th><th>Attempts</th><th>Time</th></tr></thead>
          <tbody>
            <?php foreach ($recent as $r):
              $st = (string) $r['status'];
              $cls = match ($st) {
                  'sent' => 'pill-on',
                  'failed' => 'pill-err',
                  'unsent', 'processing' => 'pill-warn',
                  default => 'pill-off',
              };
            ?>
              <tr>
                <td>#<?= (int) $r['id'] ?></td>
                <td><?= gateway_escape($r['device_label']) ?></td>
                <td><?= gateway_escape($r['phone']) ?></td>
                <td class="msg" title="<?= gateway_escape($r['message']) ?>"><?= gateway_escape($r['message']) ?></td>
                <td><span class="pill <?= $cls ?>"><?= gateway_escape($st) ?></span></td>
                <td><?= (int) $r['attempts'] ?></td>
                <td><?= date('Y-m-d H:i', (int) $r['created_at']) ?></td>
              </tr>
            <?php endforeach ?>
          </tbody>
        </table>
      </div>
    <?php endif ?>
  </section>

  <div class="footer">ABSMS Multi · REST API endpoint: <code>api.php</code></div>
</div>
<script>setTimeout(() => location.reload(), 10000);</script>
</body>
</html>
