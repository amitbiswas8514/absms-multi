<?php
declare(strict_types=1);

/**
 * Programmatic REST API for external apps/backends.
 *
 * Authentication: Authorization: Bearer <64-char-hex-api-key>
 * Create/revoke API keys from the admin Devices page (devices.php).
 *
 * Endpoints:
 *   POST api.php?action=send     Queue a single SMS or batch (up to 50)
 *   GET  api.php?action=status   Check status of one SMS (?id=123)
 *   GET  api.php?action=messages List recent SMS (?device_id=1&status=sent&limit=50)
 *   GET  api.php?action=devices  List devices with online status & queue counts
 *   POST api.php?action=cancel   Cancel an unsent queued SMS ({"id": 123})
 */

require_once __DIR__.'/common.php';

gateway_require_api_key();
$pdo = gateway_db();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = strtolower(trim((string) ($_GET['action'] ?? '')));

if ($action === 'send') {
    if ($method !== 'POST') {
        gateway_json(['error' => 'Method not allowed. Use POST.'], 405);
    }
    $body = gateway_read_json_input();
    if ($body === []) {
        $body = $_POST;
    }

    $items = [];
    if (isset($body['messages']) && is_array($body['messages'])) {
        $items = $body['messages'];
        if (count($items) === 0 || count($items) > 50) {
            gateway_json(['error' => 'Batch messages must contain between 1 and 50 items.'], 400);
        }
    } else {
        $items = [$body];
    }

    $defaultDeviceId = filter_var($body['device_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $now = time();
    $queued = [];
    $errors = [];

    $deviceCheck = $pdo->prepare('SELECT id FROM devices WHERE id = ? AND active = 1');
    $insert = $pdo->prepare(
        "INSERT INTO sms (target_device_id, phone, message, status, attempts, max_attempts, created_at, updated_at)
         VALUES (?, ?, ?, 'unsent', 0, ?, ?, ?)"
    );

    foreach ($items as $idx => $item) {
        if (! is_array($item)) {
            $errors[] = ['index' => $idx, 'error' => 'Item must be an object.'];
            continue;
        }
        $deviceId = filter_var($item['device_id'] ?? $defaultDeviceId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $phone = trim((string) ($item['phone'] ?? ''));
        $message = trim((string) ($item['message'] ?? ''));
        $maxAttempts = filter_var($item['max_attempts'] ?? 3, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5]]);
        if ($maxAttempts === false) {
            $maxAttempts = 3;
        }

        if ($deviceId === false) {
            $errors[] = ['index' => $idx, 'error' => 'Valid integer device_id is required.'];
            continue;
        }
        $deviceCheck->execute([$deviceId]);
        if (! $deviceCheck->fetch()) {
            $errors[] = ['index' => $idx, 'error' => 'Device not found or revoked.'];
            continue;
        }
        if (! preg_match('/^\+?[1-9][0-9]{6,14}$/', $phone)) {
            $errors[] = ['index' => $idx, 'error' => 'Invalid international phone number.'];
            continue;
        }
        if ($message === '' || gateway_utf8_length($message) > 1600) {
            $errors[] = ['index' => $idx, 'error' => 'Message must be 1 to 1,600 characters.'];
            continue;
        }

        $insert->execute([$deviceId, $phone, $message, $maxAttempts, $now, $now]);
        $queued[] = [
            'id' => (int) $pdo->lastInsertId(),
            'device_id' => (int) $deviceId,
            'phone' => $phone,
            'status' => 'unsent',
            'created_at' => $now,
        ];
    }

    if ($queued === [] && $errors !== []) {
        gateway_json(['ok' => false, 'errors' => $errors], 400);
    }

    if (! isset($body['messages'])) {
        gateway_json(['ok' => true, 'sms' => $queued[0]], 201);
    }

    gateway_json([
        'ok' => true,
        'queued_count' => count($queued),
        'queued' => $queued,
        'errors' => $errors,
    ], 201);
}

if ($action === 'status') {
    if ($method !== 'GET') {
        gateway_json(['error' => 'Method not allowed. Use GET.'], 405);
    }
    $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false) {
        gateway_json(['error' => 'Valid integer id query parameter is required.'], 400);
    }
    $stmt = $pdo->prepare(
        'SELECT id, target_device_id AS device_id, phone, message, status, attempts, max_attempts, error_message, sent_at, updated_at, created_at
         FROM sms WHERE id = ?'
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (! $row) {
        gateway_json(['error' => 'Message not found.'], 404);
    }
    $row['id'] = (int) $row['id'];
    $row['device_id'] = (int) $row['device_id'];
    $row['attempts'] = (int) $row['attempts'];
    $row['max_attempts'] = (int) $row['max_attempts'];
    gateway_json(['ok' => true, 'sms' => $row]);
}

if ($action === 'messages') {
    if ($method !== 'GET') {
        gateway_json(['error' => 'Method not allowed. Use GET.'], 405);
    }
    $where = [];
    $params = [];

    if (isset($_GET['device_id']) && $_GET['device_id'] !== '') {
        $deviceId = filter_var($_GET['device_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($deviceId === false) {
            gateway_json(['error' => 'Invalid device_id filter.'], 400);
        }
        $where[] = 'target_device_id = ?';
        $params[] = $deviceId;
    }

    if (isset($_GET['status']) && $_GET['status'] !== '') {
        $status = (string) $_GET['status'];
        if (! in_array($status, ['unsent', 'processing', 'sent', 'failed', 'cancelled'], true)) {
            gateway_json(['error' => 'Invalid status filter.'], 400);
        }
        $where[] = 'status = ?';
        $params[] = $status;
    }

    $limit = filter_var($_GET['limit'] ?? 50, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]);
    if ($limit === false) {
        $limit = 50;
    }

    $sql = 'SELECT id, target_device_id AS device_id, phone, message, status, attempts, max_attempts, error_message, sent_at, updated_at, created_at FROM sms';
    if ($where !== []) {
        $sql .= ' WHERE '.implode(' AND ', $where);
    }
    $sql .= ' ORDER BY id DESC LIMIT ?';
    $params[] = $limit;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    foreach ($rows as &$r) {
        $r['id'] = (int) $r['id'];
        $r['device_id'] = (int) $r['device_id'];
        $r['attempts'] = (int) $r['attempts'];
        $r['max_attempts'] = (int) $r['max_attempts'];
    }

    gateway_json(['ok' => true, 'count' => count($rows), 'messages' => $rows]);
}

if ($action === 'devices') {
    if ($method !== 'GET') {
        gateway_json(['error' => 'Method not allowed. Use GET.'], 405);
    }
    $now = time();
    $rows = $pdo->query(
        "SELECT d.id, d.label, d.active, d.last_seen, d.battery_level, d.app_version, d.created_at,
                SUM(CASE WHEN s.status = 'unsent' THEN 1 ELSE 0 END) AS pending_count,
                SUM(CASE WHEN s.status = 'processing' THEN 1 ELSE 0 END) AS processing_count,
                SUM(CASE WHEN s.status = 'sent' THEN 1 ELSE 0 END) AS sent_count,
                SUM(CASE WHEN s.status = 'failed' THEN 1 ELSE 0 END) AS failed_count
         FROM devices d
         LEFT JOIN sms s ON s.target_device_id = d.id
         GROUP BY d.id
         ORDER BY d.created_at DESC"
    )->fetchAll();

    foreach ($rows as &$d) {
        $d['id'] = (int) $d['id'];
        $d['active'] = (bool) $d['active'];
        $d['online'] = $d['active'] && $d['last_seen'] !== null && ($now - (int) $d['last_seen']) < 30;
        $d['pending_count'] = (int) ($d['pending_count'] ?? 0);
        $d['processing_count'] = (int) ($d['processing_count'] ?? 0);
        $d['sent_count'] = (int) ($d['sent_count'] ?? 0);
        $d['failed_count'] = (int) ($d['failed_count'] ?? 0);
    }

    gateway_json(['ok' => true, 'server_time' => $now, 'devices' => $rows]);
}

if ($action === 'cancel') {
    if ($method !== 'POST') {
        gateway_json(['error' => 'Method not allowed. Use POST.'], 405);
    }
    $body = gateway_read_json_input();
    if ($body === []) {
        $body = $_POST;
    }
    $id = filter_var($body['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false) {
        gateway_json(['error' => 'Valid integer id is required.'], 400);
    }
    $update = $pdo->prepare("UPDATE sms SET status = 'cancelled', updated_at = ? WHERE id = ? AND status = 'unsent'");
    $update->execute([time(), $id]);
    if ($update->rowCount() !== 1) {
        gateway_json(['error' => 'Message not found or already processing/completed.'], 409);
    }
    gateway_json(['ok' => true, 'id' => (int) $id, 'status' => 'cancelled']);
}

gateway_json([
    'error' => 'Unknown action.',
    'available_actions' => ['send', 'status', 'messages', 'devices', 'cancel'],
], 400);
