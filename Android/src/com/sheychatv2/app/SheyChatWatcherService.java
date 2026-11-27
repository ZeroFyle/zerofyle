package com.sheychatv2.app;

import android.app.Notification;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.app.Service;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.graphics.Color;
import android.media.AudioAttributes;
import android.media.RingtoneManager;
import android.net.Uri;
import android.os.Build;
import android.os.Handler;
import android.os.IBinder;
import android.os.Looper;
import android.webkit.CookieManager;
import android.webkit.ValueCallback;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;

import org.json.JSONArray;
import org.json.JSONObject;

import java.io.BufferedReader;
import java.io.InputStreamReader;
import java.net.HttpURLConnection;
import java.net.URL;
import java.net.URLEncoder;

public class SheyChatWatcherService extends Service {

    public static final String ACTION_START = "com.sheychatv2.app.WATCHER_START";
    public static final String ACTION_STOP = "com.sheychatv2.app.WATCHER_STOP";
    public static final String ACTION_FORCE_POLL = "com.sheychatv2.app.WATCHER_FORCE_POLL";

    public static final String WATCHER_CHANNEL_ID = "sheychat_watcher_service_channel";
    public static final String MESSAGES_CHANNEL_ID = "sheychat_messages_channel";
    public static final String CALLS_CHANNEL_ID = "sheychat_calls_channel";
    public static final int FOREGROUND_NOTIFICATION_ID = 1001;

    public static final long POLL_INTERVAL_MS = 60_000L; // Genau 60 Sekunden (1 Minute)

    private static final String PREFS_NAME = "SheychatPrefs";
    private static final String KEY_LOGGED_IN = "is_logged_in";
    private static final String KEY_USERNAME = "logged_username";
    private static final String KEY_EMAIL = "logged_email";

    private static final String WATCHER_URL = "https://zerofyle.de/watcher.php";
    private static final String CALLS_URL = "https://zerofyle.de/calls.php";

    private Handler pollHandler;
    private Runnable pollRunnable;
    private Handler callCheckHandler;
    private Runnable callCheckRunnable;
    private WebView watcherWebView;
    private SharedPreferences prefs;

    private int lastReportedTotal = -1;
    private String lastReportedAnnouncementId = "";
    private String lastReportedCallId = "";

    @Override
    public void onCreate() {
        super.onCreate();
        prefs = getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
        createNotificationChannels();

        pollHandler = new Handler(Looper.getMainLooper());
        pollRunnable = new Runnable() {
            @Override
            public void run() {
                performPoll();
                if (pollHandler != null) {
                    pollHandler.postDelayed(this, POLL_INTERVAL_MS);
                }
            }
        };

        // Schneller Anruf-Prüfer im Hintergrund (alle 5 Sekunden für sofortiges Klingeln)
        startFastCallChecker();

        // Starte als Foreground Service, um Schließen durch Android zu verhindern
        startForeground(FOREGROUND_NOTIFICATION_ID, buildForegroundNotification("Wächter aktiv • Anruf- & Chatüberwachung"));
    }

    private void startFastCallChecker() {
        callCheckHandler = new Handler(Looper.getMainLooper());
        callCheckRunnable = new Runnable() {
            @Override
            public void run() {
                checkIncomingCallsFast();
                if (callCheckHandler != null) {
                    callCheckHandler.postDelayed(this, 5000L);
                }
            }
        };
        callCheckHandler.postDelayed(callCheckRunnable, 2000L);
    }

