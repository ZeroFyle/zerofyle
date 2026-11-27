package com.sheychatv2.app;

import android.content.Context;
import android.graphics.Canvas;
import android.graphics.Color;
import android.graphics.Paint;
import android.os.Build;
import android.os.VibrationEffect;
import android.os.Vibrator;
import android.util.AttributeSet;
import android.view.MotionEvent;
import android.view.View;
import java.util.ArrayList;
import java.util.List;

public class PatternLockView extends View {

    public interface OnPatternListener {
        void onPatternStarted();
        void onPatternDetected(List<Integer> pattern);
        void onPatternCleared();
    }

    private int gridCols = 3;
    private int gridRows = 3;
    private int totalNodes = 9;

    private final List<Integer> selectedNodes = new ArrayList<>();
    private float[][] nodeCenters = new float[9][2];
    private float touchX = -1;
    private float touchY = -1;
    private boolean isDrawing = false;
    private boolean isError = false;
    private boolean isSuccess = false;

    private Paint linePaint;
    private Paint dotBgPaint;
    private Paint dotSelectedPaint;
    private Paint dotCenterPaint;

    private OnPatternListener listener;
    private Vibrator vibrator;

    public PatternLockView(Context context) {
        super(context);
        init();
    }

    public PatternLockView(Context context, AttributeSet attrs) {
        super(context, attrs);
        init();
    }

    private void init() {
        linePaint = new Paint(Paint.ANTI_ALIAS_FLAG);
        linePaint.setColor(0xFF38BDF8);
        linePaint.setStrokeWidth(dp(6));
        linePaint.setStyle(Paint.Style.STROKE);
        linePaint.setStrokeCap(Paint.Cap.ROUND);
        linePaint.setStrokeJoin(Paint.Join.ROUND);

        dotBgPaint = new Paint(Paint.ANTI_ALIAS_FLAG);
        dotBgPaint.setColor(0xFF1E293B);
        dotBgPaint.setStyle(Paint.Style.FILL);

        dotSelectedPaint = new Paint(Paint.ANTI_ALIAS_FLAG);
        dotSelectedPaint.setColor(0x3338BDF8);
        dotSelectedPaint.setStyle(Paint.Style.FILL);

        dotCenterPaint = new Paint(Paint.ANTI_ALIAS_FLAG);
        dotCenterPaint.setColor(0xFF38BDF8);
        dotCenterPaint.setStyle(Paint.Style.FILL);

        try {
            vibrator = (Vibrator) getContext().getSystemService(Context.VIBRATOR_SERVICE);
        } catch (Exception ignored) {}
    }

    private float dp(float val) {
        return val * getResources().getDisplayMetrics().density;
    }

    public void setGridSize(int cols, int rows) {
        if (cols <= 0 || rows <= 0) return;
        this.gridCols = cols;
        this.gridRows = rows;
        this.totalNodes = cols * rows;
        this.nodeCenters = new float[totalNodes][2];
        clearPattern();
        if (getWidth() > 0 && getHeight() > 0) {
            calculateNodeCenters(getWidth(), getHeight());
        }
        invalidate();
    }

    public int getGridCols() {
        return gridCols;
    }

    public int getGridRows() {
        return gridRows;
    }

    public void setOnPatternListener(OnPatternListener listener) {
        this.listener = listener;
    }

    public void clearPattern() {
        selectedNodes.clear();
        touchX = -1;
        touchY = -1;
        isDrawing = false;
        isError = false;
        isSuccess = false;
        updatePaints();
        invalidate();
        if (listener != null) listener.onPatternCleared();
    }

    public void setDisplayMode(boolean success, boolean error) {
        this.isSuccess = success;
        this.isError = error;
        updatePaints();
        invalidate();
    }

    private void updatePaints() {
        if (isError) {
            linePaint.setColor(0xFFEF4444);
            dotCenterPaint.setColor(0xFFEF4444);
            dotSelectedPaint.setColor(0x44EF4444);
        } else if (isSuccess) {
            linePaint.setColor(0xFF10B981);
            dotCenterPaint.setColor(0xFF10B981);
            dotSelectedPaint.setColor(0x4410B981);
        } else {
            linePaint.setColor(0xFF38BDF8);
            dotCenterPaint.setColor(0xFF38BDF8);
            dotSelectedPaint.setColor(0x3338BDF8);
        }
    }

    private void calculateNodeCenters(int w, int h) {
        float stepX = (float) w / gridCols;
        float stepY = (float) h / gridRows;
        float step = Math.min(stepX, stepY);
        float gridW = step * gridCols;
        float gridH = step * gridRows;
        float offsetX = (w - gridW) / 2f;
        float offsetY = (h - gridH) / 2f;

        for (int row = 0; row < gridRows; row++) {
            for (int col = 0; col < gridCols; col++) {
                int idx = row * gridCols + col;
                if (idx < totalNodes && idx < nodeCenters.length) {
                    nodeCenters[idx][0] = offsetX + col * step + step / 2f;
                    nodeCenters[idx][1] = offsetY + row * step + step / 2f;
                }
            }
        }
    }

