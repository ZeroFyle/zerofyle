package com.sheychatv2.app;

import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.os.Build;

public class BootReceiver extends BroadcastReceiver {

    private static final String PREFS_NAME = "SheychatPrefs";
    private static final String KEY_LOGGED_IN = "is_logged_in";

    @Override
    public void onReceive(Context context, Intent intent) {
        if (context == null || intent == null) return;

        String action = intent.getAction();
        if (Intent.ACTION_BOOT_COMPLETED.equals(action)
                || Intent.ACTION_MY_PACKAGE_REPLACED.equals(action)
                || "android.intent.action.QUICKBOOT_POWERON".equals(action)
                || "com.htc.intent.action.QUICKBOOT_POWERON".equals(action)) {

            SharedPreferences prefs = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
            boolean isLoggedIn = prefs.getBoolean(KEY_LOGGED_IN, false);

            if (isLoggedIn) {
                // Starte den Hintergrund-Wächter direkt nach dem Hochfahren
                Intent serviceIntent = new Intent(context, SheyChatWatcherService.class);
                serviceIntent.setAction(SheyChatWatcherService.ACTION_START);

                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                    context.startForegroundService(serviceIntent);
                } else {
                    context.startService(serviceIntent);
                }

                // Plane auch den periodischen Alarm-Wächter als Absicherung
                WatcherAlarmReceiver.scheduleAlarm(context);
            }
        }
    }
}
