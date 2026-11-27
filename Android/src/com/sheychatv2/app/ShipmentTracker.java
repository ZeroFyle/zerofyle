package com.sheychatv2.app;

import android.content.Context;
import android.content.SharedPreferences;
import android.util.Log;

import org.json.JSONArray;
import org.json.JSONObject;

import java.io.BufferedReader;
import java.io.InputStreamReader;
import java.net.HttpURLConnection;
import java.net.URL;
import java.net.URLEncoder;
import java.text.SimpleDateFormat;
import java.util.ArrayList;
import java.util.Date;
import java.util.List;
import java.util.Locale;

public class ShipmentTracker {
    private static final String TAG = "ZeroFyleShipment";
    private static final String PREFS_NAME = "SheychatPrefs";
    private static final String KEY_SHIPMENTS = "sheychat_shipments_list";

    public static final String CARRIER_DHL = "dhl";
    public static final String CARRIER_HERMES = "hermes";
    public static final String CARRIER_DPD = "dpd";
    public static final String CARRIER_GLS = "gls";
    public static final String CARRIER_UPS = "ups";
    public static final String CARRIER_AUTO = "auto";

    public static class ShipmentEvent {
        public String date = "";
        public String time = "";
        public String status = "";
        public String location = "";

        public ShipmentEvent() {}

        public ShipmentEvent(String date, String time, String status, String location) {
            this.date = date;
            this.time = time;
            this.status = status;
            this.location = location;
        }

        public JSONObject toJson() {
            try {
                JSONObject o = new JSONObject();
                o.put("date", date);
                o.put("time", time);
                o.put("status", status);
                o.put("location", location);
                return o;
            } catch (Exception ignored) {
                return new JSONObject();
            }
        }

        public static ShipmentEvent fromJson(JSONObject o) {
            if (o == null) return null;
            ShipmentEvent e = new ShipmentEvent();
            e.date = o.optString("date", "");
            e.time = o.optString("time", "");
            e.status = o.optString("status", "");
            e.location = o.optString("location", "");
            return e;
        }
    }

    public static class Shipment {
        public String id = "";
        public String title = "";
        public String trackingNumber = "";
        public String carrier = CARRIER_DHL;
        public String statusText = "Neu angelegt";
        public int statusCode = 0; // 0: Angekündigt, 1: Unterwegs, 2: In Zustellung, 3: Zugestellt, -1: Fehler/Unbekannt
        public String lastUpdated = "";
        public String destination = "";
        public String deliveryDate = "";
        public boolean isDelivered = false;
        public List<ShipmentEvent> events = new ArrayList<>();

        public Shipment() {
            this.id = "ship_" + System.currentTimeMillis();
            this.lastUpdated = formatTimestamp(System.currentTimeMillis());
        }

        public Shipment(String title, String trackingNumber, String carrier) {
            this();
            this.title = title != null ? title.trim() : "";
            this.trackingNumber = trackingNumber != null ? trackingNumber.replaceAll("\\s+", "").trim() : "";
            this.carrier = carrier != null ? carrier.toLowerCase().trim() : CARRIER_DHL;
            if (CARRIER_AUTO.equals(this.carrier)) {
                this.carrier = detectCarrier(this.trackingNumber);
            }
        }

        public String getCarrierDisplayName() {
            if (CARRIER_HERMES.equals(carrier)) return "Hermes";
            if (CARRIER_DPD.equals(carrier)) return "DPD";
            if (CARRIER_GLS.equals(carrier)) return "GLS";
            if (CARRIER_UPS.equals(carrier)) return "UPS";
            return "DHL Paket";
        }

        public int getCarrierBadgeColor() {
            if (CARRIER_HERMES.equals(carrier)) return 0xFF0091CD; // Hermes Blau
            if (CARRIER_DPD.equals(carrier)) return 0xFFDC2626;   // DPD Rot
            if (CARRIER_GLS.equals(carrier)) return 0xFF2563EB;   // GLS Königsblau
            if (CARRIER_UPS.equals(carrier)) return 0xFF854D0E;   // UPS Goldbraun
            return 0xFFF59E0B;                                    // DHL Gelb/Gold
        }