    @Override
    protected void onSizeChanged(int w, int h, int oldw, int oldh) {
        super.onSizeChanged(w, h, oldw, oldh);
        calculateNodeCenters(w, h);
    }

    @Override
    public boolean onTouchEvent(MotionEvent event) {
        if (!isEnabled()) return false;

        float x = event.getX();
        float y = event.getY();

        switch (event.getAction()) {
            case MotionEvent.ACTION_DOWN:
                clearPattern();
                checkNodeHit(x, y);
                isDrawing = true;
                if (listener != null) listener.onPatternStarted();
                break;

            case MotionEvent.ACTION_MOVE:
                if (isDrawing) {
                    touchX = x;
                    touchY = y;
                    checkNodeHit(x, y);
                    invalidate();
                }
                break;

            case MotionEvent.ACTION_UP:
            case MotionEvent.ACTION_CANCEL:
                if (isDrawing) {
                    isDrawing = false;
                    touchX = -1;
                    touchY = -1;
                    invalidate();
                    if (listener != null) {
                        listener.onPatternDetected(new ArrayList<>(selectedNodes));
                    }
                }
                break;
        }
        return true;
    }

    private void checkNodeHit(float x, float y) {
        float step = 0;
        if (getWidth() > 0 && getHeight() > 0) {
            step = Math.min((float) getWidth() / gridCols, (float) getHeight() / gridRows);
        }
        float hitRadius = step > 0 ? Math.max(dp(16), step * 0.44f) : dp(36);
        for (int i = 0; i < totalNodes; i++) {
            if (!selectedNodes.contains(i)) {
                if (i >= nodeCenters.length) break;
                float dx = x - nodeCenters[i][0];
                float dy = y - nodeCenters[i][1];
                if ((dx * dx + dy * dy) <= (hitRadius * hitRadius)) {
                    selectedNodes.add(i);
                    triggerHaptic();
                    break;
                }
            }
        }
    }

    private void triggerHaptic() {
        try {
            if (vibrator != null && vibrator.hasVibrator()) {
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                    vibrator.vibrate(VibrationEffect.createOneShot(18, VibrationEffect.DEFAULT_AMPLITUDE));
                } else {
                    vibrator.vibrate(18);
                }
            }
        } catch (Exception ignored) {}
    }

    @Override
    protected void onDraw(Canvas canvas) {
        super.onDraw(canvas);

        float step = 0;
        if (getWidth() > 0 && getHeight() > 0) {
            step = Math.min((float) getWidth() / gridCols, (float) getHeight() / gridRows);
        }
        if (step <= 0) step = dp(60);

        float strokeW = Math.max(dp(3), Math.min(dp(6), step * 0.08f));
        linePaint.setStrokeWidth(strokeW);

        if (selectedNodes.size() > 1) {
            for (int i = 0; i < selectedNodes.size() - 1; i++) {
                int fromIdx = selectedNodes.get(i);
                int toIdx = selectedNodes.get(i + 1);
                if (fromIdx < totalNodes && toIdx < totalNodes && fromIdx < nodeCenters.length && toIdx < nodeCenters.length) {
                    canvas.drawLine(nodeCenters[fromIdx][0], nodeCenters[fromIdx][1],
                                    nodeCenters[toIdx][0], nodeCenters[toIdx][1], linePaint);
                }
            }
        }

        if (isDrawing && !selectedNodes.isEmpty() && touchX >= 0 && touchY >= 0) {
            int lastIdx = selectedNodes.get(selectedNodes.size() - 1);
            if (lastIdx < totalNodes && lastIdx < nodeCenters.length) {
                canvas.drawLine(nodeCenters[lastIdx][0], nodeCenters[lastIdx][1], touchX, touchY, linePaint);
            }
        }

        float outerRadius = Math.max(dp(9), Math.min(dp(24), step * 0.28f));
        float innerRadius = Math.max(dp(3.5f), Math.min(dp(10), step * 0.13f));
        float glowRadius = Math.max(dp(12), Math.min(dp(32), step * 0.38f));
        float inactiveDotRadius = Math.max(dp(2.0f), Math.min(dp(4.5f), step * 0.06f));

        Paint inactiveDot = new Paint(Paint.ANTI_ALIAS_FLAG);
        inactiveDot.setColor(0xFF64748B);

        for (int i = 0; i < totalNodes; i++) {
            if (i >= nodeCenters.length) break;
            float cx = nodeCenters[i][0];
            float cy = nodeCenters[i][1];

            boolean isSelected = selectedNodes.contains(i);

            if (isSelected) {
                canvas.drawCircle(cx, cy, glowRadius, dotSelectedPaint);
                canvas.drawCircle(cx, cy, innerRadius * 1.25f, dotCenterPaint);
            } else {
                canvas.drawCircle(cx, cy, outerRadius, dotBgPaint);
                canvas.drawCircle(cx, cy, inactiveDotRadius, inactiveDot);
            }
        }
    }
}
