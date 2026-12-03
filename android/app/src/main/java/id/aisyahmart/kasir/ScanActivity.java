package id.aisyahmart.kasir;

import android.Manifest;
import android.app.Activity;
import android.content.pm.ActivityInfo;
import android.content.pm.PackageManager;
import android.graphics.Canvas;
import android.graphics.Color;
import android.graphics.Paint;
import android.graphics.RectF;
import android.hardware.Camera;
import android.media.AudioManager;
import android.media.ToneGenerator;
import android.os.Build;
import android.os.Bundle;
import android.os.Handler;
import android.os.HandlerThread;
import android.os.Looper;
import android.os.VibrationEffect;
import android.os.Vibrator;
import android.view.Gravity;
import android.view.Surface;
import android.view.SurfaceHolder;
import android.view.SurfaceView;
import android.view.View;
import android.view.ViewGroup;
import android.widget.Button;
import android.widget.FrameLayout;
import android.widget.LinearLayout;
import android.widget.TextView;

import com.google.zxing.BarcodeFormat;
import com.google.zxing.BinaryBitmap;
import com.google.zxing.DecodeHintType;
import com.google.zxing.MultiFormatReader;
import com.google.zxing.PlanarYUVLuminanceSource;
import com.google.zxing.Result;
import com.google.zxing.common.HybridBinarizer;

import java.util.Arrays;
import java.util.EnumMap;
import java.util.List;
import java.util.Map;

/**
 * Pemindai barcode dengan kamera HP (ZXing), tanpa perlu https. Mode beruntun: setiap barcode yang terbaca
 * langsung dikirim ke keranjang kasir, layar tetap terbuka sampai kasir menekan "Selesai".
 */
@SuppressWarnings("deprecation") // android.hardware.Camera: sederhana & tersedia di semua perangkat Android 7+
public class ScanActivity extends Activity implements SurfaceHolder.Callback {
    /** Penerima hasil scan (MainActivity). */
    public interface Receiver {
        void onNativeScan(String code);
    }

    static volatile Receiver receiver;
    private static final int REQ_CAMERA = 31;
    private static final long SAME_CODE_PAUSE_MS = 1500;

