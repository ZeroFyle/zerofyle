package com.sheychatv2.app;

import android.app.Notification;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.app.RemoteInput;
import android.content.ComponentName;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.graphics.Color;
import android.os.Build;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.provider.Settings;
import android.service.notification.NotificationListenerService;
import android.service.notification.StatusBarNotification;
import android.text.TextUtils;
import android.util.Log;
import org.json.JSONArray;
import org.json.JSONObject;

import java.text.SimpleDateFormat;
import java.util.Date;
import java.util.HashMap;
import java.util.Locale;
import java.util.Map;

/**
 * ZeroFyle WhatsApp Bridge (Variante 1 & Lösung A)
 * - Empfängt WhatsApp-Nachrichten über Android NotificationListenerService (100% lokal, kein Meta-Login)
 * - Lösung A: Unterdrückt/schließt automatisch die originale WhatsApp-Benachrichtigung (cancelNotification),
 *   damit keine doppelten Popups auf dem Bildschirm erscheinen.
 * - Ermöglicht direktes Antworten über Androids RemoteInput (Direct Reply) direkt aus ZeroFyle heraus.
 */
public class WhatsAppNotificationListenerService extends NotificationListenerService {

    private static final String TAG = "ZeroFyle_WABridge";
    public static final String PREFS_NAME = "SheychatPrefs"; // Exakt wie in MainActivity!
    public static final String PREF_MODULE_KEY = "sheychat_module_whatsapp";
    public static final String PREF_SUPPRESS_KEY = "sheychat_wa_suppress_popups";
    public static final String ACTION_WA_MESSAGE_UPDATE = "com.sheychatv2.app.WHATSAPP_MESSAGE_UPDATE";
    public static final String CHANNEL_ID_WA = "zerofyle_whatsapp_bridge_channel";

    // Zwischenspeicher für aktive Antwort-Aktionen pro Kontakt
    private static final Map<String, CachedReplyAction> replyActions = new HashMap<>();
    private static WhatsAppNotificationListenerService instance = null;

    public static class CachedReplyAction {
        public PendingIntent pendingIntent;
        public RemoteInput remoteInput;
        public long timestamp;

        public CachedReplyAction(PendingIntent pi, RemoteInput ri) {
            this.pendingIntent = pi;
            this.remoteInput = ri;
            this.timestamp = System.currentTimeMillis();
        }
    }

    @Override
    public void onListenerConnected() {
        super.onListenerConnected();
        instance = this;
        Log.i(TAG, "ZeroFyle WhatsApp Bridge verbunden und aktiv.");
    }

    @Override
    public void onListenerDisconnected() {
        super.onListenerDisconnected();
        instance = null;
        Log.i(TAG, "ZeroFyle WhatsApp Bridge getrennt.");
    }

