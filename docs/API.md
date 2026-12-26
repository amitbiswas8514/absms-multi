# absms-multi API Documentation

Base URL example:
```text
https://your-domain.example/smsmulti/
```

All API responses are returned as `application/json; charset=utf-8` with `Cache-Control: no-store, private`.

> **Apache / FastCGI / Hostinger note:** The included `.htaccess` forwards the `Authorization` header to PHP via `E=HTTP_AUTHORIZATION`. Ensure `mod_rewrite` is enabled if Bearer auth returns `401`.

---

## Authentication Modes

| Audience | Mechanism | Where Created |
| --- | --- | --- |
| **External apps / backends** | `Authorization: Bearer <64-hex-api-key>` | Admin UI → `devices.php` → **Create API key** |
| **Android phone worker** | `Authorization: Bearer <64-hex-device-token>` + `X-Device-ID: <id>` | Admin UI → `devices.php` → **Create device token** |
| **Admin browser pages** | `absms_admin` HTTPS cookie session + `_csrf` POST token | Admin UI → `login.php` |

Only **SHA-256 hashes** of API keys and device tokens are stored in SQLite. Each token/key is displayed once upon creation.

---

## 1. Programmatic REST API (`api.php`)

Requires **API Key** authentication:
```http
Authorization: Bearer <64-char-hex-api-key>
```

### 1.1 Queue Single SMS
`POST api.php?action=send`

Request body (`application/json` or form-encoded):
```json
{
  "device_id": 1,
  "phone": "+14155552671",
  "message": "Your verification code is 482910.",
  "max_attempts": 3
}
```

| Field | Required | Validation |
| --- | --- | --- |
| `device_id` | Yes | Active integer device ID (`>= 1`) |
| `phone` | Yes | E.164 / international format (`/^\+?[1-9][0-9]{6,14}$/`) |
| `message` | Yes | 1–1,600 UTF-8 characters |
| `max_attempts` | No | Integer `1`–`5` (default `3`) |

Response `201 Created`:
```json
{
  "ok": true,
  "sms": {
    "id": 42,
    "device_id": 1,
    "phone": "+14155552671",
    "status": "unsent",
    "created_at": 1766760000
  }
}
```

### 1.2 Queue Batch SMS (1–50 messages)
`POST api.php?action=send`

```json
{
  "device_id": 1,
  "messages": [
    { "phone": "+14155552671", "message": "Hello Alice" },
    { "phone": "+14155552672", "message": "Hello Bob", "device_id": 2 }
  ]
}
```

Response `201 Created`:
```json
{
  "ok": true,
  "queued_count": 2,
  "queued": [
    { "id": 43, "device_id": 1, "phone": "+14155552671", "status": "unsent", "created_at": 1766760010 },
    { "id": 44, "device_id": 2, "phone": "+14155552672", "status": "unsent", "created_at": 1766760010 }
  ],
  "errors": []
}
```

### 1.3 Check Single SMS Status
`GET api.php?action=status&id=42`

Response `200 OK`:
```json
{
  "ok": true,
  "sms": {
    "id": 42,
    "device_id": 1,
    "phone": "+14155552671",
    "message": "Your verification code is 482910.",
    "status": "sent",
    "attempts": 1,
    "max_attempts": 3,
    "error_message": null,
    "sent_at": 1766760005,
    "updated_at": 1766760005,
    "created_at": 1766760000
  }
}
```

Possible `status` values: `unsent`, `processing`, `sent`, `failed`, `cancelled`.

### 1.4 List Messages
`GET api.php?action=messages&device_id=1&status=sent&limit=50`

All query parameters are optional:
- `device_id`: filter by integer device ID
- `status`: `unsent` | `processing` | `sent` | `failed` | `cancelled`
- `limit`: integer `1`–`200` (default `50`)

Response `200 OK`:
```json
{
  "ok": true,
  "count": 1,
  "messages": [ ... ]
}
```

### 1.5 List Devices & Queue Stats
`GET api.php?action=devices`

Response `200 OK`:
```json
{
  "ok": true,
  "server_time": 1766760050,
  "devices": [
    {
      "id": 1,
      "label": "Office Phone 1",
      "active": true,
      "online": true,
      "last_seen": 1766760044,
      "battery_level": 87,
      "app_version": "1.0",
      "created_at": 1766750000,
      "pending_count": 0,
      "processing_count": 0,
      "sent_count": 14,
      "failed_count": 1
    }
  ]
}
```

A device is marked `online: true` if `active === true` and its last heartbeat was within **30 seconds**.

### 1.6 Cancel Queued SMS
`POST api.php?action=cancel`

Only messages still in `unsent` status can be cancelled.

```json
{ "id": 42 }
```

Response `200 OK`:
```json
{ "ok": true, "id": 42, "status": "cancelled" }
```

Returns `409 Conflict` if the message is already `processing`, `sent`, `failed`, or `cancelled`.

---

## 2. Device Worker API (Android App)

Requires **Device Token** authentication:
```http
Authorization: Bearer <64-char-hex-device-token>
X-Device-ID: <unique-device-id>
```

On the first authenticated request for a token, `device_id` is permanently bound to that device (`403 Forbidden` if another device attempts to reuse the token).

