<?php
require_once __DIR__.'/common.php';

$device = gateway_require_device();
$pdo = gateway_db();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET' && ($_GET['sms'] ?? '') === 'unsent') {
    $limit = filter_var($_GET['limit'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5]]);
    if ($limit === false) {
        $limit = 1;
    }
    $now = time();
    try {
        $pdo->exec('BEGIN IMMEDIATE TRANSACTION');

        // Auto-fail any stalled message that has exceeded max_attempts
        $expire = $pdo->prepare(
            "UPDATE sms
             SET status = 'failed',
                 error_message = COALESCE(error_message, 'Exceeded max delivery attempts (timed out).'),
                 locked_by = NULL,
                 locked_at = NULL,
                 updated_at = ?
             WHERE target_device_id = ?
               AND status = 'processing'
               AND locked_at < ?
               AND attempts >= max_attempts"
        );
        $expire->execute([$now, $device['id'], $now - 60]);

        $select = $pdo->prepare(
            "SELECT id, phone, message, attempts, max_attempts FROM sms
             WHERE target_device_id = ?
               AND (status = 'unsent' OR (status = 'processing' AND locked_at < ? AND attempts < max_attempts))
             ORDER BY id LIMIT ?"
        );
        $select->execute([$device['id'], $now - 60, $limit]);
        $rows = $select->fetchAll();

        if ($rows === []) {
            $pdo->exec('COMMIT');
            gateway_json([]);
        }

        $claim = $pdo->prepare(
            "UPDATE sms
             SET status = 'processing',
                 locked_by = ?,
                 locked_at = ?,
                 attempts = attempts + 1,
                 updated_at = ?
             WHERE id = ?"
        );
        foreach ($rows as &$row) {
            $claim->execute([$device['device_id'], $now, $now, $row['id']]);
            $row['id'] = (int) $row['id'];
            $row['attempts'] = ((int) $row['attempts']) + 1;
            $row['max_attempts'] = (int) $row['max_attempts'];
        }
        $pdo->exec('COMMIT');
        gateway_json($rows);
    } catch (Throwable $error) {
        try { $pdo->exec('ROLLBACK'); } catch (Throwable) {}
        error_log('SMS queue claim failed: '.$error::class);
        gateway_json(['error' => 'Queue temporarily unavailable.'], 503);
    }
}

if ($method === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (! in_array($action, ['mark_sent', 'mark_failed'], true) || $id === false) {
        gateway_json(['error' => 'Invalid status update.'], 400);
    }
    $now = time();
    $status = $action === 'mark_sent' ? 'sent' : 'failed';
    $errorMsg = $status === 'failed' ? mb_substr(trim((string) ($_POST['error'] ?? '')), 0, 500) : null;
    $sentAt = $status === 'sent' ? $now : null;

    $update = $pdo->prepare(
        "UPDATE sms
         SET status = ?,
             error_message = ?,
             sent_at = COALESCE(?, sent_at),
             locked_by = NULL,
             locked_at = NULL,
             updated_at = ?
         WHERE id = ? AND target_device_id = ? AND status = 'processing' AND locked_by = ?"
    );
    $update->execute([$status, $errorMsg !== '' ? $errorMsg : null, $sentAt, $now, $id, $device['id'], $device['device_id']]);
    if ($update->rowCount() !== 1) {
        gateway_json(['error' => 'Message was not claimed by this device.'], 409);
    }
    gateway_json(['success' => true, 'id' => (int) $id, 'status' => $status]);
}

gateway_json(['error' => 'Method not allowed.'], 405);