    @Override
    public void onNotificationPosted(StatusBarNotification sbn) {
        if (sbn == null) return;

        final String pkg = sbn.getPackageName();
        if (!"com.whatsapp".equals(pkg) && !"com.whatsapp.w4b".equals(pkg)) {
            return; // Nur WhatsApp & WhatsApp Business
        }

        SharedPreferences prefs = getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
        boolean moduleActive = prefs.getBoolean(PREF_MODULE_KEY, false);
        if (!moduleActive) {
            Log.d(TAG, "WhatsApp Benachrichtigung ignoriert: Modul im Zero-Store nicht aktiv.");
            return;
        }

        Notification notification = sbn.getNotification();
        if (notification == null || notification.extras == null) return;

        boolean suppressOriginal = prefs.getBoolean(PREF_SUPPRESS_KEY, true);

        // 1. WhatsApp Group-Summary Benachrichtigungen unterdrücken ("6 neue Nachrichten aus 2 Chats")
        // Diese Benachrichtigungen enthalten keine echte Unterhaltung, sondern fassen nur zusammen!
        boolean isGroupSummary = (notification.flags & Notification.FLAG_GROUP_SUMMARY) != 0;
        if (isGroupSummary) {
            if (suppressOriginal) {
                try {
                    cancelNotification(sbn.getKey());
                    Log.d(TAG, "Lösung A: WhatsApp Group-Summary unterdrückt.");
                } catch (Exception ignored) {}
            }
            return; // Keine Chat-Nachricht verarbeiten!
        }

        Bundle extras = notification.extras;
        CharSequence titleCs = extras.getCharSequence(Notification.EXTRA_TITLE);
        CharSequence textCs = extras.getCharSequence(Notification.EXTRA_TEXT);
        CharSequence bigTextCs = extras.getCharSequence(Notification.EXTRA_BIG_TEXT);
        CharSequence convTitle = extras.getCharSequence(Notification.EXTRA_CONVERSATION_TITLE);

        String rawSender = (convTitle != null && !convTitle.toString().trim().isEmpty())
                ? convTitle.toString().trim()
                : ((titleCs != null) ? titleCs.toString().trim() : "");

        String sender = sanitizeSenderName(rawSender);
        String message = (textCs != null) ? textCs.toString().trim() : ((bigTextCs != null) ? bigTextCs.toString().trim() : "");

        if (sender.isEmpty() || sender.equals("Unbekannt")) {
            return;
        }

        // System- & Sammel-Meldungen von WhatsApp herausfiltern
        String checkStr = (rawSender + " " + sender + " " + message).toLowerCase();
        if (sender.equalsIgnoreCase("WhatsApp") ||
            checkStr.contains("neue nachricht") ||
            checkStr.contains("neuen nachrichten") ||
            checkStr.contains("new message") ||
            checkStr.contains("ungelesene nachricht") ||
            checkStr.contains("nachrichten aus") ||
            checkStr.contains("messages from") ||
            checkStr.contains("whatsapp web") ||
            checkStr.contains("ende-zu-ende") ||
            checkStr.contains("backup") ||
            checkStr.contains("neue nachrichten werden gesucht") ||
            checkStr.contains("möglicherweise hast du neue nachrichten") ||
            checkStr.contains("checking for new messages")) {
            if (suppressOriginal) {
                try { cancelNotification(sbn.getKey()); } catch (Exception ignored) {}
            }
            return;
        }

        // 2. Suche nach RemoteInput (Antwort-Funktion) in den Notification-Actions
        Notification.Action replyAction = null;
        RemoteInput replyRemoteInput = null;

        if (notification.actions != null) {
            for (Notification.Action act : notification.actions) {
                if (act.getRemoteInputs() != null && act.getRemoteInputs().length > 0) {
                    for (RemoteInput ri : act.getRemoteInputs()) {
                        replyAction = act;
                        replyRemoteInput = ri;
                        break;
                    }
                }
                if (replyAction != null) break;
            }
        }

        // Cache Action für spätere Antworten (mehrfach registrieren zur sicheren Auffindung)
        if (replyAction != null && replyAction.actionIntent != null && replyRemoteInput != null && !sender.isEmpty()) {
            CachedReplyAction cachedAct = new CachedReplyAction(replyAction.actionIntent, replyRemoteInput);
            synchronized (replyActions) {
                replyActions.put(sender, cachedAct);
                replyActions.put(rawSender, cachedAct);
                replyActions.put(cleanIdentifier(sender), cachedAct);
            }
            Log.d(TAG, "RemoteInput-Antwortaktion für " + sender + " erfolgreich gecacht.");
        }

        // 3. Android MessagingStyle Nachrichten oder Einzelnachricht auswerten
        android.os.Parcelable[] msgs = null;
        try {
            msgs = (android.os.Parcelable[]) extras.get(Notification.EXTRA_MESSAGES);
        } catch (Exception ignored) {}

        int newMessagesAdded = 0;
        String latestMsgText = message;
        long latestMsgTime = sbn.getPostTime();
        String activeSender = sender;

        if (msgs != null && msgs.length > 0) {
            for (int i = 0; i < msgs.length; i++) {
                if (msgs[i] instanceof Bundle) {
                    Bundle b = (Bundle) msgs[i];
                    CharSequence bText = b.getCharSequence("text");
                    if (bText == null || bText.toString().trim().isEmpty()) continue;
                    String itemText = bText.toString().trim();
                    long itemTime = b.getLong("time", 0);
                    if (itemTime <= 0) itemTime = sbn.getPostTime();

                    // Der Chatpartner ist immer die feste Konversation (sender), damit kein Kontakt-Duplikat entsteht!
                    String itemSender = sender;

                    String lower = itemText.toLowerCase();
                    if (lower.contains("neue nachricht") || lower.contains("new message") || lower.contains("ungelesene")) {
                        continue;
                    }

                    boolean saved = saveIncomingWhatsAppMessage(itemSender, itemText, itemTime);
                    if (saved) {
                        newMessagesAdded++;
                        latestMsgText = itemText;
                        latestMsgTime = itemTime;
                        activeSender = itemSender;
                    }
                }
            }
        } else if (!sender.isEmpty() && !message.isEmpty()) {
            boolean saved = saveIncomingWhatsAppMessage(sender, message, sbn.getPostTime());
            if (saved) {
                newMessagesAdded++;
                latestMsgText = message;
                latestMsgTime = sbn.getPostTime();
                activeSender = sender;
            }
        }

        // 4. LÖSUNG A: Auto-Popup-Unterdrückung
        if (suppressOriginal) {
            try {
                cancelNotification(sbn.getKey());
                Log.d(TAG, "Lösung A aktiv: Original WhatsApp-Popup für " + sender + " unterdrückt.");
            } catch (Exception e) {
                Log.w(TAG, "Konnte WhatsApp-Benachrichtigung nicht abbrechen: " + e.getMessage());
            }
        }

        // 5. Nur wenn tatsächlich neue Nachrichten hinzugekommen sind, Zähler erhöhen & UI aktualisieren!
        if (newMessagesAdded > 0 && !activeSender.isEmpty()) {
            Log.i(TAG, newMessagesAdded + " neue Nachricht(en) gespeichert von: " + activeSender);
            updateWhatsAppContactList(activeSender, latestMsgText, latestMsgTime, newMessagesAdded);

            // ZeroFyle UI per Broadcast benachrichtigen
            try {
                Intent updateIntent = new Intent(ACTION_WA_MESSAGE_UPDATE);
                updateIntent.setPackage(getPackageName()); // Für Android 14 Sicherheit
                updateIntent.putExtra("sender", activeSender);
                updateIntent.putExtra("message", latestMsgText);
                sendBroadcast(updateIntent);
            } catch (Exception ignored) {}

            // Falls ZeroFyle im Hintergrund ist, saubere ZeroFyle-Benachrichtigung posten
            postZeroFyleNotificationIfNeeded(activeSender, latestMsgText);
        }
    }

