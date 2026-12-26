package com.my.absmsmulti;

import android.app.Notification;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.app.Service;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.content.pm.PackageInfo;
import android.net.ConnectivityManager;
import android.net.Network;
import android.net.NetworkCapabilities;
import android.net.NetworkInfo;
import android.os.BatteryManager;
import android.os.Build;
import android.os.Handler;
import android.os.IBinder;
import android.os.Looper;

import org.json.JSONArray;
import org.json.JSONObject;

import java.io.BufferedReader;
import java.io.InputStream;
import java.io.InputStreamReader;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.net.URLEncoder;
import java.nio.charset.StandardCharsets;
import java.util.UUID;
import java.util.concurrent.atomic.AtomicBoolean;

public class SmsService extends Service {
    private static final String PREFS = "gateway_config";
    private static final String DEFAULT_SERVER = "";
    private static final String CHANNEL_ID = "sms_gateway";
    private static final int BASE_LOOP_DELAY_MS = 5000;
    private static final int MAX_BACKOFF_MS = 60000;
    private static final int HEARTBEAT_DELAY_MS = 15000;
    private static final int NOTIFICATION_ID = 1;

    public static final String ACTION_PAUSE = "com.my.absmsmulti.PAUSE_SERVICE";
    public static final String ACTION_RESUME = "com.my.absmsmulti.RESUME_SERVICE";

    private final AtomicBoolean requestInFlight = new AtomicBoolean(false);
    private Handler handler;
    private SmsUtil smsUtil;
    private NotificationManager notificationManager;
    private boolean paused;
    private boolean foregroundStarted;
    private long lastHeartbeat;
    private int consecutiveFailures;
    private String deviceId;
    private String appVersion = "1.0";

    public static boolean isEnabled(Context context) {
        return context.getSharedPreferences(PREFS, MODE_PRIVATE).getBoolean("service_enabled", false);
    }

    public static void setEnabled(Context context, boolean enabled) {
        context.getSharedPreferences(PREFS, MODE_PRIVATE).edit().putBoolean("service_enabled", enabled).apply();
    }

    public static String getSavedServer(Context context) {
        String server = context.getSharedPreferences(PREFS, MODE_PRIVATE).getString("server_url", DEFAULT_SERVER);
        server = server == null ? "" : server.trim();
        return server.isEmpty() || server.endsWith("/") ? server : server + "/";
    }

    public static String getSavedToken(Context context) {
        String token = context.getSharedPreferences(PREFS, MODE_PRIVATE).getString("device_token", "");
        return token == null ? "" : token;
    }

    public static String getDeviceId(Context context) {
        SharedPreferences preferences = context.getSharedPreferences(PREFS, MODE_PRIVATE);
        String id = preferences.getString("device_id", "");
        if (id == null || id.isEmpty()) {
            id = UUID.randomUUID().toString().replace("-", "");
            preferences.edit().putString("device_id", id).apply();
        }
        return id;
    }

    public static int getSentCount(Context context) {
        return context.getSharedPreferences(PREFS, MODE_PRIVATE).getInt("stat_sent", 0);
    }

    public static int getFailedCount(Context context) {
        return context.getSharedPreferences(PREFS, MODE_PRIVATE).getInt("stat_failed", 0);
    }

    public static void resetStats(Context context) {
        context.getSharedPreferences(PREFS, MODE_PRIVATE).edit()
                .putInt("stat_sent", 0)
                .putInt("stat_failed", 0)
                .apply();
    }

    public static String getLastStatus(Context context) {
        return context.getSharedPreferences(PREFS, MODE_PRIVATE).getString("last_status", "Idle");
    }

    public static void saveServer(Context context, String server, String token) {
        String normalized = server.trim();
        if (!normalized.endsWith("/")) normalized += "/";
        context.getSharedPreferences(PREFS, MODE_PRIVATE).edit()
                .putString("server_url", normalized)
                .putString("device_token", token.trim().toLowerCase())
                .apply();
    }

    private void recordStatus(String status) {
        getSharedPreferences(PREFS, MODE_PRIVATE).edit().putString("last_status", status).apply();
        updateNotification(status);
    }

    private void incrementStat(String key) {
        SharedPreferences prefs = getSharedPreferences(PREFS, MODE_PRIVATE);
        prefs.edit().putInt(key, prefs.getInt(key, 0) + 1).apply();
    }

    @Override
    public void onCreate() {
        super.onCreate();
        handler = new Handler(Looper.getMainLooper());
        smsUtil = new SmsUtil();
        notificationManager = (NotificationManager) getSystemService(NOTIFICATION_SERVICE);
        deviceId = getDeviceId(this);
        appVersion = resolveAppVersion();
        ensureForegroundImmediate("Waiting for the SMS server");
        scheduleNext(1500);
    }