    private void checkIncomingCallsFast() {
        if (prefs == null) {
            prefs = getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
        }
        if (!prefs.getBoolean(KEY_LOGGED_IN, false)) return;

        // 1. Wenn Anruf aktiv ist: Notification sofort abbrechen
        if (MainActivity.isCallActiveGlobal) {
            NotificationManager nm = (NotificationManager) getSystemService(Context.NOTIFICATION_SERVICE);
            if (nm != null) nm.cancel(5001);
            return;
        }

        // 2. Wenn App im Vordergrund ist: MainActivity handhabt Klingelton im Dialog
        if (MainActivity.isAppForegroundGlobal) {
            NotificationManager nm = (NotificationManager) getSystemService(Context.NOTIFICATION_SERVICE);
            if (nm != null) nm.cancel(5001);
            return;
        }

        final String email = prefs.getString(KEY_EMAIL, "");
        final String username = prefs.getString(KEY_USERNAME, "");
        final String userIdentifier = !email.isEmpty() ? email : username;
        if (userIdentifier.trim().isEmpty()) return;

        new Thread(new Runnable() {
            @Override
            public void run() {
                try {
                    String urlStr = CALLS_URL + "?action=check_incoming&user=" + URLEncoder.encode(userIdentifier.trim(), "UTF-8")
                            + (!username.isEmpty() ? "&alt_user=" + URLEncoder.encode(username.trim(), "UTF-8") : "")
                            + "&_t=" + System.currentTimeMillis();
                    URL u = new URL(urlStr);
                    HttpURLConnection conn = (HttpURLConnection) u.openConnection();
                    conn.setRequestMethod("GET");
                    conn.setConnectTimeout(4000);
                    conn.setReadTimeout(4000);
                    if (conn.getResponseCode() == 200) {
                        BufferedReader br = new BufferedReader(new InputStreamReader(conn.getInputStream(), "UTF-8"));
                        StringBuilder sb = new StringBuilder();
                        String line;
                        while ((line = br.readLine()) != null) sb.append(line);
                        br.close();

                        String res = sb.toString();
                        if (res.contains("{") && res.contains("}")) {
                            int s = res.indexOf("{");
                            int e = res.lastIndexOf("}") + 1;
                            JSONObject j = new JSONObject(res.substring(s, e));
                            if ("incoming".equalsIgnoreCase(j.optString("status"))) {
                                final String cId = j.optString("call_id");
                                final String caller = j.optString("caller");
                                final String chatType = j.optString("chat_type", "direct");
                                final String groupName = j.optString("group_name", "");
                                if (!cId.isEmpty() && !cId.equals(lastReportedCallId) && !MainActivity.isCallActiveGlobal && !MainActivity.isAppForegroundGlobal) {
                                    lastReportedCallId = cId;
                                    String displayName = ("group".equalsIgnoreCase(chatType) && !groupName.isEmpty())
                                            ? groupName + " (" + caller + ")" : caller;
                                    notifyIncomingCall(cId, displayName);
                                }
                            } else {
                                if (!lastReportedCallId.isEmpty()) {
                                    lastReportedCallId = "";
                                    NotificationManager nm = (NotificationManager) getSystemService(Context.NOTIFICATION_SERVICE);
                                    if (nm != null) nm.cancel(5001);
                                }
                            }
                        }
                    }
                    conn.disconnect();
                } catch (Exception ignored) {}
            }
        }).start();
    }

    @Override
    public int onStartCommand(Intent intent, int flags, int startId) {
        if (intent != null) {
            String action = intent.getAction();
            if (ACTION_STOP.equals(action)) {
                stopSelf();
                return START_NOT_STICKY;
            } else if (ACTION_FORCE_POLL.equals(action)) {
                performPoll();
                return START_STICKY;
            }
        }

        // Timer starten falls noch nicht aktiv
        if (pollHandler != null) {
            pollHandler.removeCallbacks(pollRunnable);
            // Sofort erster Durchlauf, danach alle 60s
            pollHandler.post(pollRunnable);
        }

        return START_STICKY;
    }

    private void performPoll() {
        if (prefs == null) {
            prefs = getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
        }

        boolean isLoggedIn = prefs.getBoolean(KEY_LOGGED_IN, false);
        if (!isLoggedIn) {
            return;
        }

        String username = prefs.getString(KEY_USERNAME, "");
        String email = prefs.getString(KEY_EMAIL, "");
        final String userIdentifier = !email.isEmpty() ? email : username;

        if (userIdentifier == null || userIdentifier.trim().isEmpty()) {
            return;
        }

        // Führe HTTP-Abfrage in separatem Hintergrund-Thread aus (zuverlässig auch bei Display aus)
        new Thread(new Runnable() {
            @Override
            public void run() {
                try {
                    String encodedUser = URLEncoder.encode(userIdentifier.trim(), "UTF-8");
                    String fullUrl = WATCHER_URL + "?user=" + encodedUser + "&t=" + System.currentTimeMillis();
                    URL url = new URL(fullUrl);
                    HttpURLConnection conn = (HttpURLConnection) url.openConnection();
                    conn.setRequestMethod("GET");
                    conn.setConnectTimeout(8000);
                    conn.setReadTimeout(8000);
                    conn.connect();
                    if (conn.getResponseCode() == 200) {
                        BufferedReader reader = new BufferedReader(new InputStreamReader(conn.getInputStream()));
                        StringBuilder sb = new StringBuilder();
                        String line;
                        while ((line = reader.readLine()) != null) {
                            sb.append(line);
                        }
                        reader.close();
                        conn.disconnect();
                        final String res = sb.toString();
                        new Handler(Looper.getMainLooper()).post(new Runnable() {
                            @Override
                            public void run() {
                                handleWatcherResponse(res);
                            }
                        });
                        return;
                    }
                    conn.disconnect();
                } catch (Exception ignored) {}

                // Fallback via WebView
                Looper mainLooper = Looper.getMainLooper();
                if (mainLooper != null) {
                    new Handler(mainLooper).post(new Runnable() {
                        @Override
                        public void run() {
                            pollViaWebView(userIdentifier);
                        }
                    });
                }
            }
        }).start();
    }