    private boolean saveIncomingWhatsAppMessage(String sender, String message, long postTime) {
        if (sender == null || sender.isEmpty() || message == null || message.isEmpty()) {
            return false;
        }
        try {
            SharedPreferences prefs = getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
            String cleanSender = cleanIdentifier(sender);
            String chatKey = "chat_history_wa_" + cleanSender;

            String raw = prefs.getString(chatKey, "[]");
            JSONArray arr = new JSONArray(raw);

            // Prüfen, ob exakt diese Nachricht bereits im Verlauf existiert
            // (WhatsApp sendet bestehende Benachrichtigungen bei jedem Update erneut)
            int checkStart = Math.max(0, arr.length() - 50);
            for (int i = checkStart; i < arr.length(); i++) {
                JSONObject existingMsg = arr.getJSONObject(i);
                if (!existingMsg.optBoolean("outgoing", false)) {
                    String exText = existingMsg.optString("text", "");
                    long exTimestamp = existingMsg.optLong("msg_time", existingMsg.optLong("timestamp", 0));

                    if (message.equals(exText)) {
                        // Wenn Zeitstempel exakt identisch oder innerhalb 30s: Duplikat ignorieren!
                        if (exTimestamp == postTime || Math.abs(exTimestamp - postTime) < 30000) {
                            return false;
                        }
                    }
                }
            }

            SimpleDateFormat sdf = new SimpleDateFormat("HH:mm", Locale.GERMANY);
            String timeStr = sdf.format(new Date(postTime > 0 ? postTime : System.currentTimeMillis()));

            JSONObject msgObj = new JSONObject();
            msgObj.put("id", System.currentTimeMillis());
            msgObj.put("outgoing", false);
            msgObj.put("is_read", false);
            msgObj.put("text", message);
            msgObj.put("time", timeStr);
            msgObj.put("timestamp", postTime > 0 ? postTime : System.currentTimeMillis());
            msgObj.put("msg_time", postTime);
            msgObj.put("source", "whatsapp");

            arr.put(msgObj);
            prefs.edit().putString(chatKey, arr.toString()).apply();
            return true; // Echte neue Nachricht hinzugefügt
        } catch (Exception e) {
            Log.e(TAG, "Fehler beim Speichern der WhatsApp-Nachricht: " + e.getMessage());
            return false;
        }
    }

