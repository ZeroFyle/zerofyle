package com.sheychatv2.app;

import android.content.Context;
import android.graphics.Canvas;
import android.graphics.Color;
import android.graphics.Paint;
import android.graphics.RectF;
import android.graphics.SweepGradient;
import android.os.SystemClock;
import android.util.AttributeSet;
import android.view.MotionEvent;
import android.view.View;

import java.util.ArrayList;
import java.util.Collections;
import java.util.List;

public class RadarView extends View {

    public interface OnBlipClickListener {
        void onBlipClick(Blip blip);
    }

    public static class Blip {
        public Object tag;
        public String name;
        public int rssi;
        public float angleDeg;
        public float distanceFactor; // 0.2 (sehr nah) bis 0.9 (am Rand)
        public float screenX;
        public float screenY;

        public Blip(Object tag, String name, int rssi, float angleDeg, float distanceFactor) {
            this.tag = tag;
            this.name = name;
            this.rssi = rssi;
            this.angleDeg = angleDeg;
            this.distanceFactor = Math.max(0.2f, Math.min(0.88f, distanceFactor));
        }
    }

    private final Paint bgPaint = new Paint(Paint.ANTI_ALIAS_FLAG);
    private final Paint ringPaint = new Paint(Paint.ANTI_ALIAS_FLAG);
    private final Paint crossPaint = new Paint(Paint.ANTI_ALIAS_FLAG);
    private final Paint sweepPaint = new Paint(Paint.ANTI_ALIAS_FLAG);
    private final Paint centerPaint = new Paint(Paint.ANTI_ALIAS_FLAG);
    private final Paint blipPaint = new Paint(Paint.ANTI_ALIAS_FLAG);
    private final Paint textPaint = new Paint(Paint.ANTI_ALIAS_FLAG);

    private float sweepAngle = 0f;
    private long lastTime = 0;
    private final List<Blip> blips = Collections.synchronizedList(new ArrayList<>());
    private OnBlipClickListener blipClickListener;

    public RadarView(Context context) {
        super(context);
        init();
    }

    public RadarView(Context context, AttributeSet attrs) {
        super(context, attrs);
        init();
    }

    private void init() {
        bgPaint.setColor(0xFF070E1A);
        bgPaint.setStyle(Paint.Style.FILL);

        ringPaint.setColor(0xFF1E3A5F);
        ringPaint.setStyle(Paint.Style.STROKE);
        ringPaint.setStrokeWidth(dp(1.2f));

        crossPaint.setColor(0x3338BDF8);
        crossPaint.setStyle(Paint.Style.STROKE);
        crossPaint.setStrokeWidth(dp(1f));

        sweepPaint.setStyle(Paint.Style.FILL);

        centerPaint.setColor(0xFF38BDF8);
        centerPaint.setStyle(Paint.Style.FILL);

        blipPaint.setStyle(Paint.Style.FILL);

        textPaint.setColor(0xFFFFFFFF);
        textPaint.setTextSize(dp(10));
        textPaint.setFakeBoldText(true);
        textPaint.setShadowLayer(dp(2), 0, 0, 0xFF000000);
    }

    public void setOnBlipClickListener(OnBlipClickListener listener) {
        this.blipClickListener = listener;
    }

    public void clearBlips() {
        blips.clear();
        invalidate();
    }

    public void addOrUpdateBlip(Object tag, String name, int rssi) {
        synchronized (blips) {
            for (Blip b : blips) {
                if (b.tag != null && b.tag.equals(tag)) {
                    b.name = name;
                    b.rssi = rssi;
                    if (rssi != 0) {
                        float dist = (Math.abs(rssi) - 40f) / 50f;
                        b.distanceFactor = Math.max(0.25f, Math.min(0.88f, dist));
                    }
                    invalidate();
                    return;
                }
            }

            // Neuer Blip: Verteile im Kreis
            float angle = (float) ((blips.size() * 137.5f) % 360f);
            float dist = 0.5f;
            if (rssi != 0) {
                dist = (Math.abs(rssi) - 40f) / 50f;
            } else {
                dist = 0.35f + (float) Math.random() * 0.4f;
            }

            blips.add(new Blip(tag, name, rssi, angle, dist));
        }
        invalidate();
    }

