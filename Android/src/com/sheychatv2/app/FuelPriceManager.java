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
import java.util.ArrayList;
import java.util.Collections;
import java.util.Comparator;
import java.util.List;
import java.util.regex.Matcher;
import java.util.regex.Pattern;

public class FuelPriceManager {
    private static final String TAG = "ZeroFyleFuel";
    private static final String PREFS_NAME = "SheychatPrefs";
    private static final String KEY_FUEL_CACHE = "sheychat_fuel_cache";
    private static final String KEY_LAST_CITY = "sheychat_fuel_last_city";
    private static final String KEY_LAST_SORT = "sheychat_fuel_last_sort";
    private static final String KEY_LAST_TYPE = "sheychat_fuel_last_type";

    // Spritsorten nach MTS-K ID auf clever-tanken
    public static final String TYPE_E10 = "5";     // Super E10
    public static final String TYPE_E5 = "7";      // Super E5 (95)
    public static final String TYPE_DIESEL = "3";  // Diesel

    public static class FuelStation {
        public String name = "";
        public String brand = "";
        public String price = "";
        public double priceValue = 0.0;
        public String distance = "";
        public String street = "";
        public String city = "";
        public String fuelType = "";
        public boolean isOpen = true;

        public FuelStation() {}

        public FuelStation(String name, String brand, String price, double priceValue, String distance, String street, String city, String fuelType) {
            this.name = name;
            this.brand = brand;
            this.price = price;
            this.priceValue = priceValue;
            this.distance = distance;
            this.street = street;
            this.city = city;
            this.fuelType = fuelType;
        }

        public String getFullAddress() {
            String s = street != null ? street.trim() : "";
            String c = city != null ? city.trim() : "";
            if (!s.isEmpty() && !c.isEmpty()) return s + ", " + c;
            return !s.isEmpty() ? s : c;
        }

        public JSONObject toJson() {
            try {
                JSONObject o = new JSONObject();
                o.put("name", name);
                o.put("brand", brand);
                o.put("price", price);
                o.put("priceValue", priceValue);
                o.put("distance", distance);
                o.put("street", street);
                o.put("city", city);
                o.put("fuelType", fuelType);
                o.put("isOpen", isOpen);
                return o;
            } catch (Exception ignored) {
                return new JSONObject();
            }
        }

        public static FuelStation fromJson(JSONObject o) {
            if (o == null) return null;
            FuelStation s = new FuelStation();
            s.name = o.optString("name", "");
            s.brand = o.optString("brand", "");
            s.price = o.optString("price", "");
            s.priceValue = o.optDouble("priceValue", 0.0);
            s.distance = o.optString("distance", "");
            s.street = o.optString("street", "");
            s.city = o.optString("city", "");
            s.fuelType = o.optString("fuelType", "");
            s.isOpen = o.optBoolean("isOpen", true);
            return s;
        }
    }

    public interface FuelCallback {
        void onSuccess(List<FuelStation> stations, String searchTarget);
        void onError(String error);
    }

    private static FuelPriceManager sInstance;
    private final Context mContext;

    public static synchronized FuelPriceManager getInstance(Context context) {
        if (sInstance == null) {
            sInstance = new FuelPriceManager(context != null ? context.getApplicationContext() : null);
        }
        return sInstance;
    }

    private FuelPriceManager(Context context) {
        this.mContext = context;
    }

    public String getLastCity() {
        if (mContext == null) return "Berlin";
        return mContext.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
                .getString(KEY_LAST_CITY, "Berlin");
    }

    public void setLastCity(String city) {
        if (mContext == null || city == null) return;
        mContext.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
                .edit().putString(KEY_LAST_CITY, city.trim()).apply();
    }

    public String getLastFuelType() {
        if (mContext == null) return TYPE_E5;
        return mContext.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
                .getString(KEY_LAST_TYPE, TYPE_E5);
    }

    public void setLastFuelType(String type) {
        if (mContext == null || type == null) return;
        mContext.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
                .edit().putString(KEY_LAST_TYPE, type).apply();
    }

    public List<FuelStation> getCachedStations() {
        if (mContext == null) return new ArrayList<>();
        try {
            String raw = mContext.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
                    .getString(KEY_FUEL_CACHE, "[]");
            JSONArray arr = new JSONArray(raw);
            List<FuelStation> list = new ArrayList<>();
            for (int i = 0; i < arr.length(); i++) {
                FuelStation s = FuelStation.fromJson(arr.getJSONObject(i));
                if (s != null && !s.name.isEmpty()) list.add(s);
            }
            return list;
        } catch (Exception e) {
            return new ArrayList<>();
        }
    }

    public void saveCachedStations(List<FuelStation> stations) {
        if (mContext == null || stations == null) return;
        try {
            JSONArray arr = new JSONArray();
            int max = Math.min(stations.size(), 60);
            for (int i = 0; i < max; i++) {
                arr.put(stations.get(i).toJson());
            }
            mContext.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
                    .edit().putString(KEY_FUEL_CACHE, arr.toString()).apply();
        } catch (Exception ignored) {}
    }