### 2.1 Heartbeat Ping
`POST device.php` (`application/x-www-form-urlencoded`)

| Field | Required | Description |
| --- | --- | --- |
| `action` | Yes | Must be `ping` |
| `battery` | No | Integer `0`–`100` |
| `app_version` | No | App version string (max 32 chars) |

Response `200 OK`:
```json
{
  "online": true,
  "server_time": 1766760044,
  "pending_count": 2
}
```

### 2.2 Claim Unsent SMS
`GET sms.php?sms=unsent&limit=1`

- Uses an atomic `BEGIN IMMEDIATE TRANSACTION` so a message is never claimed twice.
- Automatically re-queues stale `processing` messages older than **60 seconds** while `attempts < max_attempts`.
- Automatically marks messages `failed` once `attempts >= max_attempts`.
- `limit` is optional (`1`–`5`, default `1`).

Response `200 OK`:
```json
[
  {
    "id": 42,
    "phone": "+14155552671",
    "message": "Your verification code is 482910.",
    "attempts": 1,
    "max_attempts": 3
  }
]
```

Returns `[]` when the queue is empty.

### 2.3 Report Delivery Status
`POST sms.php` (`application/x-www-form-urlencoded`)

| Field | Required | Description |
| --- | --- | --- |
| `action` | Yes | `mark_sent` or `mark_failed` |
| `id` | Yes | Integer SMS ID claimed by this device |
| `error` | No | Failure reason (stored up to 500 chars when `action=mark_failed`) |

Response `200 OK`:
```json
{
  "success": true,
  "id": 42,
  "status": "sent"
}
```

Returns `409 Conflict` if the message was not claimed by the calling device.

---

## 3. Admin Web Endpoints

Requires an authenticated `absms_admin` session (sign in at `login.php`). All POST forms require `_csrf`.

| Endpoint | Method | Description |
| --- | --- | --- |
| `login.php` | GET/POST | Password sign-in (throttled: 10 failed attempts / 10 min per IP hash) |
| `logout.php` | POST | Sign out and invalidate session |
| `monitor.php` | GET | Live device monitor (auto-refreshes every 5s) |
| `device.php` | GET | JSON list of devices with battery, version, and SMS counters |
| `devices.php` | GET/POST | Create/revoke device tokens and REST API keys |
| `sendsms.php` | GET/POST | Queue SMS manually and view the 20 most recent queue records |

---

## 4. Quick Integration Examples

### cURL
```bash
curl -X POST "https://your-domain.example/smsmulti/api.php?action=send" \
  -H "Authorization: Bearer YOUR_64_HEX_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{"device_id":1,"phone":"+14155552671","message":"Hello from cURL"}'
```

### PHP
```php
$ch = curl_init('https://your-domain.example/smsmulti/api.php?action=send');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . getenv('SMS_API_KEY'),
        'Content-Type: application/json',
    ],
    CURLOPT_POSTFIELDS => json_encode([
        'device_id' => 1,
        'phone' => '+14155552671',
        'message' => 'Your OTP is 482910',
    ]),
]);
$response = curl_exec($ch);
curl_close($ch);
```

### Python
```python
import requests

resp = requests.post(
    "https://your-domain.example/smsmulti/api.php?action=send",
    headers={"Authorization": "Bearer YOUR_64_HEX_API_KEY"},
    json={"device_id": 1, "phone": "+14155552671", "message": "Hello from Python"},
    timeout=10,
)
print(resp.status_code, resp.json())
```

### Node.js (`fetch`)
```javascript
const res = await fetch("https://your-domain.example/smsmulti/api.php?action=send", {
  method: "POST",
  headers: {
    "Authorization": "Bearer YOUR_64_HEX_API_KEY",
    "Content-Type": "application/json",
  },
  body: JSON.stringify({
    device_id: 1,
    phone: "+14155552671",
    message: "Hello from Node.js",
  }),
});
console.log(res.status, await res.json());
```

---

## 5. HTTP Error Codes

| Code | Meaning |
| --- | --- |
| `200` | Request succeeded |
| `201` | SMS queued successfully |
| `400` | Invalid parameter, phone number, message, or unknown action |
| `401` | Missing, invalid, or revoked Bearer token/API key |
| `403` | Device token is already bound to a different `X-Device-ID` |
| `404` | Message not found |
| `405` | HTTP method not allowed for this endpoint |
| `409` | Conflict (message not claimed by this device or cannot be cancelled) |
| `419` | Expired/invalid CSRF token on admin form |
| `429` | Too many failed admin login attempts |
| `503` | Temporary SQLite queue error |

---

## 6. Database Schema (Auto-Migrated)

Tables are created and migrated automatically by `gateway_db()` in `common.php`:
- `devices` — `id`, `label`, `token_hash`, `device_id`, `active`, `last_seen`, `battery_level`, `app_version`, `created_at`
- `sms` — `id`, `target_device_id`, `phone`, `message`, `status`, `attempts`, `max_attempts`, `error_message`, `locked_by`, `locked_at`, `sent_at`, `updated_at`, `created_at`
- `api_keys` — `id`, `label`, `key_hash`, `active`, `last_used`, `created_at`
- `admin_login_attempts` — `id`, `ip_hash`, `attempted_at`
