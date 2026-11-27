package com.sheychatv2.app;

import android.content.Context;
import android.content.SharedPreferences;
import android.text.Html;
import android.util.Log;

import org.json.JSONArray;
import org.json.JSONObject;
import org.xmlpull.v1.XmlPullParser;
import org.xmlpull.v1.XmlPullParserFactory;

import java.io.InputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.text.SimpleDateFormat;
import java.util.ArrayList;
import java.util.Collections;
import java.util.Comparator;
import java.util.Date;
import java.util.HashSet;
import java.util.List;
import java.util.Locale;
import java.util.Set;
import java.util.regex.Matcher;
import java.util.regex.Pattern;

public class RssFeedManager {
    private static final String TAG = "ZeroFyleRss";
    private static final String PREFS_NAME = "SheychatPrefs";
    private static final String KEY_FEEDS = "sheychat_rss_feeds";
    private static final String KEY_CACHE = "sheychat_rss_cache";
    private static final String KEY_BOOKMARKS = "sheychat_rss_bookmarks";

    private static RssFeedManager sInstance;
    private final Context mContext;

    public static synchronized RssFeedManager getInstance(Context context) {
        if (sInstance == null) {
            sInstance = new RssFeedManager(context != null ? context.getApplicationContext() : null);
        }
        return sInstance;
    }

    private RssFeedManager(Context context) {
        this.mContext = context;
    }

    public List<RssFeed> getFeeds() {
        return getFeeds(mContext);
    }

    public void addFeed(RssFeed feed) {
        addFeed(mContext, feed);
    }

    public void removeFeed(String feedId) {
        removeFeed(mContext, feedId);
    }

    public void toggleFeed(String feedId, boolean enabled) {
        toggleFeed(mContext, feedId, enabled);
    }

    public List<RssArticle> getCachedArticles() {
        return getCachedArticles(mContext);
    }

    public boolean toggleBookmark(String articleId) {
        return toggleBookmark(mContext, articleId);
    }

    public boolean isBookmarked(String articleId) {
        return isBookmarked(mContext, articleId);
    }

    public void fetchAllFeedsAsync(RssCallback callback) {
        fetchAllFeedsAsync(mContext, callback);
    }

    public static class RssFeed {
        public String id;
        public String title;
        public String name;
        public String url;
        public String category;
        public int color;
        public boolean enabled;
        public boolean isCustom;

        public RssFeed(String id, String title, String url, String category, int color, boolean enabled) {
            this.id = id;
            this.title = title;
            this.name = title;
            this.url = url;
            this.category = category;
            this.color = color;
            this.enabled = enabled;
            this.isCustom = (id != null && id.startsWith("custom_"));
        }

        public RssFeed(String id, String title, String url, String category, boolean isCustom, boolean enabled) {
            this(id, title, url, category, 0xFF0284C7, enabled);
            this.isCustom = isCustom;
        }

        public JSONObject toJson() {
            try {
                JSONObject o = new JSONObject();
                o.put("id", id);
                o.put("title", title);
                o.put("url", url);
                o.put("category", category);
                o.put("color", color);
                o.put("enabled", enabled);
                o.put("isCustom", isCustom);
                return o;
            } catch (Exception ignored) {
                return new JSONObject();
            }
        }

        public static RssFeed fromJson(JSONObject o) {
            if (o == null) return null;
            RssFeed f = new RssFeed(
                    o.optString("id", "feed"),
                    o.optString("title", "Feed"),
                    o.optString("url", ""),
                    o.optString("category", "News"),
                    o.optInt("color", 0xFF0284C7),
                    o.optBoolean("enabled", true)
            );
            if (o.has("isCustom")) {
                f.isCustom = o.optBoolean("isCustom", false);
            }
            return f;
        }
    }

    public static class RssArticle {
        public String id = "";
        public String title = "";
        public String link = "";
        public String description = "";
        public String content = "";
        public String pubDate = "";
        public long timestamp = 0L;
        public String feedId = "";
        public String feedTitle = "";
        public String feedName = "";
        public int feedColor = 0xFF0284C7;
        public String imageUrl = "";

        public RssArticle() {}

        public JSONObject toJson() {
            try {
                JSONObject o = new JSONObject();
                o.put("id", id);
                o.put("title", title);
                o.put("link", link);
                o.put("description", description);
                o.put("content", content);
                o.put("pubDate", pubDate);
                o.put("timestamp", timestamp);
                o.put("feedId", feedId);
                o.put("feedTitle", feedTitle);
                o.put("feedName", feedTitle);
                o.put("feedColor", feedColor);
                o.put("imageUrl", imageUrl);
                return o;
            } catch (Exception ignored) {
                return new JSONObject();
            }
        }