        public String getTrackingWebUrl() {
            String num = trackingNumber != null ? trackingNumber.trim() : "";
            if (CARRIER_HERMES.equals(carrier)) {
                return "https://www.myhermes.de/empfangen/sendungsverfolgung/sendungsinformationen/#" + num;
            }
            if (CARRIER_DPD.equals(carrier)) {
                return "https://tracking.dpd.de/status/de_DE/parcel/" + num;
            }
            if (CARRIER_GLS.equals(carrier)) {
                return "https://gls-group.eu/DE/de/paketverfolgung?match=" + num;
            }
            if (CARRIER_UPS.equals(carrier)) {
                return "https://www.ups.com/track?loc=de_DE&tracknum=" + num;
            }
            return "https://www.dhl.de/de/privatkunden/pakete-empfangen/verfolgen.html?piececode=" + num;
        }

        public JSONObject toJson() {
            try {
                JSONObject o = new JSONObject();
                o.put("id", id);
                o.put("title", title);
                o.put("trackingNumber", trackingNumber);
                o.put("carrier", carrier);
                o.put("statusText", statusText);
                o.put("statusCode", statusCode);
                o.put("lastUpdated", lastUpdated);
                o.put("destination", destination);
                o.put("deliveryDate", deliveryDate);
                o.put("isDelivered", isDelivered);

                JSONArray arr = new JSONArray();
                if (events != null) {
                    for (ShipmentEvent e : events) {
                        arr.put(e.toJson());
                    }
                }
                o.put("events", arr);
                return o;
            } catch (Exception ignored) {
                return new JSONObject();
            }
        }

        public static Shipment fromJson(JSONObject o) {
            if (o == null) return null;
            Shipment s = new Shipment();
            s.id = o.optString("id", "ship_" + System.currentTimeMillis());
            s.title = o.optString("title", "");
            s.trackingNumber = o.optString("trackingNumber", "");
            s.carrier = o.optString("carrier", CARRIER_DHL);
            s.statusText = o.optString("statusText", "Neu angelegt");
            s.statusCode = o.optInt("statusCode", 0);
            s.lastUpdated = o.optString("lastUpdated", "");
            s.destination = o.optString("destination", "");
            s.deliveryDate = o.optString("deliveryDate", "");
            s.isDelivered = o.optBoolean("isDelivered", false);

            s.events = new ArrayList<>();
            JSONArray arr = o.optJSONArray("events");
            if (arr != null) {
                for (int i = 0; i < arr.length(); i++) {
                    ShipmentEvent e = ShipmentEvent.fromJson(arr.optJSONObject(i));
                    if (e != null) s.events.add(e);
                }
            }
            return s;
        }
    }

    public interface ShipmentCallback {
        void onResult(Shipment shipment, boolean updated);
    }

    public interface BatchCallback {
        void onComplete(List<Shipment> shipments);
    }

    private static ShipmentTracker sInstance;
    private final Context mContext;

    public static synchronized ShipmentTracker getInstance(Context context) {
        if (sInstance == null) {
            sInstance = new ShipmentTracker(context != null ? context.getApplicationContext() : null);
        }
        return sInstance;
    }

    private ShipmentTracker(Context context) {
        this.mContext = context;
    }

    public static String detectCarrier(String num) {
        if (num == null) return CARRIER_DHL;
        String clean = num.replaceAll("\\s+", "").trim();
        if (clean.toUpperCase().startsWith("1Z")) {
            return CARRIER_UPS;
        }
        if (clean.startsWith("0034") && clean.length() >= 18) {
            return CARRIER_DHL;
        }
        if (clean.length() == 14 && clean.startsWith("0") && !clean.startsWith("0034")) {
            return CARRIER_DPD;
        }
        if (clean.length() == 14 && (clean.startsWith("1") || clean.startsWith("2") || clean.startsWith("3"))) {
            return CARRIER_HERMES;
        }
        if (clean.toUpperCase().startsWith("H") && clean.length() >= 11) {
            return CARRIER_HERMES;
        }
        if (clean.length() == 11 || clean.length() == 20) {
            return CARRIER_HERMES;
        }
        if (clean.length() >= 8 && clean.length() <= 12 && clean.matches("^\\d+$")) {
            return CARRIER_DHL;
        }
        return CARRIER_DHL;
    }