    @Override
    public int onStartCommand(Intent intent, int flags, int startId) {
        ensureForegroundImmediate("Starting SMS Gateway");
        if (!isEnabled(this) || getSavedServer(this).isEmpty() || getSavedToken(this).isEmpty()) {
            stopSelf();
            return START_NOT_STICKY;
        }
        if (intent != null && ACTION_PAUSE.equals(intent.getAction())) {
            paused = true;
            recordStatus("Paused");
        } else if (intent != null && ACTION_RESUME.equals(intent.getAction())) {
            paused = false;
            consecutiveFailures = 0;
            recordStatus("Resumed");
            scheduleNext(500);
        }
        return START_NOT_STICKY;
    }

    @Override
    public void onDestroy() {
        if (handler != null) handler.removeCallbacksAndMessages(null);
        recordStatus("Stopped");
        if (notificationManager != null) notificationManager.cancel(NOTIFICATION_ID);
        if (Build.VERSION.SDK_INT >= 24) stopForeground(STOP_FOREGROUND_REMOVE);
        else stopForeground(true);
        super.onDestroy();
    }

    @Override
    public IBinder onBind(Intent intent) {
        return null;
    }

    private void scheduleNext(long delayMs) {
        if (handler == null) return;
        handler.removeCallbacksAndMessages(null);
        handler.postDelayed(() -> {
            if (!isEnabled(SmsService.this)) {
                stopSelf();
                return;
            }
            long nextDelay = BASE_LOOP_DELAY_MS;
            if (paused) {
                recordStatus("Paused");
                return;
            } else if (!isNetworkAvailable()) {
                recordStatus("No internet connection");
                nextDelay = Math.min(BASE_LOOP_DELAY_MS * 2, MAX_BACKOFF_MS);
            } else {
                long now = System.currentTimeMillis();
                if (now - lastHeartbeat >= HEARTBEAT_DELAY_MS) {
                    sendHeartbeat();
                    lastHeartbeat = now;
                }
                fetchAndSendOneMessage();
                if (consecutiveFailures > 0) {
                    int shift = Math.min(consecutiveFailures, 4);
                    nextDelay = Math.min(BASE_LOOP_DELAY_MS * (1 << shift), MAX_BACKOFF_MS);
                }
            }
            if (!paused && isEnabled(SmsService.this)) {
                scheduleNext(nextDelay);
            }
        }, delayMs);
    }

    private HttpURLConnection openConnection(String path) throws Exception {
        String base = getSavedServer(this);
        if (!base.startsWith("https://")) {
            throw new IllegalStateException("An HTTPS server URL is required.");
        }
        HttpURLConnection connection = (HttpURLConnection) new URL(base + path).openConnection();
        connection.setConnectTimeout(8000);
        connection.setReadTimeout(12000);
        connection.setUseCaches(false);
        connection.setRequestProperty("Accept", "application/json");
        connection.setRequestProperty("Authorization", "Bearer " + getSavedToken(this));
        connection.setRequestProperty("X-Device-ID", deviceId);
        return connection;
    }

    private int getBatteryPercent() {
        try {
            BatteryManager bm = (BatteryManager) getSystemService(BATTERY_SERVICE);
            if (bm != null) {
                int level = bm.getIntProperty(BatteryManager.BATTERY_PROPERTY_CAPACITY);
                if (level >= 0 && level <= 100) return level;
            }
        } catch (Exception ignored) {
        }
        return -1;
    }

    private String resolveAppVersion() {
        try {
            PackageInfo info = getPackageManager().getPackageInfo(getPackageName(), 0);
            if (info != null && info.versionName != null) {
                return info.versionName;
            }
        } catch (Exception ignored) {
        }
        return "1.0";
    }

    private void sendHeartbeat() {
        new Thread(() -> {
            HttpURLConnection connection = null;
            try {
                connection = openConnection("device.php");
                connection.setRequestMethod("POST");
                connection.setDoOutput(true);
                connection.setRequestProperty("Content-Type", "application/x-www-form-urlencoded; charset=UTF-8");
                StringBuilder body = new StringBuilder("action=ping");
                int battery = getBatteryPercent();
                if (battery >= 0) {
                    body.append("&battery=").append(battery);
                }
                body.append("&app_version=").append(URLEncoder.encode(appVersion, "UTF-8"));
                try (OutputStream output = connection.getOutputStream()) {
                    output.write(body.toString().getBytes(StandardCharsets.UTF_8));
                }
                int code = connection.getResponseCode();
                if (code == HttpURLConnection.HTTP_OK) {
                    consecutiveFailures = 0;
                } else {
                    consecutiveFailures++;
                    recordStatus("Server auth failed (HTTP " + code + ")");
                }
            } catch (Exception ignored) {
                consecutiveFailures++;
                recordStatus("SMS server unavailable");
            } finally {
                if (connection != null) connection.disconnect();
            }
        }, "absms-heartbeat").start();
    }