    public void fetchPricesAsync(final String cityOrPlz, final Double lat, final Double lon, final String fuelTypeId, final int radiusKm, final String sortBy, final FuelCallback callback) {
        new Thread(new Runnable() {
            @Override
            public void run() {
                try {
                    String sort = (sortBy != null && sortBy.equals("km")) ? "km" : "p";
                    String spritsorte = (fuelTypeId != null && !fuelTypeId.isEmpty()) ? fuelTypeId : TYPE_E5;
                    int radius = radiusKm > 0 ? radiusKm : 5;

                    StringBuilder urlBuilder = new StringBuilder("https://www.clever-tanken.de/tankstelle_liste?");
                    urlBuilder.append("spritsorte=").append(spritsorte);
                    urlBuilder.append("&r=").append(radius);
                    urlBuilder.append("&sort=").append(sort);

                    String searchLabel = "";
                    if (cityOrPlz != null && !cityOrPlz.trim().isEmpty()) {
                        String cleanCity = cityOrPlz.trim();
                        urlBuilder.append("&ort=").append(URLEncoder.encode(cleanCity, "UTF-8"));
                        searchLabel = cleanCity;
                        setLastCity(cleanCity);
                    } else if (lat != null && lon != null) {
                        urlBuilder.append("&lat=").append(lat).append("&lon=").append(lon);
                        searchLabel = "GPS-Standort";
                    } else {
                        String defCity = getLastCity();
                        urlBuilder.append("&ort=").append(URLEncoder.encode(defCity, "UTF-8"));
                        searchLabel = defCity;
                    }
                    setLastFuelType(spritsorte);

                    URL url = new URL(urlBuilder.toString());
                    HttpURLConnection conn = (HttpURLConnection) url.openConnection();
                    conn.setRequestMethod("GET");
                    conn.setConnectTimeout(10000);
                    conn.setReadTimeout(10000);
                    conn.setRequestProperty("User-Agent", "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36");
                    conn.setRequestProperty("Accept", "text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8");
                    conn.connect();

                    int code = conn.getResponseCode();
                    if (code != 200) {
                        conn.disconnect();
                        throw new Exception("HTTP " + code);
                    }

                    BufferedReader reader = new BufferedReader(new InputStreamReader(conn.getInputStream(), "UTF-8"));
                    StringBuilder html = new StringBuilder();
                    String line;
                    while ((line = reader.readLine()) != null) {
                        html.append(line).append("\n");
                    }
                    reader.close();
                    conn.disconnect();

                    List<FuelStation> list = parseStationsFromHtml(html.toString(), spritsorte);
                    if (!list.isEmpty()) {
                        saveCachedStations(list);
                    } else {
                        list.addAll(getCachedStations());
                    }

                    if (callback != null) {
                        callback.onSuccess(list, searchLabel);
                    }
                } catch (Exception e) {
                    Log.w(TAG, "Fehler beim Abruf von Spritpreisen: " + e.getMessage());
                    if (callback != null) {
                        callback.onError(e.getMessage());
                    }
                }
            }
        }).start();
    }

    private static List<FuelStation> parseStationsFromHtml(String html, String fuelTypeId) {
        List<FuelStation> list = new ArrayList<>();
        if (html == null || html.isEmpty()) return list;

        String fuelName;
        if (TYPE_DIESEL.equals(fuelTypeId)) fuelName = "Diesel";
        else if (TYPE_E10.equals(fuelTypeId)) fuelName = "Super E10";
        else fuelName = "Super E5";

        Pattern p = Pattern.compile("(?s)<div class=\"price-text price.*?>(.*?)</div>.*?<span class=\"fuel-station-location-name\">(.*?)</span>.*?<span>(\\d+[\\.,]\\d+\\s*km)</span>.*?<div class=\"fuel-station-location-street\">(.*?)</div>.*?<div class=\"fuel-station-location-city\">(.*?)</div>");
        Matcher m = p.matcher(html);

        while (m.find()) {
            String priceRaw = m.group(1).replaceAll("<[^>]*>", "").replaceAll("\\s+", "").trim();
            String name = cleanText(m.group(2));
            String dist = cleanText(m.group(3));
            String street = cleanText(m.group(4));
            String city = cleanText(m.group(5));

            if (priceRaw.isEmpty() || name.isEmpty()) continue;

            double pVal = 0.0;
            try {
                String numClean = priceRaw.replace(",", ".").replace("€", "");
                pVal = Double.parseDouble(numClean);
            } catch (Exception ignored) {}

            String formattedPrice = priceRaw;
            if (!formattedPrice.endsWith("€") && !formattedPrice.endsWith("€/l")) {
                formattedPrice += " €";
            }

            FuelStation s = new FuelStation(name, name, formattedPrice, pVal, dist, street, city, fuelName);
            list.add(s);
        }

        return list;
    }

    private static String cleanText(String raw) {
        if (raw == null) return "";
        return raw.replaceAll("<[^>]*>", "").replaceAll("\\s+", " ").trim();
    }
}
