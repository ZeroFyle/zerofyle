package com.sheychatv2.app;

import android.app.Notification;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.graphics.Color;
import android.media.RingtoneManager;
import android.os.Build;

public class CalendarReminderReceiver extends BroadcastReceiver {
    public static final String CHANNEL_ID = "sheychat_calendar_channel";
    public static final String ACTION_CALENDAR_REMINDER = "com.sheychatv2.app.CALENDAR_REMINDER";

    @Override
    public void onReceive(Context context, Intent intent) {
        if (intent == null) return;
        String title = intent.getStringExtra("title");
        String category = intent.getStringExtra("category");
        String date = intent.getStringExtra("date");
        String time = intent.getStringExtra("time");
        int eventId = intent.getIntExtra("eventId", (int) (System.currentTimeMillis() & 0xfffffff));

        if (title == null || title.isEmpty()) {
            title = "Terminerinnerung";
        }

        NotificationManager nm = (NotificationManager) context.getSystemService(Context.NOTIFICATION_SERVICE);
        if (nm == null) return;

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            NotificationChannel channel = new NotificationChannel(
                    CHANNEL_ID,
                    "Zero File Kalender-Erinnerungen",
                    NotificationManager.IMPORTANCE_HIGH);
            channel.setDescription("Benachrichtigungen für anstehende Termine und Wiedervorlagen");
            channel.enableLights(true);
            channel.setLightColor(Color.CYAN);
            channel.enableVibration(true);
            nm.createNotificationChannel(channel);
        }

        Intent openIntent = new Intent(context, MainActivity.class);
        openIntent.setAction("OPEN_CALENDAR");
        openIntent.putExtra("target_date", date);
        openIntent.setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP);

        int flags = PendingIntent.FLAG_UPDATE_CURRENT;
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
            flags |= PendingIntent.FLAG_IMMUTABLE;
        }
        PendingIntent pi = PendingIntent.getActivity(context, eventId, openIntent, flags);

        Notification.Builder builder;
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            builder = new Notification.Builder(context, CHANNEL_ID);
        } else {
            builder = new Notification.Builder(context);
        }

        StringBuilder content = new StringBuilder();
        if (category != null && !category.isEmpty()) {
            content.append("[").append(category).append("] ");
        }
        if (time != null && !time.isEmpty()) {
            content.append("Um ").append(time).append(" Uhr");
        } else if (date != null && !date.isEmpty()) {
            content.append("Am ").append(MainActivity.formatGermanDate(date));
        }

        builder.setSmallIcon(R.drawable.ic_launcher)
                .setContentTitle("📅 " + title)
                .setContentText(content.toString())
                .setAutoCancel(true)
                .setContentIntent(pi)
                .setSound(RingtoneManager.getDefaultUri(RingtoneManager.TYPE_NOTIFICATION))
                .setVibrate(new long[]{0, 350, 150, 350});

        nm.notify(eventId, builder.build());

        // E-Mail-Erinnerung an den Nutzer versenden (falls aktiviert)
        final boolean sendEmail = intent.getBooleanExtra("sendEmail", false);
        final String toEmail = intent.getStringExtra("toEmail");
        final String userName = intent.getStringExtra("userName");
        final String notes = intent.getStringExtra("notes");
        final String color = intent.getStringExtra("color");
        final String remindInfo = intent.getStringExtra("remindInfo");
        final String finalTitle = title;
        final String finalCategory = category;
        final String finalDate = date;
        final String finalTime = time;

        if (sendEmail && toEmail != null && !toEmail.trim().isEmpty()) {
            new Thread(new Runnable() {
                @Override
                public void run() {
                    try {
                        String postData = "action=send_calendar_reminder"
                                + "&to_email=" + java.net.URLEncoder.encode(toEmail.trim(), "UTF-8")
                                + "&user_name=" + java.net.URLEncoder.encode(userName != null ? userName : "", "UTF-8")
                                + "&title=" + java.net.URLEncoder.encode(finalTitle != null ? finalTitle : "", "UTF-8")
                                + "&category=" + java.net.URLEncoder.encode(finalCategory != null ? finalCategory : "", "UTF-8")
                                + "&color=" + java.net.URLEncoder.encode(color != null ? color : "#38bdf8", "UTF-8")
                                + "&date=" + java.net.URLEncoder.encode(finalDate != null ? finalDate : "", "UTF-8")
                                + "&time=" + java.net.URLEncoder.encode(finalTime != null ? finalTime : "", "UTF-8")
                                + "&notes=" + java.net.URLEncoder.encode(notes != null ? notes : "", "UTF-8")
                                + "&remind_info=" + java.net.URLEncoder.encode(remindInfo != null ? remindInfo : "", "UTF-8");

                        try {
                            javax.net.ssl.TrustManager[] trustAllCerts = new javax.net.ssl.TrustManager[]{
                                new javax.net.ssl.X509TrustManager() {
                                    public java.security.cert.X509Certificate[] getAcceptedIssuers() { return new java.security.cert.X509Certificate[0]; }
                                    public void checkClientTrusted(java.security.cert.X509Certificate[] certs, String authType) {}
                                    public void checkServerTrusted(java.security.cert.X509Certificate[] certs, String authType) {}
                                }
                            };
                            javax.net.ssl.SSLContext sc = javax.net.ssl.SSLContext.getInstance("TLS");
                            sc.init(null, trustAllCerts, new java.security.SecureRandom());
                            javax.net.ssl.HttpsURLConnection.setDefaultSSLSocketFactory(sc.getSocketFactory());
                            javax.net.ssl.HttpsURLConnection.setDefaultHostnameVerifier(new javax.net.ssl.HostnameVerifier() {
                                public boolean verify(String hostname, javax.net.ssl.SSLSession session) { return true; }
                            });
                        } catch (Exception ignored) {}
                        java.net.URL u = new java.net.URL("https://zerofyle.de/messages.php");
                        java.net.HttpURLConnection conn = (java.net.HttpURLConnection) u.openConnection();
                        conn.setRequestMethod("POST");
                        conn.setDoOutput(true);
                        conn.setConnectTimeout(8000);
                        conn.setReadTimeout(8000);
                        conn.setRequestProperty("Content-Type", "application/x-www-form-urlencoded; charset=UTF-8");
                        try {
                            String cookie = android.webkit.CookieManager.getInstance().getCookie("https://zerofyle.de/messages.php");
                            if (cookie != null) {
                                conn.setRequestProperty("Cookie", cookie);
                            }
                        } catch (Exception ignored) {}
                        
                        java.io.OutputStream os = conn.getOutputStream();
                        os.write(postData.getBytes("UTF-8"));
                        os.flush();
                        os.close();
                        conn.getResponseCode(); // Trigger execution
                        conn.disconnect();
                    } catch (Exception ignored) {}
                }
            }).start();
        }
    }
}
