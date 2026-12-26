package com.my.absmsmulti;

import android.content.Context;
import android.os.Build;
import android.telephony.SmsManager;

import java.util.ArrayList;

public class SmsUtil {

    public static final class SmsResult {
        public final boolean accepted;
        public final String error;

        public SmsResult(boolean accepted, String error) {
            this.accepted = accepted;
            this.error = error == null ? "" : error;
        }
    }

    public SmsResult sendSMS(Context context, String phoneNumber, String message) {
        if (phoneNumber == null || phoneNumber.trim().isEmpty()) {
            return new SmsResult(false, "Recipient phone number is empty.");
        }
        if (message == null || message.trim().isEmpty()) {
            return new SmsResult(false, "Message body is empty.");
        }
        try {
            SmsManager smsManager = resolveSmsManager(context);
            if (smsManager == null) {
                return new SmsResult(false, "SmsManager unavailable on this device.");
            }
            ArrayList<String> parts = smsManager.divideMessage(message);
            if (parts.size() > 1) {
                smsManager.sendMultipartTextMessage(phoneNumber.trim(), null, parts, null, null);
            } else {
                smsManager.sendTextMessage(phoneNumber.trim(), null, message, null, null);
            }
            return new SmsResult(true, "");
        } catch (Exception e) {
            String msg = e.getMessage();
            return new SmsResult(false, (msg == null || msg.isEmpty()) ? e.getClass().getSimpleName() : msg);
        }
    }

    private SmsManager resolveSmsManager(Context context) {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S && context != null) {
            return context.getSystemService(SmsManager.class);
        }
        return SmsManager.getDefault();
    }
}
