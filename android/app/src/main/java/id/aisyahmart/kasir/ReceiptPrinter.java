package id.aisyahmart.kasir;

import android.annotation.SuppressLint;
import android.app.Activity;
import android.graphics.Bitmap;
import android.graphics.Canvas;
import android.graphics.Color;
import android.net.Uri;
import android.print.PrintAttributes;
import android.print.PrintManager;
import android.view.View;
import android.view.ViewGroup;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.FrameLayout;

import org.json.JSONException;
import org.json.JSONObject;

/**
 * Cetak struk dari halaman server.
 *  - Mode Bluetooth: halaman struk dirender di WebView tersembunyi selebar kertas (384/576 titik), diubah jadi
 *    gambar hitam-putih, lalu dikirim sebagai raster ESC/POS — tanpa dialog, seperti aplikasi desktop.
 *  - Mode sistem: dialog cetak Android (printer Wi-Fi atau layanan cetak pihak ketiga).
 */
public final class ReceiptPrinter {
    public interface Callback {
        void done(String json);
    }

    /** 1 px CSS = 96/25,4 per mm; printer 203 dpi = 8 titik/mm → 2,1167 titik per px CSS. */
    private static final float DOTS_PER_CSS_PX = 8f / (96f / 25.4f);
    private static final int MAX_HEIGHT = 24000;

    private final Activity activity;
    private final FrameLayout host;
    private final Prefs prefs;
    private WebView systemPrintView; // dipegang agar tidak dibersihkan GC sebelum dialog cetak selesai

    public ReceiptPrinter(Activity activity, FrameLayout host) {
        this.activity = activity;
        this.host = host;
        this.prefs = new Prefs(activity);
    }

    public void printUrl(String url, Callback cb) {
        if (prefs.directPrint()) {
            render(withPaper(url, prefs.paper()), null, cb);
        } else {
            systemPrint(url, null, cb);
        }
    }

    public void printHtml(String html, Callback cb) {
        if (prefs.directPrint()) {
            render(null, html, cb);
        } else {
            systemPrint(null, html, cb);
        }
    }

    /** Buka laci lewat printer Bluetooth. reason "cash" hanya bila diatur otomatis saat bayar tunai. */
    public void openDrawer(String reason, Callback cb) {
        if (!prefs.directPrint() || !prefs.drawerEnabled()) {
            cb.done("cash".equals(reason) ? result(true, null, true) : result(false, "Laci kas belum diatur. Buka Pengaturan perangkat → aktifkan \"Laci kas tersambung ke printer\".", false));
            return;
        }
        if ("cash".equals(reason) && !prefs.drawerOnCash()) {
            cb.done(result(true, null, true));
            return;
        }
        sendInBackground(EscPos.DRAWER, cb);
    }

    // ------------------------------------------------------------------

    @SuppressLint("SetJavaScriptEnabled")
    private void render(String url, String html, Callback cb) {
        final int width = EscPos.dots(prefs.paper());
        final WebView w = new WebView(activity);
        w.setLayerType(View.LAYER_TYPE_SOFTWARE, null);
        w.setBackgroundColor(Color.WHITE);
        w.setVerticalScrollBarEnabled(false);
        w.setHorizontalScrollBarEnabled(false);
        WebSettings s = w.getSettings();
        s.setJavaScriptEnabled(true);
        s.setUseWideViewPort(false);
        s.setLoadWithOverviewMode(false);
        s.setTextZoom(100);
        w.setInitialScale(Math.round(DOTS_PER_CSS_PX * 100));
        // dipasang di luar layar: WebView hanya menggambar bila menempel di jendela
        FrameLayout.LayoutParams lp = new FrameLayout.LayoutParams(width, 50);
        w.setTranslationX(-width * 3f);
        host.addView(w, lp);

        final boolean[] finished = {false};
        w.setWebViewClient(new WebViewClient() {
            @Override
            public void onPageFinished(WebView view, String u) {
                if (finished[0]) return;
                finished[0] = true;
                view.postDelayed(() -> measureAndCapture(view, width, cb), 450);
            }
        });
        // batas waktu bila halaman tidak termuat
        w.postDelayed(() -> {
            if (!finished[0]) {
                finished[0] = true;
                cleanup(w);
                cb.done(result(false, "Struk tidak termuat dari server. Periksa koneksi lalu cetak ulang dari Riwayat.", false));
            }
        }, 20000);

        if (url != null) {
            w.loadUrl(url);
        } else {
            w.loadDataWithBaseURL(prefs.server(), html, "text/html", "utf-8", null);
        }
    }