        public static RssArticle fromJson(JSONObject o) {
            if (o == null) return null;
            RssArticle a = new RssArticle();
            a.id = o.optString("id", "");
            a.title = o.optString("title", "");
            a.link = o.optString("link", "");
            a.description = o.optString("description", "");
            a.content = o.optString("content", "");
            a.pubDate = o.optString("pubDate", "");
            a.timestamp = o.optLong("timestamp", 0);
            a.feedId = o.optString("feedId", "");
            a.feedTitle = o.optString("feedTitle", "");
            a.feedName = a.feedTitle;
            a.feedColor = o.optInt("feedColor", 0xFF0284C7);
            a.imageUrl = o.optString("imageUrl", "");
            return a;
        }
    }

    public interface RssCallback {
        void onSuccess(List<RssArticle> articles);
        void onError(String message);
    }

    public static List<RssFeed> getDefaultFeeds() {
        List<RssFeed> list = new ArrayList<>();
        list.add(new RssFeed("tagesschau", "Tagesschau", "https://www.tagesschau.de/infoservices/alle-meldungen-100~rss2.xml", "Nachrichten", 0xFF0284C7, true));
        list.add(new RssFeed("heise", "Heise Online", "https://www.heise.de/rss/heise-atom.xml", "IT & Tech", 0xFFF97316, true));
        list.add(new RssFeed("spiegel", "Spiegel", "https://www.spiegel.de/schlagzeilen/index.rss", "Nachrichten", 0xFFEF4444, true));
        list.add(new RssFeed("golem", "Golem.de", "https://rss.golem.de/rss.php?feed=RSS2.0", "Technologie", 0xFF10B981, true));
        list.add(new RssFeed("t3n", "t3n", "https://t3n.de/rss.xml", "Digital", 0xFF8B5CF6, true));
        list.add(new RssFeed("ntv", "n-tv", "https://www.n-tv.de/rss", "Eilmeldungen", 0xFFDC2626, false));
        list.add(new RssFeed("netzpolitik", "Netzpolitik.org", "https://netzpolitik.org/feed/", "Datenschutz", 0xFFEAB308, true));
        return list;
    }

    public static List<RssFeed> getFeeds(Context context) {
        if (context == null) return getDefaultFeeds();
        SharedPreferences prefs = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
        String raw = prefs.getString(KEY_FEEDS, null);
        if (raw == null) {
            List<RssFeed> def = getDefaultFeeds();
            saveFeeds(context, def);
            return def;
        }
        try {
            JSONArray arr = new JSONArray(raw);
            List<RssFeed> list = new ArrayList<>();
            for (int i = 0; i < arr.length(); i++) {
                RssFeed f = RssFeed.fromJson(arr.getJSONObject(i));
                if (f != null && !f.url.isEmpty()) list.add(f);
            }
            if (list.isEmpty()) {
                list = getDefaultFeeds();
                saveFeeds(context, list);
                return list;
            }
            // Auto-migrate old Tagesschau feed URL if present in existing preferences
            boolean migrated = false;
            for (RssFeed f : list) {
                if ("tagesschau".equals(f.id) && f.url != null && f.url.contains("xml/rss2")) {
                    f.url = "https://www.tagesschau.de/infoservices/alle-meldungen-100~rss2.xml";
                    migrated = true;
                }
            }
            if (migrated) {
                saveFeeds(context, list);
            }
            return list;
        } catch (Exception e) {
            return getDefaultFeeds();
        }
    }

    public static void saveFeeds(Context context, List<RssFeed> feeds) {
        if (context == null || feeds == null) return;
        try {
            JSONArray arr = new JSONArray();
            for (RssFeed f : feeds) {
                arr.put(f.toJson());
            }
            context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
                    .edit().putString(KEY_FEEDS, arr.toString()).apply();
        } catch (Exception ignored) {}
    }

    public static void addFeed(Context context, RssFeed feed) {
        if (context == null || feed == null) return;
        List<RssFeed> list = getFeeds(context);
        for (int i = 0; i < list.size(); i++) {
            if (list.get(i).id.equalsIgnoreCase(feed.id) || list.get(i).url.equalsIgnoreCase(feed.url)) {
                list.set(i, feed);
                saveFeeds(context, list);
                return;
            }
        }
        list.add(feed);
        saveFeeds(context, list);
    }

    public static void removeFeed(Context context, String feedId) {
        if (context == null || feedId == null) return;
        List<RssFeed> list = getFeeds(context);
        for (int i = list.size() - 1; i >= 0; i--) {
            if (list.get(i).id.equalsIgnoreCase(feedId)) {
                list.remove(i);
            }
        }
        saveFeeds(context, list);
    }