    private void updateWhatsAppContactList(String sender, String lastMsg, long postTime, int newCount) {
        try {
            SharedPreferences prefs = getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
            String rawList = prefs.getString("sheychat_whatsapp_contacts", "[]");
            JSONArray list = new JSONArray(rawList);

            String canonName = sanitizeSenderName(sender);
            String cleanSender = cleanIdentifier(canonName);

            JSONArray newList = new JSONArray();
            JSONObject existing = null;

            for (int i = 0; i < list.length(); i++) {
                JSONObject c = list.getJSONObject(i);
                String cName = sanitizeSenderName(c.optString("name", ""));
                String cClean = cleanIdentifier(c.optString("clean_id", cName));

                // Match wenn gleicher bereinigter Name ODER gleiche bereinigte ID!
                if (cleanSender.equalsIgnoreCase(cClean) || canonName.equalsIgnoreCase(cName)) {
                    if (existing == null) {
                        existing = c;
                    } else {
                        // Falls bereits ein Duplikat in der Liste existierte: merge unread
                        existing.put("unread", existing.optInt("unread", 0) + c.optInt("unread", 0));
                    }
                } else {
                    newList.put(c);
                }
            }

            // Unread zählt nur ECHTE neue Nachrichten hinzu, nicht mehrfache Benachrichtigungs-Updates!
            int currentUnread = existing != null ? existing.optInt("unread", 0) : 0;
            int unread = currentUnread + newCount;

            SimpleDateFormat sdf = new SimpleDateFormat("HH:mm", Locale.GERMANY);
            String timeStr = sdf.format(new Date(postTime > 0 ? postTime : System.currentTimeMillis()));

            JSONObject updated = new JSONObject();
            updated.put("name", canonName);
            updated.put("clean_id", cleanSender);
            updated.put("last_message", lastMsg);
            updated.put("time", timeStr);
            updated.put("unread", unread);
            updated.put("last_active", System.currentTimeMillis());

            // An den Anfang der Liste stellen
            JSONArray finalArr = new JSONArray();
            finalArr.put(updated);
            for (int i = 0; i < newList.length(); i++) {
                finalArr.put(newList.getJSONObject(i));
            }

            prefs.edit().putString("sheychat_whatsapp_contacts", finalArr.toString()).apply();
        } catch (Exception e) {
            Log.e(TAG, "Fehler beim Aktualisieren der WhatsApp-Kontaktliste: " + e.getMessage());
        }
    }

    private void postZeroFyleNotificationIfNeeded(String sender, String message) {
        try {
            NotificationManager nm = (NotificationManager) getSystemService(Context.NOTIFICATION_SERVICE);
            if (nm == null) return;

            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                NotificationChannel chan = new NotificationChannel(
                        CHANNEL_ID_WA,
                        "ZeroFyle WhatsApp-Brücke",
                        NotificationManager.IMPORTANCE_HIGH
                );
                chan.setDescription("Nachrichten aus der WhatsApp-Brücke mit automatischer Popup-Unterdrückung");
                chan.enableLights(true);
                chan.setLightColor(Color.GREEN);
                chan.enableVibration(true);
                nm.createNotificationChannel(chan);
            }

            Intent openAppIntent = new Intent(this, MainActivity.class);
            openAppIntent.setAction("OPEN_WA_CHAT");
            openAppIntent.putExtra("wa_sender", sender);
            openAppIntent.putExtra("wa_email", "wa_" + cleanIdentifier(sender));
            openAppIntent.setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP);

            PendingIntent pi = PendingIntent.getActivity(
                    this,
                    sender.hashCode(),
                    openAppIntent,
                    PendingIntent.FLAG_UPDATE_CURRENT | (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M ? PendingIntent.FLAG_IMMUTABLE : 0)
            );

