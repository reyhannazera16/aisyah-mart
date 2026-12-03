package id.aisyahmart.kasir;

import android.content.Context;
import android.content.SharedPreferences;
import android.net.Uri;

/** Pengaturan perangkat kasir (disimpan di HP/tablet ini saja). */
public final class Prefs {
    public static final String MODE_BLUETOOTH = "bluetooth";
    public static final String MODE_SYSTEM = "system";
    public static final String MODE_USB = "usb";

    private final SharedPreferences sp;

    public Prefs(Context c) {
        sp = c.getSharedPreferences("kasir", Context.MODE_PRIVATE);
    }

    public String server() { return sp.getString("server_url", null); }
    public String printMode() { return sp.getString("print_mode", MODE_SYSTEM); }
    public String btAddress() { return sp.getString("bt_address", null); }
    public String btName() { return sp.getString("bt_name", null); }
    public String paper() { return sp.getString("paper", "58mm"); }
    public boolean autoCut() { return sp.getBoolean("auto_cut", false); }
    public boolean drawerEnabled() { return sp.getBoolean("drawer_enabled", false); }
    public boolean drawerOnCash() { return sp.getBoolean("drawer_on_cash", true); }
    public boolean keepAwake() { return sp.getBoolean("keep_awake", true); }
    public boolean fullscreen() { return sp.getBoolean("fullscreen", false); }
    /** Layar pelanggan dibuka sendiri bila ada layar kedua. */
    public boolean autoCustomerDisplay() { return sp.getBoolean("auto_customer_display", true); }
    /** Mode printer dipilih sendiri oleh pengguna (bukan hasil deteksi otomatis). */
    public boolean printModeExplicit() { return sp.getBoolean("print_mode_explicit", false); }
    public String usbName() { return sp.getString("usb_name", "Printer USB"); }
    /** Cetak langsung tanpa dialog (Bluetooth atau USB). */
    public boolean directPrint() { return MODE_BLUETOOTH.equals(printMode()) || MODE_USB.equals(printMode()); }
    public String theme() { return sp.getString("theme", "light"); }
    /** Naik setiap kali pengaturan disimpan → halaman kasir dimuat ulang. */
    public int revision() { return sp.getInt("revision", 0); }

    public SharedPreferences.Editor edit() { return sp.edit(); }

    public void setTheme(String mode) { sp.edit().putString("theme", mode).apply(); }

    /** Origin server (skema://host:port) — halaman lain dibuka di browser, bukan di aplikasi. */
    public String origin() {
        return originOf(server());
    }

    public static String originOf(String url) {
        if (url == null) return null;
        Uri u = Uri.parse(url);
        if (u.getScheme() == null || u.getHost() == null) return null;
        return u.getScheme() + "://" + u.getHost() + (u.getPort() > 0 ? ":" + u.getPort() : "");
    }

    /** Rapikan alamat: tambah http:// bila tidak ada, buang garis miring & "/pos" di akhir. */
    public static String normalize(String raw) {
        if (raw == null) return null;
        String s = raw.trim();
        if (s.isEmpty()) return null;
        if (!s.matches("(?i)^https?://.*")) s = "http://" + s;
        while (s.endsWith("/")) s = s.substring(0, s.length() - 1);
        if (s.toLowerCase().endsWith("/pos")) s = s.substring(0, s.length() - 4);
        Uri u = Uri.parse(s);
        return u.getHost() == null || u.getHost().isEmpty() ? null : s;
    }
}
