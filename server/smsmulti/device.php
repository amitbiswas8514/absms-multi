<?php
require_once __DIR__.'/common.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'ping') {
    $device = gateway_require_device();
    $pdo = gateway_db();
    $now = time();

    $battery = null;
    if (isset($_POST['battery']) && $_POST['battery'] !== '') {
        $parsedBattery = filter_var($_POST['battery'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100]]);
        if ($parsedBattery !== false) {
            $battery = $parsedBattery;
        }
    }

    $appVersion = trim((string) ($_POST['app_version'] ?? ''));
    if ($appVersion !== '') {
        $appVersion = substr(preg_replace('/[^A-Za-z0-9._+-]/', '', $appVersion) ?? '', 0, 32);
    } else {
        $appVersion = null;
    }

    $statement = $pdo->prepare(
        'UPDATE devices
         SET last_seen = ?,
             battery_level = COALESCE(?, battery_level),
             app_version = COALESCE(?, app_version)
         WHERE id = ? AND active = 1'
    );
    $statement->execute([$now, $battery, $appVersion, $device['id']]);

    $pendingStmt = $pdo->prepare("SELECT COUNT(*) FROM sms WHERE target_device_id = ? AND status = 'unsent'");
    $pendingStmt->execute([$device['id']]);

    gateway_json([
        'online' => true,
        'server_time' => $now,
        'pending_count' => (int) $pendingStmt->fetchColumn(),
    ]);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    gateway_json(['error' => 'Method not allowed.'], 405);
}

gateway_require_admin();
$devices = gateway_db()->query(
    "SELECT d.id, d.label, d.device_id, d.active, d.last_seen, d.battery_level, d.app_version,
            SUM(CASE WHEN s.status = 'unsent' THEN 1 ELSE 0 END) AS pending_count,
            SUM(CASE WHEN s.status = 'sent' THEN 1 ELSE 0 END) AS sent_count,
            SUM(CASE WHEN s.status = 'failed' THEN 1 ELSE 0 END) AS failed_count
     FROM devices d
     LEFT JOIN sms s ON s.target_device_id = d.id
     GROUP BY d.id
     ORDER BY d.created_at DESC"
)->fetchAll();
gateway_json($devices);