    private void measureAndCapture(WebView w, int width, Callback cb) {
        w.evaluateJavascript("(function(){var b=document.body,e=document.documentElement;return Math.max(b?b.scrollHeight:0,e?e.scrollHeight:0);})()", v -> {
            int cssHeight;
            try {
                cssHeight = (int) Math.ceil(Double.parseDouble(v));
            } catch (Exception e) {
                cssHeight = w.getContentHeight();
            }
            int height = Math.min(MAX_HEIGHT, Math.max(40, (int) Math.ceil(cssHeight * DOTS_PER_CSS_PX) + 8));
            ViewGroup.LayoutParams lp = w.getLayoutParams();
            lp.height = height;
            w.setLayoutParams(lp);
            w.postDelayed(() -> {
                try {
                    Bitmap bmp = Bitmap.createBitmap(width, height, Bitmap.Config.ARGB_8888);
                    Canvas c = new Canvas(bmp);
                    c.drawColor(Color.WHITE);
                    w.draw(c);
                    cleanup(w);
                    byte[] data = EscPos.raster(bmp, prefs.autoCut());
                    bmp.recycle();
                    sendInBackground(data, cb);
                } catch (OutOfMemoryError e) {
                    cleanup(w);
                    cb.done(result(false, "Struk terlalu panjang untuk dicetak sekaligus.", false));
                }
            }, 350);
        });
    }

    private void sendInBackground(byte[] data, Callback cb) {
        final String address = prefs.btAddress();
        final boolean usb = Prefs.MODE_USB.equals(prefs.printMode());
        new Thread(() -> {
            String r;
            try {
                if (usb) UsbPrinter.send(activity, data);
                else BluetoothPrinter.send(activity, address, data);
                r = result(true, null, false);
            } catch (Exception e) {
                r = result(false, e.getMessage(), false);
            }
            cb.done(r);
        }, "cetak-struk").start();
    }

    @SuppressLint("SetJavaScriptEnabled")
    private void systemPrint(String url, String html, Callback cb) {
        if (systemPrintView != null) systemPrintView.destroy();
        final WebView w = new WebView(activity);
        w.getSettings().setJavaScriptEnabled(true);
        systemPrintView = w;
        w.setWebViewClient(new WebViewClient() {
            private boolean started;

            @Override
            public void onPageFinished(WebView view, String u) {
                if (started) return;
                started = true;
                PrintManager pm = (PrintManager) activity.getSystemService(Activity.PRINT_SERVICE);
                if (pm == null) {
                    cb.done(result(false, "Layanan cetak Android tidak tersedia.", false));
                    return;
                }
                String job = activity.getString(R.string.app_name) + " - struk";
                pm.print(job, view.createPrintDocumentAdapter(job), new PrintAttributes.Builder().setColorMode(PrintAttributes.COLOR_MODE_MONOCHROME).build());
                cb.done(result(true, null, false));
            }
        });
        if (url != null) {
            w.loadUrl(url);
        } else {
            w.loadDataWithBaseURL(prefs.server(), html, "text/html", "utf-8", null);
        }
    }

    private void cleanup(WebView w) {
        host.removeView(w);
        w.destroy();
    }

    /** Ganti/ tambahkan parameter paper sesuai printer di perangkat ini. */
    static String withPaper(String url, String paper) {
        Uri u = Uri.parse(url);
        Uri.Builder b = u.buildUpon().clearQuery();
        for (String k : u.getQueryParameterNames()) {
            if (k.equals("paper") || k.equals("autoprint")) continue;
            for (String v : u.getQueryParameters(k)) b.appendQueryParameter(k, v);
        }
        b.appendQueryParameter("paper", paper);
        return b.build().toString();
    }

    static String result(boolean ok, String error, boolean skipped) {
        JSONObject o = new JSONObject();
        try {
            o.put("ok", ok);
            if (error != null) o.put("error", error);
            if (skipped) o.put("skipped", true);
        } catch (JSONException ignored) {
        }
        return o.toString();
    }
}