    public synchronized List<Shipment> getShipments() {
        if (mContext == null) return new ArrayList<>();
        try {
            SharedPreferences p = mContext.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
            String raw = p.getString(KEY_SHIPMENTS, "[]");
            JSONArray arr = new JSONArray(raw);
            List<Shipment> list = new ArrayList<>();
            for (int i = 0; i < arr.length(); i++) {
                Shipment s = Shipment.fromJson(arr.getJSONObject(i));
                if (s != null && !s.trackingNumber.isEmpty()) {
                    list.add(s);
                }
            }
            return list;
        } catch (Exception e) {
            return new ArrayList<>();
        }
    }

    public synchronized void saveShipments(List<Shipment> list) {
        if (mContext == null || list == null) return;
        try {
            JSONArray arr = new JSONArray();
            for (Shipment s : list) {
                arr.put(s.toJson());
            }
            mContext.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
                    .edit().putString(KEY_SHIPMENTS, arr.toString()).apply();
        } catch (Exception ignored) {}
    }

    public synchronized void addShipment(Shipment s) {
        if (s == null || s.trackingNumber.isEmpty()) return;
        List<Shipment> list = getShipments();
        for (int i = 0; i < list.size(); i++) {
            if (list.get(i).trackingNumber.equalsIgnoreCase(s.trackingNumber)) {
                list.set(i, s);
                saveShipments(list);
                return;
            }
        }
        list.add(0, s);
        saveShipments(list);
    }

    public synchronized void updateShipment(Shipment s) {
        if (s == null) return;
        List<Shipment> list = getShipments();
        for (int i = 0; i < list.size(); i++) {
            if (list.get(i).id.equals(s.id) || list.get(i).trackingNumber.equalsIgnoreCase(s.trackingNumber)) {
                list.set(i, s);
                saveShipments(list);
                return;
            }
        }
        list.add(0, s);
        saveShipments(list);
    }

    public synchronized void deleteShipment(String idOrNumber) {
        if (idOrNumber == null) return;
        List<Shipment> list = getShipments();
        List<Shipment> keep = new ArrayList<>();
        for (Shipment s : list) {
            if (!s.id.equals(idOrNumber) && !s.trackingNumber.equalsIgnoreCase(idOrNumber)) {
                keep.add(s);
            }
        }
        saveShipments(keep);
    }

    public void fetchStatusAsync(final Shipment shipment, final ShipmentCallback callback) {
        if (shipment == null) return;
        new Thread(new Runnable() {
            @Override
            public void run() {
                boolean success = false;
                try {
                    if (CARRIER_DHL.equalsIgnoreCase(shipment.carrier)) {
                        success = fetchDhlStatus(shipment);
                    }
                    shipment.lastUpdated = formatTimestamp(System.currentTimeMillis());
                    updateShipment(shipment);
                } catch (Exception e) {
                    Log.w(TAG, "Fehler beim Abruf von " + shipment.trackingNumber + ": " + e.getMessage());
                }
                if (callback != null) {
                    callback.onResult(shipment, success);
                }
            }
        }).start();
    }

    public void refreshAllAsync(final BatchCallback callback) {
        new Thread(new Runnable() {
            @Override
            public void run() {
                List<Shipment> list = getShipments();
                for (Shipment s : list) {
                    if (s.isDelivered) continue; // Bereits zugestellt
                    try {
                        if (CARRIER_DHL.equalsIgnoreCase(s.carrier)) {
                            fetchDhlStatus(s);
                        }
                        s.lastUpdated = formatTimestamp(System.currentTimeMillis());
                    } catch (Exception ignored) {}
                }
                saveShipments(list);
                if (callback != null) {
                    callback.onComplete(list);
                }
            }
        }).start();
    }