    public static void toggleFeed(Context context, String feedId, boolean enabled) {
        if (context == null || feedId == null) return;
        List<RssFeed> list = getFeeds(context);
        for (RssFeed f : list) {
            if (f.id.equalsIgnoreCase(feedId)) {
                f.enabled = enabled;
                break;
            }
        }
        saveFeeds(context, list);
    }

    public static List<RssArticle> getCachedArticles(Context context) {
        if (context == null) return new ArrayList<>();
        try {
            SharedPreferences prefs = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
            String raw = prefs.getString(KEY_CACHE, "[]");
            JSONArray arr = new JSONArray(raw);
            List<RssArticle> list = new ArrayList<>();
            for (int i = 0; i < arr.length(); i++) {
                RssArticle a = RssArticle.fromJson(arr.getJSONObject(i));
                if (a != null) list.add(a);
            }
            return list;
        } catch (Exception e) {
            return new ArrayList<>();
        }
    }

    public static void saveCachedArticles(Context context, List<RssArticle> articles) {
        if (context == null || articles == null) return;
        try {
            JSONArray arr = new JSONArray();
            int max = Math.min(articles.size(), 120);
            for (int i = 0; i < max; i++) {
                arr.put(articles.get(i).toJson());
            }
            context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
                    .edit().putString(KEY_CACHE, arr.toString()).apply();
        } catch (Exception ignored) {}
    }

    public static boolean toggleBookmark(Context context, String articleId) {
        if (context == null || articleId == null) return false;
        SharedPreferences prefs = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
        Set<String> set = new HashSet<>(prefs.getStringSet(KEY_BOOKMARKS, new HashSet<String>()));
        boolean isNowBookmarked;
        if (set.contains(articleId)) {
            set.remove(articleId);
            isNowBookmarked = false;
        } else {
            set.add(articleId);
            isNowBookmarked = true;
        }
        prefs.edit().putStringSet(KEY_BOOKMARKS, set).apply();
        return isNowBookmarked;
    }

    public static boolean isBookmarked(Context context, String articleId) {
        if (context == null || articleId == null) return false;
        SharedPreferences prefs = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
        Set<String> set = prefs.getStringSet(KEY_BOOKMARKS, Collections.<String>emptySet());
        return set.contains(articleId);
    }

    public static void fetchAllFeedsAsync(final Context context, final RssCallback callback) {
        new Thread(new Runnable() {
            @Override
            public void run() {
                try {
                    List<RssFeed> feeds = getFeeds(context);
                    final List<RssArticle> allArticles = new ArrayList<>();
                    Set<String> seenLinks = new HashSet<>();

                    for (RssFeed feed : feeds) {
                        if (!feed.enabled || feed.url == null || feed.url.isEmpty()) continue;
                        try {
                            List<RssArticle> items = parseFeed(feed);
                            int added = 0;
                            for (RssArticle it : items) {
                                String linkKey = it.link != null && !it.link.isEmpty() ? it.link : it.title;
                                if (!seenLinks.contains(linkKey)) {
                                    seenLinks.add(linkKey);
                                    allArticles.add(it);
                                    added++;
                                }
                            }
                            Log.d(TAG, "Feed '" + feed.title + "' geladen: " + added + " Artikel");
                        } catch (Exception e) {
                            Log.w(TAG, "Fehler beim Laden von Feed: " + feed.title + " (" + e.getMessage() + ")");
                        }
                    }

                    // Sortieren nach Zeitstempel (neueste zuerst)
                    Collections.sort(allArticles, new Comparator<RssArticle>() {
                        @Override
                        public int compare(RssArticle a1, RssArticle a2) {
                            return Long.compare(a2.timestamp, a1.timestamp);
                        }
                    });

                    if (!allArticles.isEmpty()) {
                        saveCachedArticles(context, allArticles);
                    } else {
                        // Fallback auf vorherigen Cache falls temporär keine Verbindung
                        allArticles.addAll(getCachedArticles(context));
                    }

                    if (callback != null) {
                        callback.onSuccess(allArticles);
                    }
                } catch (final Exception e) {
                    if (callback != null) {
                        callback.onError(e.getMessage());
                    }
                }
            }
        }).start();
    }

