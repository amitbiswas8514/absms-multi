package com.my.absmsmulti;

import android.Manifest;
import android.app.AlertDialog;
import android.content.ClipData;
import android.content.ClipboardManager;
import android.content.Context;
import android.content.DialogInterface;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.net.Uri;
import android.os.BatteryManager;
import android.os.Build;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.text.InputType;
import android.view.View;
import android.widget.EditText;
import android.widget.LinearLayout;
import android.widget.Toast;

import androidx.appcompat.app.AppCompatActivity;
import androidx.core.content.ContextCompat;

import com.my.absmsmulti.databinding.MainBinding;

import java.util.ArrayList;
import java.util.List;
import java.util.regex.Pattern;

public class MainActivity extends AppCompatActivity {
    private static final int REQUEST_SERVICE_PERMISSIONS = 101;
    private static final Pattern DEVICE_TOKEN = Pattern.compile("^[a-fA-F0-9]{64}$");

    private MainBinding binding;
    private final Handler uiHandler = new Handler(Looper.getMainLooper());
    private final Runnable refreshRunnable = new Runnable() {
        @Override
        public void run() {
            updateStatusUi();
            uiHandler.postDelayed(this, 2000);
        }
    };

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        binding = MainBinding.inflate(getLayoutInflater());
        setContentView(binding.getRoot());
        setSupportActionBar(binding.Toolbar);
        binding.button1.setOnClickListener(view -> showServerDialog());
        binding.button2.setOnClickListener(view -> toggleService());
        binding.deviceIdRow.setOnClickListener(view -> copyDeviceId());
        binding.resetStatsBtn.setOnClickListener(view -> {
            SmsService.resetStats(this);
            updateStatusUi();
            Toast.makeText(this, "Counters reset.", Toast.LENGTH_SHORT).show();
        });
        binding.edittext1.setVisibility(View.GONE);
        updateStatusUi();
    }

    @Override
    protected void onResume() {
        super.onResume();
        if (binding != null) {
            updateStatusUi();
            uiHandler.removeCallbacks(refreshRunnable);
            uiHandler.postDelayed(refreshRunnable, 2000);
        }
    }

    @Override
    protected void onPause() {
        uiHandler.removeCallbacks(refreshRunnable);
        super.onPause();
    }

    private void copyDeviceId() {
        String id = SmsService.getDeviceId(this);
        ClipboardManager cm = (ClipboardManager) getSystemService(Context.CLIPBOARD_SERVICE);
        if (cm != null) {
            cm.setPrimaryClip(ClipData.newPlainText("Device ID", id));
            Toast.makeText(this, "Device ID copied to clipboard.", Toast.LENGTH_SHORT).show();
        }
    }

    private void showServerDialog() {
        LinearLayout fields = new LinearLayout(this);
        fields.setOrientation(LinearLayout.VERTICAL);
        int padding = (int) (20 * getResources().getDisplayMetrics().density);
        fields.setPadding(padding, padding / 2, padding, 0);

        EditText urlInput = new EditText(this);
        urlInput.setSingleLine(true);
        urlInput.setHint("https://your-domain.example/smsmulti/");
        urlInput.setInputType(InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_URI);
        urlInput.setText(SmsService.getSavedServer(this));

        EditText tokenInput = new EditText(this);
        tokenInput.setSingleLine(true);
        tokenInput.setHint("64-char device token from admin page");
        tokenInput.setInputType(InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_PASSWORD);
        tokenInput.setText(SmsService.getSavedToken(this));

        fields.addView(urlInput);
        fields.addView(tokenInput);
        AlertDialog dialog = new AlertDialog.Builder(this)
                .setTitle("Configure SMS Server")
                .setMessage("Enter the HTTPS URL for your PHP backend and the unique token created for this device.")
                .setView(fields)
                .setPositiveButton("Save", null)
                .setNegativeButton("Cancel", null)
                .create();
        dialog.setOnShowListener(ignored -> dialog.getButton(DialogInterface.BUTTON_POSITIVE).setOnClickListener(view -> {
            String server = urlInput.getText().toString().trim();
            String token = tokenInput.getText().toString().trim();
            Uri uri = Uri.parse(server);
            boolean validServer = "https".equalsIgnoreCase(uri.getScheme())
                    && uri.getHost() != null && !uri.getHost().isEmpty()
                    && uri.getUserInfo() == null && uri.getQuery() == null && uri.getFragment() == null;
            if (!validServer) {
                urlInput.setError("Enter an HTTPS URL without credentials, query, or fragment.");
                return;
            }
            if (!DEVICE_TOKEN.matcher(token).matches()) {
                tokenInput.setError("Paste the 64-character token created for this device.");
                return;
            }
            SmsService.saveServer(this, server, token);
            updateStatusUi();
            Toast.makeText(this, "Server credentials saved securely.", Toast.LENGTH_LONG).show();
            dialog.dismiss();
        }));
        dialog.show();
    }

    private void toggleService() {
        if (SmsService.isEnabled(this)) {
            stopService(new Intent(this, SmsService.class));
            SmsService.setEnabled(this, false);
            updateStatusUi();
            Toast.makeText(this, "SMS sending stopped.", Toast.LENGTH_SHORT).show();
            return;
        }

        if (SmsService.getSavedServer(this).isEmpty() || SmsService.getSavedToken(this).isEmpty()) {
            Toast.makeText(this, "Configure your HTTPS server URL and device token first.", Toast.LENGTH_LONG).show();
            showServerDialog();
            return;
        }

        new AlertDialog.Builder(this)
                .setTitle("Enable automatic SMS sending?")
                .setMessage("While enabled, this phone sends messages queued for its registered device through the SIM. Only enable this for a server and recipients you are authorized to use.")
                .setNegativeButton("Cancel", null)
                .setPositiveButton("Enable", (dialog, which) -> requestServicePermissions())
                .show();
    }

    private void requestServicePermissions() {
        List<String> permissions = new ArrayList<>();
        if (checkSelfPermission(Manifest.permission.SEND_SMS) != PackageManager.PERMISSION_GRANTED) {
            permissions.add(Manifest.permission.SEND_SMS);
        }
        if (Build.VERSION.SDK_INT >= 33 && checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED) {
            permissions.add(Manifest.permission.POST_NOTIFICATIONS);
        }
        if (!permissions.isEmpty()) {
            requestPermissions(permissions.toArray(new String[0]), REQUEST_SERVICE_PERMISSIONS);
        } else {
            startSmsService();
        }
    }

    @Override
    public void onRequestPermissionsResult(int requestCode, String[] permissions, int[] grantResults) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults);
        if (requestCode != REQUEST_SERVICE_PERMISSIONS) return;
        boolean smsGranted = checkSelfPermission(Manifest.permission.SEND_SMS) == PackageManager.PERMISSION_GRANTED;
        boolean notificationsGranted = Build.VERSION.SDK_INT < 33
                || checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) == PackageManager.PERMISSION_GRANTED;
        if (smsGranted && notificationsGranted) {
            startSmsService();
        } else {
            Toast.makeText(this, "SMS permission and notifications are required to enable the service.", Toast.LENGTH_LONG).show();
        }
    }

    private void startSmsService() {
        Intent service = new Intent(this, SmsService.class);
        SmsService.setEnabled(this, true);
        try {
            if (Build.VERSION.SDK_INT >= 26) startForegroundService(service);
            else startService(service);
            updateStatusUi();
        } catch (RuntimeException error) {
            SmsService.setEnabled(this, false);
            Toast.makeText(this, "The SMS service could not be started on this Android version.", Toast.LENGTH_LONG).show();
        }
    }

    private int readBatteryPercent() {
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

    private void updateStatusUi() {
        if (binding == null) return;
        boolean enabled = SmsService.isEnabled(this);
        String lastStatus = SmsService.getLastStatus(this);
        boolean isError = lastStatus != null && (lastStatus.contains("failed") || lastStatus.contains("unavailable") || lastStatus.contains("No internet"));

        if (enabled && isError) {
            binding.statusPill.setText("RETRYING");
            binding.statusPill.setBackgroundResource(R.drawable.bg_pill_error);
            binding.statusPill.setTextColor(ContextCompat.getColor(this, R.color.accent_red));
        } else if (enabled) {
            binding.statusPill.setText("ONLINE");
            binding.statusPill.setBackgroundResource(R.drawable.bg_pill_online);
            binding.statusPill.setTextColor(ContextCompat.getColor(this, R.color.accent_green));
        } else {
            binding.statusPill.setText("STOPPED");
            binding.statusPill.setBackgroundResource(R.drawable.bg_pill_stopped);
            binding.statusPill.setTextColor(ContextCompat.getColor(this, R.color.text_secondary));
        }

        binding.button2.setText(enabled ? "Stop SMS Service" : "Start SMS Service");
        binding.button2.setBackgroundResource(enabled ? R.drawable.bg_btn_stop : R.drawable.bg_btn_start);
        binding.statusText.setText(lastStatus);

        binding.sentCountText.setText(String.valueOf(SmsService.getSentCount(this)));
        binding.failedCountText.setText(String.valueOf(SmsService.getFailedCount(this)));

        int battery = readBatteryPercent();
        binding.batteryText.setText(battery >= 0 ? battery + "%" : "--%");

        String server = SmsService.getSavedServer(this);
        String hostLabel = "Not configured";
        if (!server.isEmpty()) {
            Uri uri = Uri.parse(server);
            hostLabel = uri.getHost() != null ? uri.getHost() : server;
        }
        binding.serverText.setText(hostLabel);

        String deviceId = SmsService.getDeviceId(this);
        binding.deviceIdText.setText(deviceId.length() > 14 ? deviceId.substring(0, 14) + "…" : deviceId);
    }
}