    private void pollViaWebView(String userIdentifier) {
        try {
            if (watcherWebView == null) {
                watcherWebView = new WebView(getApplicationContext());
                WebSettings ws = watcherWebView.getSettings();
                ws.setJavaScriptEnabled(true);
                ws.setDomStorageEnabled(true);
                CookieManager.getInstance().setAcceptCookie(true);
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.LOLLIPOP) {
                    CookieManager.getInstance().setAcceptThirdPartyCookies(watcherWebView, true);
                }
                watcherWebView.setWebViewClient(new WebViewClient() {
                    @Override
                    public void onReceivedSslError(WebView view, android.webkit.SslErrorHandler handler, android.net.http.SslError error) {
                        handler.proceed();
                    }
                    @Override
                    public void onPageFinished(WebView view, String url) {
                        view.evaluateJavascript("(function() { return document.body ? document.body.innerText : ''; })();", new ValueCallback<String>() {
                            @Override
                            public void onReceiveValue(String rawJson) {
                                handleWatcherResponse(rawJson);
                            }
                        });
                    }
                });
            }

            String encodedUser = URLEncoder.encode(userIdentifier.trim(), "UTF-8");
            String fullUrl = WATCHER_URL + "?user=" + encodedUser + "&t=" + System.currentTimeMillis();
            watcherWebView.loadUrl(fullUrl);
        } catch (Exception ignored) {}
    }

    private void handleWatcherResponse(String rawJson) {
        if (rawJson == null) return;
        String content = rawJson;
        if (content.startsWith("\"") && content.endsWith("\"")) {
            content = content.substring(1, content.length() - 1);
            content = content.replace("\\\"", "\"").replace("\\\\", "\\").replace("\\n", "\n").replace("\\r", "\r");
        }
        if (!content.contains("{") || !content.contains("}")) return;

        try {
            int start = content.indexOf("{");
            int end = content.lastIndexOf("}") + 1;
            JSONObject json = new JSONObject(content.substring(start, end));

            if (!"success".equalsIgnoreCase(json.optString("status"))) {
                return;
            }

            boolean hasNew = json.optBoolean("has_new", false);
            int totalUnread = json.optInt("total_unread", 0);

            // 1. Private Chats auswerten
            JSONObject privObj = json.optJSONObject("private_chats");
            if (privObj != null) {
                JSONArray senders = privObj.optJSONArray("senders");
                if (senders != null && senders.length() > 0) {
                    for (int i = 0; i < senders.length(); i++) {
                        JSONObject sObj = senders.optJSONObject(i);
                        if (sObj != null) {
                            String senderKey = sObj.optString("sender_key", "");
                            String dispName = sObj.optString("display_name", senderKey);
                            String preview = sObj.optString("latest_message", "Neue Nachricht");
                            int count = sObj.optInt("unread_count", 1);
                            String timeStr = sObj.optString("latest_time", "");

                            notifyPrivateMessage(senderKey, dispName, preview, count, timeStr);
                        }
                    }
                }
            }

            // 2. Gruppen-Chats auswerten
            JSONObject groupObj = json.optJSONObject("group_chats");
            if (groupObj != null) {
                JSONArray groups = groupObj.optJSONArray("groups");
                if (groups != null && groups.length() > 0) {
                    for (int i = 0; i < groups.length(); i++) {
                        JSONObject gObj = groups.optJSONObject(i);
                        if (gObj != null) {
                            int groupId = gObj.optInt("group_id", 0);
                            String groupName = gObj.optString("group_name", "Gruppe");
                            String senderName = gObj.optString("latest_sender", "Mitglied");
                            String preview = gObj.optString("latest_message", "Neue Nachricht");
                            int count = gObj.optInt("unread_count", 1);

                            notifyGroupMessage(groupId, groupName, senderName, preview, count);
                        }
                    }
                }
            }

            // 3. Admin-Durchsagen auswerten
            JSONObject ann = json.optJSONObject("announcement");
            if (ann != null) {
                String annId = ann.optString("announcement_id", "");
                if (!annId.isEmpty() && !annId.equals(lastReportedAnnouncementId)) {
                    lastReportedAnnouncementId = annId;
                    String title = ann.optString("title", "Admin-Durchsage");
                    String msg = ann.optString("message", "");
                    notifyAnnouncement(title, msg, ann.optString("type", "alert"));
                }
            }

            // 4. Anrufe auswerten
            JSONObject call = json.optJSONObject("incoming_call");
            if (call != null) {
                String callId = call.optString("call_id", "");
                if (!callId.isEmpty() && !callId.equals(lastReportedCallId) && !MainActivity.isCallActiveGlobal && !MainActivity.isAppForegroundGlobal) {
                    lastReportedCallId = callId;
                    String callerName = call.optString("caller_name", "Unbekannt");
                    notifyIncomingCall(callId, callerName);
                }
            } else {
                if (!lastReportedCallId.isEmpty()) {
                    lastReportedCallId = "";
                    NotificationManager nm = (NotificationManager) getSystemService(Context.NOTIFICATION_SERVICE);
                    if (nm != null) nm.cancel(5001);
                }
            }

            // Wenn alle Nachrichten gelesen wurden, Benachrichtigungen aufräumen
            if (totalUnread == 0 && lastReportedTotal > 0) {
                clearMessageNotifications();
            }
            lastReportedTotal = totalUnread;

        } catch (Exception ignored) {}
    }

    private void notifyPrivateMessage(String senderKey, String dispName, String preview, int count, String timeStr) {
        NotificationManager nm = (NotificationManager) getSystemService(Context.NOTIFICATION_SERVICE);
        if (nm == null) return;

        Intent intent = new Intent(this, MainActivity.class);
        intent.setAction("OPEN_CHAT");
        intent.putExtra("from_watcher", true);
        intent.putExtra("target_chat_user", senderKey);
        intent.putExtra("target_chat_name", dispName);
        intent.setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP);

        int flags = PendingIntent.FLAG_UPDATE_CURRENT;
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
            flags |= PendingIntent.FLAG_IMMUTABLE;
        }

        int notifId = 2000 + Math.abs(senderKey.hashCode() % 1000);
        PendingIntent pi = PendingIntent.getActivity(this, notifId, intent, flags);

        String title = "Zerofyle";
        String contentText = "Nachricht von " + dispName;

        Notification.Builder builder;
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            builder = new Notification.Builder(this, MESSAGES_CHANNEL_ID);
        } else {
            builder = new Notification.Builder(this);
        }

        builder.setSmallIcon(R.drawable.ic_stat_notify_chat)
                .setContentTitle(title)
                .setContentText(contentText)
                .setAutoCancel(true)
                .setContentIntent(pi)
                .setPriority(Notification.PRIORITY_HIGH)
                .setCategory(Notification.CATEGORY_MESSAGE)
                .setDefaults(Notification.DEFAULT_ALL)
                .setSound(RingtoneManager.getDefaultUri(RingtoneManager.TYPE_NOTIFICATION))
                .setVibrate(new long[]{0, 250, 150, 250});

        nm.notify(notifId, builder.build());
    }

    private void notifyGroupMessage(int groupId, String groupName, String senderName, String preview, int count) {
        NotificationManager nm = (NotificationManager) getSystemService(Context.NOTIFICATION_SERVICE);
        if (nm == null) return;

        Intent intent = new Intent(this, MainActivity.class);
        intent.setAction("OPEN_GROUP");
        intent.putExtra("from_watcher", true);
        intent.putExtra("target_group_id", groupId);
        intent.putExtra("target_group_name", groupName);
        intent.setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP);

        int flags = PendingIntent.FLAG_UPDATE_CURRENT;
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
            flags |= PendingIntent.FLAG_IMMUTABLE;
        }

        int notifId = 3000 + (groupId % 1000);
        PendingIntent pi = PendingIntent.getActivity(this, notifId, intent, flags);

        String title = "Zerofyle";
        String contentText = "Nachricht von " + senderName + (groupName != null && !groupName.isEmpty() ? (" in " + groupName) : "");

        Notification.Builder builder;
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            builder = new Notification.Builder(this, MESSAGES_CHANNEL_ID);
        } else {
            builder = new Notification.Builder(this);
        }

        builder.setSmallIcon(R.drawable.ic_stat_notify_chat)
                .setContentTitle(title)
                .setContentText(contentText)
                .setAutoCancel(true)
                .setContentIntent(pi)
                .setPriority(Notification.PRIORITY_HIGH)
                .setCategory(Notification.CATEGORY_MESSAGE)
                .setDefaults(Notification.DEFAULT_ALL)
                .setSound(RingtoneManager.getDefaultUri(RingtoneManager.TYPE_NOTIFICATION))
                .setVibrate(new long[]{0, 250, 150, 250});

        nm.notify(notifId, builder.build());
    }

    private void notifyAnnouncement(String title, String message, String type) {
        NotificationManager nm = (NotificationManager) getSystemService(Context.NOTIFICATION_SERVICE);
        if (nm == null) return;

        Intent intent = new Intent(this, MainActivity.class);
        intent.setAction("OPEN_ANNOUNCEMENT");
        intent.setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP);

        int flags = PendingIntent.FLAG_UPDATE_CURRENT;
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
            flags |= PendingIntent.FLAG_IMMUTABLE;
        }

        PendingIntent pi = PendingIntent.getActivity(this, 4001, intent, flags);

        Notification.Builder builder;
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            builder = new Notification.Builder(this, MESSAGES_CHANNEL_ID);
        } else {
            builder = new Notification.Builder(this);
        }

        builder.setSmallIcon(R.drawable.ic_stat_notify_chat)
                .setContentTitle("🚨 Durchsage: " + title)
                .setContentText(message)
                .setAutoCancel(true)
                .setContentIntent(pi)
                .setPriority(Notification.PRIORITY_HIGH)
                .setCategory(Notification.CATEGORY_EVENT)
                .setDefaults(Notification.DEFAULT_ALL)
                .setSound(RingtoneManager.getDefaultUri(RingtoneManager.TYPE_NOTIFICATION))
                .setVibrate(new long[]{0, 400, 200, 400, 200, 600});

        nm.notify(4001, builder.build());
    }

    private void notifyIncomingCall(String callId, String callerName) {
        NotificationManager nm = (NotificationManager) getSystemService(Context.NOTIFICATION_SERVICE);
        if (nm == null) return;

        Intent intent = new Intent(this, MainActivity.class);
        intent.setAction("INCOMING_CALL");
        intent.putExtra("call_id", callId);
        intent.setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP);

        int flags = PendingIntent.FLAG_UPDATE_CURRENT;
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
            flags |= PendingIntent.FLAG_IMMUTABLE;
        }

        PendingIntent pi = PendingIntent.getActivity(this, 5001, intent, flags);

        Notification.Builder builder;
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            builder = new Notification.Builder(this, CALLS_CHANNEL_ID);
        } else {
            builder = new Notification.Builder(this);
        }

        builder.setSmallIcon(R.drawable.ic_stat_notify_chat)
                .setContentTitle("📞 Eingehender Anruf von " + callerName)
                .setContentText("Tippen, um ZeroFyle zu öffnen und anzunehmen")
                .setAutoCancel(true)
                .setContentIntent(pi)
                .setFullScreenIntent(pi, true)
                .setPriority(Notification.PRIORITY_MAX)
                .setCategory(Notification.CATEGORY_CALL)
                .setDefaults(Notification.DEFAULT_ALL)
                .setSound(RingtoneManager.getDefaultUri(RingtoneManager.TYPE_RINGTONE))
                .setVibrate(new long[]{0, 800, 400, 800, 400, 800});

        nm.notify(5001, builder.build());
    }

    private void clearMessageNotifications() {
        NotificationManager nm = (NotificationManager) getSystemService(Context.NOTIFICATION_SERVICE);
        if (nm != null) {
            // Lösche vorherige Nachrichten-Benachrichtigungen
            for (int i = 2000; i <= 3999; i++) {
                nm.cancel(i);
            }
        }
    }

    private Notification buildForegroundNotification(String statusText) {
        Intent openAppIntent = new Intent(this, MainActivity.class);
        openAppIntent.setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP);

        int flags = PendingIntent.FLAG_UPDATE_CURRENT;
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
            flags |= PendingIntent.FLAG_IMMUTABLE;
        }
        PendingIntent pi = PendingIntent.getActivity(this, 100, openAppIntent, flags);

        Notification.Builder builder;
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            builder = new Notification.Builder(this, WATCHER_CHANNEL_ID);
        } else {
            builder = new Notification.Builder(this);
        }

        builder.setSmallIcon(R.drawable.ic_stat_notify_chat)
                .setContentTitle("🛡️ ZeroFyle Hintergrund-Dienst")
                .setContentText(statusText)
                .setContentIntent(pi)
                .setOngoing(true);

        return builder.build();
    }

    private void createNotificationChannels() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            NotificationManager nm = (NotificationManager) getSystemService(Context.NOTIFICATION_SERVICE);
            if (nm == null) return;

            // 1. Kanal für den stillen Foreground Service
            NotificationChannel serviceChannel = new NotificationChannel(
                    WATCHER_CHANNEL_ID,
                    "ZeroFyle Hintergrund-Dienst",
                    NotificationManager.IMPORTANCE_LOW
            );
            serviceChannel.setDescription("Hält die sichere Verbindung im Hintergrund aufrecht");
            serviceChannel.setShowBadge(false);
            nm.createNotificationChannel(serviceChannel);

            // 2. Kanal für eingehende Nachrichten (mit Heads-up Banner, Ton & Vibration)
            NotificationChannel msgChannel = new NotificationChannel(
                    MESSAGES_CHANNEL_ID,
                    "ZeroFyle Nachrichten & Chats",
                    NotificationManager.IMPORTANCE_HIGH
            );
            msgChannel.setDescription("Benachrichtigungen für neue private Nachrichten, Gruppen und Durchsagen");
            msgChannel.enableLights(true);
            msgChannel.setLightColor(Color.CYAN);
            msgChannel.enableVibration(true);
            msgChannel.setVibrationPattern(new long[]{0, 250, 150, 250});

            Uri soundUri = RingtoneManager.getDefaultUri(RingtoneManager.TYPE_NOTIFICATION);
            AudioAttributes audioAttributes = new AudioAttributes.Builder()
                    .setContentType(AudioAttributes.CONTENT_TYPE_SONIFICATION)
                    .setUsage(AudioAttributes.USAGE_NOTIFICATION_COMMUNICATION_INSTANT)
                    .build();
            msgChannel.setSound(soundUri, audioAttributes);
            msgChannel.setLockscreenVisibility(Notification.VISIBILITY_PUBLIC);
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                msgChannel.setAllowBubbles(true);
            }
            nm.createNotificationChannel(msgChannel);

            // 3. Kanal für eingehende Live-Telefonanrufe (Ringtone & Vollbild-Banner)
            NotificationChannel callChannel = new NotificationChannel(
                    CALLS_CHANNEL_ID,
                    "ZeroFyle Live-Telefonanrufe",
                    NotificationManager.IMPORTANCE_HIGH
            );
            callChannel.setDescription("Klingelton und Vollbild-Anzeige für eingehende Telefonanrufe");
            callChannel.enableLights(true);
            callChannel.setLightColor(Color.GREEN);
            callChannel.enableVibration(true);
            callChannel.setVibrationPattern(new long[]{0, 800, 400, 800, 400, 800});
            Uri callSound = RingtoneManager.getDefaultUri(RingtoneManager.TYPE_RINGTONE);
            if (callSound == null) callSound = RingtoneManager.getDefaultUri(RingtoneManager.TYPE_NOTIFICATION);
            AudioAttributes callAudioAttr = new AudioAttributes.Builder()
                    .setContentType(AudioAttributes.CONTENT_TYPE_SONIFICATION)
                    .setUsage(AudioAttributes.USAGE_NOTIFICATION_RINGTONE)
                    .build();
            callChannel.setSound(callSound, callAudioAttr);
            callChannel.setLockscreenVisibility(Notification.VISIBILITY_PUBLIC);
            nm.createNotificationChannel(callChannel);
        }
    }

    @Override
    public void onDestroy() {
        if (pollHandler != null) {
            pollHandler.removeCallbacks(pollRunnable);
        }
        if (callCheckHandler != null) {
            callCheckHandler.removeCallbacks(callCheckRunnable);
        }
        if (watcherWebView != null) {
            try {
                watcherWebView.destroy();
            } catch (Exception ignored) {}
            watcherWebView = null;
        }
        super.onDestroy();
    }

    @Override
    public IBinder onBind(Intent intent) {
        return null;
    }
}