    private static InputStream openStreamWithRedirects(String initialUrl) throws Exception {
        String currentUrl = initialUrl;
        int redirects = 0;
        while (redirects < 6) {
            URL u = new URL(currentUrl);
            HttpURLConnection conn = (HttpURLConnection) u.openConnection();
            conn.setRequestMethod("GET");
            conn.setConnectTimeout(10000);
            conn.setReadTimeout(10000);
            conn.setRequestProperty("User-Agent", "Mozilla/5.0 (Linux; Android 14; Mobile; ZeroFyle/2.9 RSS Reader) AppleWebKit/537.36");
            conn.setRequestProperty("Accept", "application/rss+xml, application/atom+xml, application/xml, text/xml, */*");
            conn.setInstanceFollowRedirects(false);
            conn.connect();

            int code = conn.getResponseCode();
            if (code == 200) {
                return conn.getInputStream();
            } else if (code == 301 || code == 302 || code == 303 || code == 307 || code == 308) {
                String loc = conn.getHeaderField("Location");
                conn.disconnect();
                if (loc == null || loc.trim().isEmpty()) {
                    throw new Exception("HTTP " + code + " Weiterleitung ohne Ziel-URL");
                }
                loc = loc.trim();
                if (loc.startsWith("/")) {
                    currentUrl = u.getProtocol() + "://" + u.getHost() + (u.getPort() > 0 ? ":" + u.getPort() : "") + loc;
                } else if (!loc.startsWith("http://") && !loc.startsWith("https://")) {
                    currentUrl = u.getProtocol() + "://" + u.getHost() + "/" + loc;
                } else {
                    currentUrl = loc;
                }
                redirects++;
            } else {
                conn.disconnect();
                throw new Exception("HTTP " + code);
            }
        }
        throw new Exception("Zu viele Weiterleitungen für URL: " + initialUrl);
    }

    private static List<RssArticle> parseFeed(RssFeed feed) throws Exception {
        List<RssArticle> list = new ArrayList<>();
        InputStream is = openStreamWithRedirects(feed.url);

        XmlPullParserFactory factory = XmlPullParserFactory.newInstance();
        factory.setNamespaceAware(false);
        XmlPullParser parser = factory.newPullParser();
        parser.setInput(is, "UTF-8");

        int eventType = parser.getEventType();
        boolean insideItem = false;
        RssArticle currentArticle = null;
        String currentTag = "";
        StringBuilder textBuf = new StringBuilder();

        while (eventType != XmlPullParser.END_DOCUMENT) {
            if (eventType == XmlPullParser.START_TAG) {
                currentTag = parser.getName() != null ? parser.getName().toLowerCase(Locale.ROOT) : "";
                textBuf.setLength(0);

                if (currentTag.equals("item") || currentTag.equals("entry")) {
                    insideItem = true;
                    currentArticle = new RssArticle();
                    currentArticle.feedId = feed.id != null ? feed.id : "feed";
                    currentArticle.feedTitle = feed.title != null ? feed.title : "News";
                    currentArticle.feedName = currentArticle.feedTitle;
                    currentArticle.feedColor = feed.color;
                    currentArticle.timestamp = System.currentTimeMillis();
                } else if (insideItem && currentArticle != null) {
                    if (currentTag.equals("enclosure")) {
                        String encType = parser.getAttributeValue(null, "type");
                        String encUrl = parser.getAttributeValue(null, "url");
                        if (encUrl != null && (encType == null || encType.startsWith("image/"))) {
                            currentArticle.imageUrl = encUrl;
                        }
                    } else if (currentTag.equals("media:thumbnail") || currentTag.equals("thumbnail")) {
                        String tUrl = parser.getAttributeValue(null, "url");
                        if (tUrl != null && !tUrl.trim().isEmpty() && currentArticle.imageUrl.isEmpty()) {
                            currentArticle.imageUrl = tUrl.trim();
                        }
                    } else if (currentTag.equals("link")) {
                        String href = parser.getAttributeValue(null, "href");
                        if (href != null && !href.trim().isEmpty() && currentArticle.link.isEmpty()) {
                            currentArticle.link = href.trim();
                        }
                    }
                }
            } else if (eventType == XmlPullParser.TEXT || eventType == XmlPullParser.CDSECT) {
                if (insideItem && currentArticle != null) {
                    String t = parser.getText();
                    if (t != null) {
                        textBuf.append(t);
                    }
                }
            } else if (eventType == XmlPullParser.END_TAG) {
                String endTag = parser.getName() != null ? parser.getName().toLowerCase(Locale.ROOT) : "";
                if (insideItem && currentArticle != null) {
                    String val = textBuf.toString().trim();

                    if (endTag.equals("title")) {
                        if (currentArticle.title.isEmpty() && !val.isEmpty()) {
                            currentArticle.title = cleanHtml(val);
                        }
                    } else if (endTag.equals("link")) {
                        if (currentArticle.link.isEmpty() && !val.isEmpty()) {
                            currentArticle.link = val;
                        }
                    } else if (endTag.equals("description") || endTag.equals("summary") || endTag.equals("media:description")) {
                        if (currentArticle.description.isEmpty() && !val.isEmpty()) {
                            currentArticle.description = cleanHtml(val);
                            if (currentArticle.imageUrl.isEmpty()) {
                                currentArticle.imageUrl = extractFirstImgSrc(val);
                            }
                        }
                    } else if (endTag.equals("content") || endTag.equals("encoded")) {
                        if (currentArticle.content.isEmpty() && !val.isEmpty()) {
                            currentArticle.content = cleanHtml(val);
                            if (currentArticle.imageUrl.isEmpty()) {
                                currentArticle.imageUrl = extractFirstImgSrc(val);
                            }
                        }
                    } else if (endTag.equals("pubdate") || endTag.equals("published") || endTag.equals("updated")) {
                        if (currentArticle.pubDate.isEmpty() && !val.isEmpty()) {
                            currentArticle.pubDate = val;
                            currentArticle.timestamp = parseDateToTimestamp(val);
                        }
                    } else if (endTag.equals("item") || endTag.equals("entry")) {
                        if (!currentArticle.title.isEmpty()) {
                            currentArticle.id = feed.id + "_" + Math.abs(currentArticle.link.hashCode() != 0 ? currentArticle.link.hashCode() : currentArticle.title.hashCode());
                            if (currentArticle.description.isEmpty() && !currentArticle.content.isEmpty()) {
                                currentArticle.description = currentArticle.content;
                            }
                            if (currentArticle.description.length() > 220) {
                                currentArticle.description = currentArticle.description.substring(0, 218) + "...";
                            }
                            list.add(currentArticle);
                        }
                        insideItem = false;
                        currentArticle = null;
                    }
                }
                currentTag = "";
                textBuf.setLength(0);
            }
            eventType = parser.next();
        }

        try { is.close(); } catch (Exception ignored) {}
        return list;
    }