    @Override
    protected void onDraw(Canvas canvas) {
        super.onDraw(canvas);

        int w = getWidth();
        int h = getHeight();
        if (w <= 0 || h <= 0) return;

        float cx = w / 2f;
        float cy = h / 2f;
        float r = Math.min(cx, cy) - dp(8);
        if (r <= 0) return;

        // 1. Hintergrund-Kreis
        canvas.drawCircle(cx, cy, r, bgPaint);

        // 2. Konzentrische Ringe (10m, 20m, 30m)
        canvas.drawCircle(cx, cy, r * 0.33f, ringPaint);
        canvas.drawCircle(cx, cy, r * 0.66f, ringPaint);
        canvas.drawCircle(cx, cy, r, ringPaint);

        // Achsen-Fadenkreuz
        canvas.drawLine(cx - r, cy, cx + r, cy, crossPaint);
        canvas.drawLine(cx, cy - r, cx, cy + r, crossPaint);

        // 3. Rotierender Radar-Suchstrahl (Sweep Gradient)
        canvas.save();
        canvas.rotate(sweepAngle, cx, cy);
        int[] colors = {0x0038BDF8, 0x0038BDF8, 0x5538BDF8, 0xAA38BDF8};
        float[] positions = {0.0f, 0.7f, 0.95f, 1.0f};
        SweepGradient gradient = new SweepGradient(cx, cy, colors, positions);
        sweepPaint.setShader(gradient);
        canvas.drawCircle(cx, cy, r, sweepPaint);
        sweepPaint.setShader(null);
        canvas.restore();

        // 4. Eigener Standort (Mitte)
        centerPaint.setColor(0x4438BDF8);
        canvas.drawCircle(cx, cy, dp(10), centerPaint);
        centerPaint.setColor(0xFF38BDF8);
        canvas.drawCircle(cx, cy, dp(4), centerPaint);

        // 5. Blips der gefundenen ZeroFyle-Nutzer zeichnen
        long now = SystemClock.uptimeMillis();
        float pulse = (float) Math.sin(now / 200.0) * 0.5f + 0.5f;

        synchronized (blips) {
            for (Blip b : blips) {
                double rad = Math.toRadians(b.angleDeg);
                float bx = cx + (float) (Math.cos(rad) * (r * b.distanceFactor));
                float by = cy + (float) (Math.sin(rad) * (r * b.distanceFactor));
                b.screenX = bx;
                b.screenY = by;

                // Pulsierender Außenring
                blipPaint.setColor(0x4410B981);
                canvas.drawCircle(bx, by, dp(8 + (pulse * 4)), blipPaint);

                // Blip-Punkt (Smaragdgrün für ZeroFyle-Nutzer)
                blipPaint.setColor(0xFF10B981);
                canvas.drawCircle(bx, by, dp(5), blipPaint);

                // Label mit Namen
                String label = b.name;
                if (label.length() > 14) label = label.substring(0, 12) + "…";
                canvas.drawText(label, bx + dp(8), by + dp(4), textPaint);
            }
        }

        // Radar-Winkel für nächsten Frame weiterdrehen (ca. 120 Grad pro Sekunde)
        if (lastTime == 0) lastTime = now;
        long dt = now - lastTime;
        lastTime = now;
        sweepAngle = (sweepAngle + (dt * 0.14f)) % 360f;

        postInvalidateOnAnimation();
    }

    @Override
    public boolean onTouchEvent(MotionEvent event) {
        if (event.getAction() == MotionEvent.ACTION_UP && blipClickListener != null) {
            float x = event.getX();
            float y = event.getY();
            float touchRadius = dp(24);

            synchronized (blips) {
                for (Blip b : blips) {
                    float dx = x - b.screenX;
                    float dy = y - b.screenY;
                    if ((dx * dx + dy * dy) <= (touchRadius * touchRadius)) {
                        blipClickListener.onBlipClick(b);
                        return true;
                    }
                }
            }
        }
        return true;
    }

    private float dp(float val) {
        return val * getResources().getDisplayMetrics().density;
    }
}