            Notification.Builder nb;
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                nb = new Notification.Builder(this, CHANNEL_ID_WA);
            } else {
                nb = new Notification.Builder(this);
            }

            nb.setContentTitle("🟢 WhatsApp • " + sender)
              .setContentText(message)
              .setSmallIcon(R.drawable.ic_launcher)
              .setContentIntent(pi)
              .setAutoCancel(true)
              .setPriority(Notification.PRIORITY_HIGH);

            nm.notify(("wa_" + cleanIdentifier(sender)).hashCode(), nb.build());

        } catch (Exception e) {
            Log.e(TAG, "Konnte ZeroFyle WhatsApp-Benachrichtigung nicht posten: " + e.getMessage());
        }
    }

    // =========================================================================
    // ÖFFENTLICHE STATISCHE HILFSMETHODEN FÜR DIE APP
    // =========================================================================

    /**
     * Prüft, ob der Benutzer ZeroFyle den Android-Benachrichtigungszugriff erteilt hat.
     */
    public static boolean isNotificationAccessGranted(Context context) {
        if (context == null) return false;
        String pkgName = context.getPackageName();
        String flat = Settings.Secure.getString(context.getContentResolver(), "enabled_notification_listeners");
        if (!TextUtils.isEmpty(flat)) {
            String[] names = flat.split(":");
            for (String name : names) {
                ComponentName cn = ComponentName.unflattenFromString(name);
                if (cn != null && TextUtils.equals(pkgName, cn.getPackageName())) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Öffnet direkt die Android-Systemeinstellungen zur Aktivierung des Benachrichtigungszugriffs.
     */
    public static void openNotificationAccessSettings(Context context) {
        if (context == null) return;
        try {
            Intent intent = new Intent(Settings.ACTION_NOTIFICATION_LISTENER_SETTINGS);
            intent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
            context.startActivity(intent);
        } catch (Exception e) {
            try {
                Intent fallback = new Intent(Settings.ACTION_SETTINGS);
                fallback.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
                context.startActivity(fallback);
            } catch (Exception ignored) {}
        }
    }

    /**
     * Versendet eine Antwort an WhatsApp über RemoteInput im Hintergrund (ohne WhatsApp zu öffnen).
     */
    public static boolean sendWhatsAppReply(Context context, String sender, String replyText) {
        if (context == null || TextUtils.isEmpty(sender) || TextUtils.isEmpty(replyText)) {
            return false;
        }

        CachedReplyAction action;
        synchronized (replyActions) {
            action = replyActions.get(sender);
        }

        if (action == null || action.pendingIntent == null || action.remoteInput == null) {
            Log.w(TAG, "Keine aktive RemoteInput-Aktion für Kontakt " + sender + " gefunden.");
            return false;
        }

        try {
            Intent replyIntent = new Intent();
            Bundle bundle = new Bundle();
            bundle.putCharSequence(action.remoteInput.getResultKey(), replyText);
            RemoteInput.addResultsToIntent(new RemoteInput[]{action.remoteInput}, replyIntent, bundle);

            action.pendingIntent.send(context, 0, replyIntent);
            Log.i(TAG, "Antwort an WhatsApp für " + sender + " erfolgreich im Hintergrund abgesetzt.");

            // Antwort auch lokal in ZeroFyle Chatverlauf speichern
            saveOutgoingWhatsAppReply(context, sender, replyText);
            return true;

        } catch (Exception e) {
            Log.e(TAG, "Fehler beim Senden der WhatsApp-Antwort: " + e.getMessage());
            return false;
        }
    }

    public static boolean hasActiveReplySession(String sender) {
        if (sender == null) return false;
        synchronized (replyActions) {
            return replyActions.containsKey(sender);
        }
    }

    private static void saveOutgoingWhatsAppReply(Context context, String sender, String replyText) {
        try {
            SharedPreferences prefs = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
            String cleanSender = cleanIdentifier(sender);
            String chatKey = "chat_history_wa_" + cleanSender;

            String raw = prefs.getString(chatKey, "[]");
            JSONArray arr = new JSONArray(raw);

            SimpleDateFormat sdf = new SimpleDateFormat("HH:mm", Locale.GERMANY);
            String timeStr = sdf.format(new Date());

            JSONObject msgObj = new JSONObject();
            msgObj.put("id", System.currentTimeMillis());
            msgObj.put("outgoing", true);
            msgObj.put("is_read", true);
            msgObj.put("text", replyText);
            msgObj.put("time", timeStr);
            msgObj.put("timestamp", System.currentTimeMillis());
            msgObj.put("source", "whatsapp");

            arr.put(msgObj);
            prefs.edit().putString(chatKey, arr.toString()).apply();

        } catch (Exception ignored) {}
    }

    /**
     * Simuliert eine Testnachricht, um die ZeroFyle-Anzeige und UI direkt zu testen.
     */
    public static void injectTestMessage(Context context, String sender, String text) {
        if (context == null) return;
        try {
            SharedPreferences prefs = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
            String cleanSender = cleanIdentifier(sender);
            String chatKey = "chat_history_wa_" + cleanSender;

            String raw = prefs.getString(chatKey, "[]");
            JSONArray arr = new JSONArray(raw);

            SimpleDateFormat sdf = new SimpleDateFormat("HH:mm", Locale.GERMANY);
            String timeStr = sdf.format(new Date());

            JSONObject msgObj = new JSONObject();
            msgObj.put("id", System.currentTimeMillis());
            msgObj.put("outgoing", false);
            msgObj.put("is_read", false);
            msgObj.put("text", text);
            msgObj.put("time", timeStr);
            msgObj.put("timestamp", System.currentTimeMillis());
            msgObj.put("source", "whatsapp");

            arr.put(msgObj);
            prefs.edit().putString(chatKey, arr.toString()).apply();

            // Kontakt aktualisieren
            String rawList = prefs.getString("sheychat_whatsapp_contacts", "[]");
            JSONArray list = new JSONArray(rawList);
            JSONArray newList = new JSONArray();
            JSONObject existing = null;

            for (int i = 0; i < list.length(); i++) {
                JSONObject c = list.getJSONObject(i);
                if (sender.equalsIgnoreCase(c.optString("name"))) {
                    existing = c;
                } else {
                    newList.put(c);
                }
            }

            int unread = existing != null ? existing.optInt("unread", 0) + 1 : 1;
            JSONObject updated = new JSONObject();
            updated.put("name", sender);
            updated.put("clean_id", cleanSender);
            updated.put("last_message", text);
            updated.put("time", timeStr);
            updated.put("unread", unread);
            updated.put("last_active", System.currentTimeMillis());

            JSONArray finalArr = new JSONArray();
            finalArr.put(updated);
            for (int i = 0; i < newList.length(); i++) {
                finalArr.put(newList.getJSONObject(i));
            }
            prefs.edit().putString("sheychat_whatsapp_contacts", finalArr.toString()).apply();

            Intent updateIntent = new Intent(ACTION_WA_MESSAGE_UPDATE);
            updateIntent.setPackage(context.getPackageName());
            updateIntent.putExtra("sender", sender);
            updateIntent.putExtra("message", text);
            context.sendBroadcast(updateIntent);

        } catch (Exception ignored) {}
    }

    public static String sanitizeSenderName(String rawName) {
        if (rawName == null) return "Unbekannt";
        String s = rawName.trim();
        // Entferne Anhänge wie " (2)", " (2 neue Nachrichten)", " (3 ungelesene)", " (5 Nachrichten)", " (1)"
        s = s.replaceAll("\\s*\\(\\s*\\d+[^\\)]*\\)$", "").trim();
        s = s.replaceAll("\\s+", " ").trim();
        if (s.isEmpty()) return "Unbekannt";
        return s;
    }

    public static String cleanIdentifier(String name) {
        if (name == null) return "unknown";
        String s = sanitizeSenderName(name);
        String id = s.toLowerCase().replaceAll("[^a-z0-9_]", "_").replaceAll("_+", "_");
        if (id.startsWith("_")) id = id.substring(1);
        if (id.endsWith("_")) id = id.substring(0, id.length() - 1);
        // Entferne evtl. alte Zahlensuffixe wie _2 oder _3
        id = id.replaceAll("_+\\d+$", "").replaceAll("_+\\d+_$", "");
        if (id.isEmpty()) return "unknown";
        return id;
    }
}