    private static String cleanHtml(String raw) {
        if (raw == null) return "";
        try {
            String stripped = raw.replaceAll("(?s)<!\\[CDATA\\[(.*?)\\]\\]>", "$1");
            stripped = stripped.replaceAll("<[^>]*>", " ");
            stripped = Html.fromHtml(stripped).toString();
            return stripped.replaceAll("\\s+", " ").trim();
        } catch (Exception e) {
            return raw.replaceAll("<[^>]*>", " ").replaceAll("\\s+", " ").trim();
        }
    }

    private static String extractFirstImgSrc(String html) {
        if (html == null) return "";
        try {
            Pattern pattern = Pattern.compile("<img[^>]+src=[\"']([^\"']+)[\"']", Pattern.CASE_INSENSITIVE);
            Matcher matcher = pattern.matcher(html);
            if (matcher.find()) {
                return matcher.group(1);
            }
        } catch (Exception ignored) {}
        return "";
    }

    private static long parseDateToTimestamp(String dateStr) {
        if (dateStr == null || dateStr.isEmpty()) return System.currentTimeMillis();
        String[] patterns = new String[]{
                "EEE, dd MMM yyyy HH:mm:ss Z",
                "EEE, dd MMM yyyy HH:mm:ss zzz",
                "yyyy-MM-dd'T'HH:mm:ss'Z'",
                "yyyy-MM-dd'T'HH:mm:ssZ",
                "yyyy-MM-dd'T'HH:mm:ss.SSS'Z'",
                "yyyy-MM-dd HH:mm:ss"
        };
        for (String p : patterns) {
            try {
                SimpleDateFormat sdf = new SimpleDateFormat(p, Locale.ENGLISH);
                Date d = sdf.parse(dateStr);
                if (d != null) return d.getTime();
            } catch (Exception ignored) {}
        }
        return System.currentTimeMillis();
    }

    public static String formatFriendlyTime(String dateStr) {
        if (dateStr == null || dateStr.trim().isEmpty()) return "";
        return formatFriendlyTime(parseDateToTimestamp(dateStr));
    }

    public static String formatFriendlyTime(long timestamp) {
        if (timestamp <= 0) return "";
        long now = System.currentTimeMillis();
        long diff = now - timestamp;
        if (diff < 60000) return "Gerade eben";
        if (diff < 3600000) return "Vor " + (diff / 60000) + " Min";
        if (diff < 86400000) return "Vor " + (diff / 3600000) + " Std";
        SimpleDateFormat sdf = new SimpleDateFormat("dd.MM. HH:mm", Locale.GERMANY);
        return sdf.format(new Date(timestamp));
    }
}