    private static boolean fetchDhlStatus(Shipment s) {
        try {
            String urlStr = "https://www.dhl.de/int-verfolgen/data/search?piececode=" + URLEncoder.encode(s.trackingNumber, "UTF-8");
            URL u = new URL(urlStr);
            HttpURLConnection conn = (HttpURLConnection) u.openConnection();
            conn.setRequestMethod("GET");
            conn.setConnectTimeout(8000);
            conn.setReadTimeout(8000);
            conn.setRequestProperty("User-Agent", "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36");
            conn.setRequestProperty("Accept", "application/json, text/plain, */*");
            conn.connect();

            int code = conn.getResponseCode();
            if (code != 200) {
                conn.disconnect();
                return false;
            }

            BufferedReader reader = new BufferedReader(new InputStreamReader(conn.getInputStream(), "UTF-8"));
            StringBuilder sb = new StringBuilder();
            String line;
            while ((line = reader.readLine()) != null) {
                sb.append(line);
            }
            reader.close();
            conn.disconnect();

            JSONObject root = new JSONObject(sb.toString());
            JSONArray sendungen = root.optJSONArray("sendungen");
            if (sendungen == null || sendungen.length() == 0) return false;

            JSONObject sendung = sendungen.getJSONObject(0);
            JSONObject details = sendung.optJSONObject("sendungsdetails");
            if (details == null) return false;

            boolean istZugestellt = details.optBoolean("istZugestellt", false);
            s.isDelivered = istZugestellt;

            JSONObject verlauf = details.optJSONObject("sendungsverlauf");
            if (verlauf != null) {
                int fortschritt = verlauf.optInt("fortschritt", 0);
                // fortschritt 0: Ankündigung, 1-3: Transport, 4: In Zustellung, 5: Zugestellt
                if (istZugestellt || fortschritt >= 5) {
                    s.statusCode = 3; // Zugestellt
                } else if (fortschritt == 4) {
                    s.statusCode = 2; // In Zustellung
                } else if (fortschritt >= 1) {
                    s.statusCode = 1; // Unterwegs
                } else {
                    s.statusCode = 0; // Angekündigt
                }

                String kurzStatus = verlauf.optString("kurzStatus", "");
                if (!kurzStatus.isEmpty()) {
                    s.statusText = kurzStatus;
                }

                JSONArray eventsArr = verlauf.optJSONArray("events");
                if (eventsArr != null && eventsArr.length() > 0) {
                    s.events.clear();
                    for (int i = 0; i < eventsArr.length(); i++) {
                        JSONObject evObj = eventsArr.getJSONObject(i);
                        String datum = evObj.optString("datum", "");
                        String zeit = evObj.optString("uhrzeit", "");
                        String st = evObj.optString("status", "");
                        String ort = evObj.optString("ort", "");
                        s.events.add(new ShipmentEvent(datum, zeit, st, ort));
                    }
                    if (s.events.size() > 0 && s.statusText.isEmpty()) {
                        s.statusText = s.events.get(0).status;
                    }
                }
            }

            JSONObject zTermin = details.optJSONObject("zustelltermin");
            if (zTermin != null) {
                String dTag = zTermin.optString("tag", "");
                String dDatum = zTermin.optString("datum", "");
                String dZeit = zTermin.optString("zeitfenster", "");
                if (!dDatum.isEmpty()) {
                    s.deliveryDate = (dTag.isEmpty() ? "" : dTag + ", ") + dDatum + (dZeit.isEmpty() ? "" : " (" + dZeit + ")");
                }
            }

            return true;
        } catch (Exception e) {
            Log.w(TAG, "DHL Parse Error: " + e.getMessage());
            return false;
        }
    }

    private static String formatTimestamp(long time) {
        try {
            SimpleDateFormat sdf = new SimpleDateFormat("dd.MM. HH:mm 'Uhr'", Locale.GERMAN);
            return sdf.format(new Date(time));
        } catch (Exception e) {
            return "";
        }
    }
}
