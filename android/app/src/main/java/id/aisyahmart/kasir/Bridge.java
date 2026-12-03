package id.aisyahmart.kasir;

import android.content.Intent;
import android.net.Uri;
import android.webkit.JavascriptInterface;

import org.json.JSONException;
import org.json.JSONObject;

/**
 * Objek `MartAndroid` di halaman web kasir. resources/js/lib/desktop.ts membungkusnya menjadi
 * `window.martDesktop` yang sama dengan aplikasi desktop, jadi halaman kasir tidak perlu kode khusus.
 * Setiap panggilan membawa id; hasilnya dikirim balik lewat window.__martAndroidDone(id, json).
 * Hanya melayani halaman dari server toko yang diatur (bukan situs lain).
 */
public final class Bridge {
    private final MainActivity activity;

    Bridge(MainActivity activity) {
        this.activity = activity;
    }

    private boolean trusted() {
        String origin = activity.prefs.origin();
        String current = activity.currentUrl;
        return origin != null && current != null && origin.equals(Prefs.originOf(current));
    }

    private void reply(String id, String json) {
        activity.callback(id, json);
    }

    private boolean guard(String id) {
        if (trusted()) return true;
        reply(id, ReceiptPrinter.result(false, "Halaman ini tidak diizinkan memakai perangkat kasir.", false));
        return false;
    }

    @JavascriptInterface
    public void info(String id) {
        if (!guard(id)) return;
        Prefs p = activity.prefs;
        JSONObject o = new JSONObject();
        try {
            o.put("platform", "android");
            o.put("version", BuildConfig.VERSION_NAME);
            o.put("printer", Prefs.MODE_USB.equals(p.printMode()) ? p.usbName() + " (USB)"
                    : Prefs.MODE_BLUETOOTH.equals(p.printMode()) ? (p.btName() == null ? "" : p.btName() + " (Bluetooth)") : "Dialog cetak Android");
            o.put("scanners", new org.json.JSONArray(activity.scanners()));
            o.put("paper", p.paper());
            o.put("drawerEnabled", p.directPrint() && p.drawerEnabled());
            o.put("drawerOnCash", p.drawerOnCash());
            o.put("serverUrl", p.server());
        } catch (JSONException ignored) {
        }
        reply(id, o.toString());
    }

    @JavascriptInterface
    public void printUrl(String id, String url) {
        if (!guard(id)) return;
        String origin = activity.prefs.origin();
        if (url == null || !origin.equals(Prefs.originOf(url))) {
            reply(id, ReceiptPrinter.result(false, "Alamat struk tidak valid.", false));
            return;
        }
        activity.runOnUiThread(() -> activity.printer.printUrl(url, json -> reply(id, json)));
    }

    @JavascriptInterface
    public void printHtml(String id, String html) {
        if (!guard(id)) return;
        activity.runOnUiThread(() -> activity.printer.printHtml(html == null ? "" : html, json -> reply(id, json)));
    }

    @JavascriptInterface
    public void openDrawer(String id, String reason) {
        if (!guard(id)) return;
        activity.runOnUiThread(() -> activity.printer.openDrawer(reason, json -> reply(id, json)));
    }

    @JavascriptInterface
    public void openSettings(String id) {
        if (!guard(id)) return;
        activity.runOnUiThread(() -> activity.startActivity(new Intent(activity, SetupActivity.class)));
        reply(id, ReceiptPrinter.result(true, null, false));
    }

    @JavascriptInterface
    public void openCustomerDisplay(String id) {
        if (!guard(id)) return;
        activity.runOnUiThread(() -> reply(id, activity.openCustomerDisplay()));
    }

    @JavascriptInterface
    public void setTheme(String id, String mode) {
        if (!guard(id)) return;
        activity.prefs.setTheme(mode);
        activity.runOnUiThread(activity::applySystemBars);
        reply(id, ReceiptPrinter.result(true, null, false));
    }

    /** Buka pemindai kamera native; setiap barcode dikirim ke halaman lewat event "mart-native-scan". */
    @JavascriptInterface
    public void scanCamera(String id) {
        if (!guard(id)) return;
        activity.runOnUiThread(() -> activity.startActivity(new Intent(activity, ScanActivity.class)));
        reply(id, ReceiptPrinter.result(true, null, false));
    }

    @JavascriptInterface
    public void openExternal(String id, String url) {
        if (!guard(id)) return;
        Uri u = Uri.parse(url);
        if ("http".equals(u.getScheme()) || "https".equals(u.getScheme())) {
            activity.runOnUiThread(() -> activity.startActivity(new Intent(Intent.ACTION_VIEW, u)));
        }
        reply(id, ReceiptPrinter.result(true, null, false));
    }
}