    private void fetchAndSendOneMessage() {
        if (!requestInFlight.compareAndSet(false, true)) return;
        new Thread(() -> {
            HttpURLConnection connection = null;
            try {
                connection = openConnection("sms.php?sms=unsent");
                int code = connection.getResponseCode();
                if (code != HttpURLConnection.HTTP_OK) {
                    consecutiveFailures++;
                    recordStatus("Server auth failed (HTTP " + code + ")");
                    return;
                }
                consecutiveFailures = 0;
                JSONArray messages = new JSONArray(readResponse(connection.getInputStream()));
                if (messages.length() == 0) {
                    recordStatus("Online · Queue empty");
                    return;
                }
                JSONObject message = messages.getJSONObject(0);
                int id = message.getInt("id");
                String phone = message.getString("phone");
                String body = message.getString("message");
                recordStatus("Sending SMS #" + id + "…");
                SmsUtil.SmsResult result = smsUtil.sendSMS(SmsService.this, phone, body);
                if (result.accepted) {
                    incrementStat("stat_sent");
                    updateStatus(id, "mark_sent", "");
                    recordStatus("Sent SMS #" + id);
                } else {
                    incrementStat("stat_failed");
                    updateStatus(id, "mark_failed", result.error);
                    recordStatus("Failed SMS #" + id);
                }
            } catch (Exception ignored) {
                consecutiveFailures++;
                recordStatus("SMS server unavailable");
            } finally {
                if (connection != null) connection.disconnect();
                requestInFlight.set(false);
            }
        }, "absms-queue").start();
    }

    private String readResponse(InputStream input) throws Exception {
        StringBuilder result = new StringBuilder();
        try (BufferedReader reader = new BufferedReader(new InputStreamReader(input, StandardCharsets.UTF_8))) {
            String line;
            while ((line = reader.readLine()) != null) result.append(line);
        }
        return result.toString();
    }

    private void updateStatus(int id, String action, String errorReason) {
        HttpURLConnection connection = null;
        try {
            connection = openConnection("sms.php");
            connection.setRequestMethod("POST");
            connection.setDoOutput(true);
            connection.setRequestProperty("Content-Type", "application/x-www-form-urlencoded; charset=UTF-8");
            StringBuilder payload = new StringBuilder("action=")
                    .append(URLEncoder.encode(action, "UTF-8"))
                    .append("&id=")
                    .append(id);
            if (errorReason != null && !errorReason.isEmpty()) {
                payload.append("&error=").append(URLEncoder.encode(errorReason, "UTF-8"));
            }
            try (OutputStream output = connection.getOutputStream()) {
                output.write(payload.toString().getBytes(StandardCharsets.UTF_8));
            }
            if (connection.getResponseCode() != HttpURLConnection.HTTP_OK) {
                recordStatus("Status update rejected for #" + id);
            }
        } catch (Exception ignored) {
            recordStatus("Status update failed for #" + id);
        } finally {
            if (connection != null) connection.disconnect();
        }
    }

    private boolean isNetworkAvailable() {
        ConnectivityManager manager = (ConnectivityManager) getSystemService(CONNECTIVITY_SERVICE);
        if (manager == null) return false;
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
            Network network = manager.getActiveNetwork();
            if (network == null) return false;
            NetworkCapabilities caps = manager.getNetworkCapabilities(network);
            return caps != null && caps.hasCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET);
        }
        NetworkInfo info = manager.getActiveNetworkInfo();
        return info != null && info.isConnected();
    }

    private Notification buildNotification(String text) {
        if (Build.VERSION.SDK_INT >= 26) {
            NotificationChannel channel = new NotificationChannel(CHANNEL_ID, "SMS Gateway", NotificationManager.IMPORTANCE_LOW);
            notificationManager.createNotificationChannel(channel);
        }
        Intent actionIntent = new Intent(this, SmsService.class);
        actionIntent.setAction(paused ? ACTION_RESUME : ACTION_PAUSE);
        PendingIntent pendingIntent = PendingIntent.getService(
                this, 0, actionIntent, PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
        Notification.Builder builder = Build.VERSION.SDK_INT >= 26
                ? new Notification.Builder(this, CHANNEL_ID)
                : new Notification.Builder(this);
        return builder.setContentTitle("SMS Gateway")
                .setContentText(text)
                .setSmallIcon(android.R.drawable.ic_dialog_email)
                .setOnlyAlertOnce(true)
                .addAction(paused ? android.R.drawable.ic_media_play : android.R.drawable.ic_media_pause,
                        paused ? "Resume" : "Pause", pendingIntent)
                .build();
    }

    private void ensureForegroundImmediate(String text) {
        if (!foregroundStarted) {
            startForeground(NOTIFICATION_ID, buildNotification(text));
            foregroundStarted = true;
        } else {
            notificationManager.notify(NOTIFICATION_ID, buildNotification(text));
        }
    }

    private void updateNotification(String text) {
        if (handler == null) return;
        handler.post(() -> ensureForegroundImmediate(text));
    }
}