    private Camera camera;
    private SurfaceView surface;
    private FrameLayout previewBox;
    private TextView lastText, hintText;
    private Button torchButton;
    private HandlerThread decodeThread;
    private Handler decodeHandler;
    private final Handler main = new Handler(Looper.getMainLooper());
    private final MultiFormatReader reader = new MultiFormatReader();
    private volatile boolean decoding;
    private volatile boolean running;
    private int previewW, previewH, displayRotation, cameraRotation;
    private String lastCode;
    private long lastAt;
    private int count;
    private boolean torch;
    private ToneGenerator tone;

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        setRequestedOrientation(ActivityInfo.SCREEN_ORIENTATION_LOCKED);
        Map<DecodeHintType, Object> hints = new EnumMap<>(DecodeHintType.class);
        hints.put(DecodeHintType.POSSIBLE_FORMATS, Arrays.asList(BarcodeFormat.EAN_13, BarcodeFormat.EAN_8, BarcodeFormat.UPC_A, BarcodeFormat.UPC_E,
                BarcodeFormat.CODE_128, BarcodeFormat.CODE_39, BarcodeFormat.CODE_93, BarcodeFormat.ITF, BarcodeFormat.CODABAR, BarcodeFormat.QR_CODE, BarcodeFormat.DATA_MATRIX));
        hints.put(DecodeHintType.TRY_HARDER, Boolean.TRUE);
        reader.setHints(hints);
        try {
            tone = new ToneGenerator(AudioManager.STREAM_NOTIFICATION, 80);
        } catch (RuntimeException ignored) {
        }
        buildUi();
    }

    private void buildUi() {
        FrameLayout root = new FrameLayout(this);
        root.setBackgroundColor(Color.BLACK);
        previewBox = new FrameLayout(this);
        surface = new SurfaceView(this);
        previewBox.addView(surface);
        root.addView(previewBox, new FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT));
        root.addView(new Guide(this), new FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT));

        LinearLayout bar = new LinearLayout(this);
        bar.setOrientation(LinearLayout.VERTICAL);
        bar.setPadding(40, 32, 40, 40);
        bar.setBackgroundColor(0xCC0B1220);
        hintText = new TextView(this);
        hintText.setText("Arahkan kamera ke barcode barang. Barang langsung masuk keranjang.");
        hintText.setTextColor(Color.WHITE);
        hintText.setTextSize(15);
        lastText = new TextView(this);
        lastText.setTextColor(Color.parseColor("#86EFAC"));
        lastText.setTextSize(16);
        lastText.setPadding(0, 12, 0, 16);
        LinearLayout buttons = new LinearLayout(this);
        buttons.setGravity(Gravity.END);
        torchButton = new Button(this);
        torchButton.setText("Lampu");
        torchButton.setAllCaps(false);
        torchButton.setOnClickListener(v -> toggleTorch());
        Button done = new Button(this);
        done.setText("Selesai");
        done.setAllCaps(false);
        done.setOnClickListener(v -> finish());
        buttons.addView(torchButton);
        buttons.addView(done);
        bar.addView(hintText);
        bar.addView(lastText);
        bar.addView(buttons);
        FrameLayout.LayoutParams lp = new FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT, Gravity.BOTTOM);
        root.addView(bar, lp);
        root.setFitsSystemWindows(true);
        setContentView(root);
        surface.getHolder().addCallback(this);
    }

    @Override
    protected void onResume() {
        super.onResume();
        if (checkSelfPermission(Manifest.permission.CAMERA) != PackageManager.PERMISSION_GRANTED) {
            requestPermissions(new String[]{Manifest.permission.CAMERA}, REQ_CAMERA);
            return;
        }
        decodeThread = new HandlerThread("scan-decode");
        decodeThread.start();
        decodeHandler = new Handler(decodeThread.getLooper());
        if (surface.getHolder().getSurface().isValid()) startCamera(surface.getHolder());
    }

    @Override
    protected void onPause() {
        stopCamera();
        if (decodeThread != null) {
            decodeThread.quitSafely();
            decodeThread = null;
        }
        super.onPause();
    }

    @Override
    protected void onDestroy() {
        if (tone != null) tone.release();
        super.onDestroy();
    }

    @Override
    public void onRequestPermissionsResult(int requestCode, String[] permissions, int[] grantResults) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults);
        if (requestCode != REQ_CAMERA) return;
        if (grantResults.length == 0 || grantResults[0] != PackageManager.PERMISSION_GRANTED) {
            hintText.setText("Izin kamera ditolak. Aktifkan di Pengaturan Android → Aplikasi → Aisyah Mart → Izin.");
        }
        // onResume dipanggil lagi setelah dialog izin → kamera dimulai di sana
    }

    // ---------------------------------------------------------------- kamera

    @Override
    public void surfaceCreated(SurfaceHolder holder) {
        if (decodeHandler != null && checkSelfPermission(Manifest.permission.CAMERA) == PackageManager.PERMISSION_GRANTED) startCamera(holder);
    }

    @Override
    public void surfaceChanged(SurfaceHolder holder, int format, int width, int height) {
    }

    @Override
    public void surfaceDestroyed(SurfaceHolder holder) {
        stopCamera();
    }

    private void startCamera(SurfaceHolder holder) {
        if (camera != null) return;
        try {
            int id = backCameraId();
            camera = Camera.open(id);
            Camera.CameraInfo info = new Camera.CameraInfo();
            Camera.getCameraInfo(id, info);
            displayRotation = degrees(getWindowManager().getDefaultDisplay().getRotation());
            cameraRotation = (info.orientation - displayRotation + 360) % 360;
            camera.setDisplayOrientation(cameraRotation);

            Camera.Parameters p = camera.getParameters();
            Camera.Size size = bestSize(p.getSupportedPreviewSizes());
            p.setPreviewSize(size.width, size.height);
            List<String> focus = p.getSupportedFocusModes();
            if (focus.contains(Camera.Parameters.FOCUS_MODE_CONTINUOUS_PICTURE)) p.setFocusMode(Camera.Parameters.FOCUS_MODE_CONTINUOUS_PICTURE);
            else if (focus.contains(Camera.Parameters.FOCUS_MODE_AUTO)) p.setFocusMode(Camera.Parameters.FOCUS_MODE_AUTO);
            camera.setParameters(p);
            previewW = size.width;
            previewH = size.height;
            torchButton.setVisibility(p.getSupportedFlashModes() != null && p.getSupportedFlashModes().contains(Camera.Parameters.FLASH_MODE_TORCH) ? View.VISIBLE : View.GONE);
            fitPreview();
            camera.setPreviewDisplay(holder);
            camera.startPreview();
            running = true;
            requestFrame();
        } catch (Exception e) {
            stopCamera();
            hintText.setText("Kamera tidak bisa dibuka: " + e.getMessage());
        }
    }

    private void stopCamera() {
        running = false;
        if (camera != null) {
            try {
                camera.setPreviewCallback(null);
                camera.stopPreview();
            } catch (RuntimeException ignored) {
            }
            camera.release();
            camera = null;
        }
        torch = false;
    }

    /** Tampilan kamera memenuhi layar tanpa gepeng (dipotong rata tengah). */
    private void fitPreview() {
        previewBox.post(() -> {
            int bw = previewBox.getWidth(), bh = previewBox.getHeight();
            if (bw == 0 || bh == 0) return;
            boolean swap = cameraRotation % 180 != 0;
            float pw = swap ? previewH : previewW, ph = swap ? previewW : previewH;
            float scale = Math.max(bw / pw, bh / ph);
            int w = Math.round(pw * scale), h = Math.round(ph * scale);
            FrameLayout.LayoutParams lp = new FrameLayout.LayoutParams(w, h, Gravity.CENTER);
            surface.setLayoutParams(lp);
        });
    }

    private void requestFrame() {
        if (running && camera != null) camera.setOneShotPreviewCallback((data, cam) -> onFrame(data));
    }

    private void onFrame(byte[] data) {
        if (!running || decodeHandler == null || decoding) {
            requestFrame();
            return;
        }
        decoding = true;
        final int w = previewW, h = previewH, rot = cameraRotation;
        decodeHandler.post(() -> {
            String code = decode(data, w, h, rot);
            decoding = false;
            main.post(() -> {
                if (code != null) deliver(code);
                // jeda singkat antar bingkai agar HP tidak panas
                main.postDelayed(this::requestFrame, code != null ? 350 : 60);
            });
        });
    }

    /** Coba baca dengan orientasi layar (barcode tegak lurus garis bidik), lalu orientasi sebaliknya. */
    private String decode(byte[] yuv, int w, int h, int rotation) {
        boolean portrait = rotation % 180 != 0;
        String r = portrait ? tryDecode(rotateY(yuv, w, h), h, w) : tryDecode(yuv, w, h);
        if (r == null) r = portrait ? tryDecode(yuv, w, h) : tryDecode(rotateY(yuv, w, h), h, w);
        return r;
    }

    private String tryDecode(byte[] y, int w, int h) {
        // area tengah (sesuai kotak bidik) — lebih cepat & menghindari barcode lain di sekitar
        int cw = w * 9 / 10, ch = h * 6 / 10;
        int left = (w - cw) / 2, top = (h - ch) / 2;
        try {
            PlanarYUVLuminanceSource src = new PlanarYUVLuminanceSource(y, w, h, left, top, cw, ch, false);
            Result res = reader.decodeWithState(new BinaryBitmap(new HybridBinarizer(src)));
            return res.getText();
        } catch (Exception e) {
            return null;
        } finally {
            reader.reset();
        }
    }

    /** Putar bidang luminans (Y) 90° searah jarum jam. */
    private static byte[] rotateY(byte[] yuv, int w, int h) {
        byte[] out = new byte[w * h];
        int i = 0;
        for (int x = 0; x < w; x++) {
            for (int y = h - 1; y >= 0; y--) out[i++] = yuv[y * w + x];
        }
        return out;
    }

    private void deliver(String code) {
        long now = System.currentTimeMillis();
        if (code.equals(lastCode) && now - lastAt < SAME_CODE_PAUSE_MS) return; // barcode yang sama masih di depan kamera
        lastCode = code;
        lastAt = now;
        count++;
        lastText.setText("✓ " + code + "   (" + count + " barang discan)");
        if (tone != null) tone.startTone(ToneGenerator.TONE_PROP_BEEP, 120);
        vibrate();
        Receiver r = receiver;
        if (r != null) r.onNativeScan(code);
    }

    private void vibrate() {
        Vibrator v = (Vibrator) getSystemService(VIBRATOR_SERVICE);
        if (v == null || !v.hasVibrator()) return;
        if (Build.VERSION.SDK_INT >= 26) v.vibrate(VibrationEffect.createOneShot(40, VibrationEffect.DEFAULT_AMPLITUDE));
        else v.vibrate(40);
    }

    private void toggleTorch() {
        if (camera == null) return;
        try {
            Camera.Parameters p = camera.getParameters();
            torch = !torch;
            p.setFlashMode(torch ? Camera.Parameters.FLASH_MODE_TORCH : Camera.Parameters.FLASH_MODE_OFF);
            camera.setParameters(p);
            torchButton.setText(torch ? "Lampu mati" : "Lampu");
        } catch (RuntimeException ignored) {
        }
    }

    private static int backCameraId() {
        Camera.CameraInfo info = new Camera.CameraInfo();
        for (int i = 0; i < Camera.getNumberOfCameras(); i++) {
            Camera.getCameraInfo(i, info);
            if (info.facing == Camera.CameraInfo.CAMERA_FACING_BACK) return i;
        }
        return 0;
    }

    /** Ukuran pratinjau paling dekat dengan 1280×720: cukup tajam untuk barcode, tetap ringan. */
    private static Camera.Size bestSize(List<Camera.Size> sizes) {
        Camera.Size best = sizes.get(0);
        long target = 1280L * 720L, bestDiff = Long.MAX_VALUE;
        for (Camera.Size s : sizes) {
            long diff = Math.abs((long) s.width * s.height - target);
            if (diff < bestDiff) {
                best = s;
                bestDiff = diff;
            }
        }
        return best;
    }

    private static int degrees(int rotation) {
        switch (rotation) {
            case Surface.ROTATION_90: return 90;
            case Surface.ROTATION_180: return 180;
            case Surface.ROTATION_270: return 270;
            default: return 0;
        }
    }

    /** Kotak bidik di tengah layar. */
    private static final class Guide extends View {
        private final Paint dim = new Paint();
        private final Paint line = new Paint(Paint.ANTI_ALIAS_FLAG);

        Guide(Activity a) {
            super(a);
            dim.setColor(0x88000000);
            line.setColor(Color.parseColor("#60A5FA"));
            line.setStyle(Paint.Style.STROKE);
            line.setStrokeWidth(6);
        }

        @Override
        protected void onDraw(Canvas c) {
            int w = getWidth(), h = getHeight();
            float bw = w * 0.82f, bh = Math.min(h * 0.28f, bw * 0.6f);
            float l = (w - bw) / 2, t = (h - bh) / 2 - h * 0.06f;
            RectF box = new RectF(l, t, l + bw, t + bh);
            c.drawRect(0, 0, w, box.top, dim);
            c.drawRect(0, box.bottom, w, h, dim);
            c.drawRect(0, box.top, box.left, box.bottom, dim);
            c.drawRect(box.right, box.top, w, box.bottom, dim);
            c.drawRoundRect(box, 18, 18, line);
        }
    }
}
