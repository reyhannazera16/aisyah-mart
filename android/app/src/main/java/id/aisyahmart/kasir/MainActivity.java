package id.aisyahmart.kasir;

import android.Manifest;
import android.annotation.SuppressLint;
import android.app.Activity;
import android.app.AlertDialog;
import android.app.DownloadManager;
import android.content.ActivityNotFoundException;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.content.res.Configuration;
import android.graphics.Color;
import android.hardware.display.DisplayManager;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.os.Environment;
import android.os.Message;
import android.view.Display;
import android.view.Gravity;
import android.view.View;
import android.view.ViewGroup;
import android.view.WindowInsets;
import android.view.WindowInsetsController;
import android.view.WindowManager;
import android.webkit.CookieManager;
import android.webkit.JavascriptInterface;
import android.webkit.PermissionRequest;
import android.webkit.URLUtil;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.Button;
import android.widget.FrameLayout;
import android.widget.LinearLayout;
import android.widget.TextView;
import android.widget.Toast;

import org.json.JSONObject;

/** Layar utama: halaman kasir dari server Aisyah Mart di dalam WebView + jembatan ke printer/laci. */
public class MainActivity extends Activity implements ScanActivity.Receiver {
    private static final int REQ_FILE = 11;
    private static final int REQ_CAMERA = 12;
    static final int REQ_BT = 13;

    Prefs prefs;
    ReceiptPrinter printer;
    volatile String currentUrl;

    private FrameLayout root;
    private WebView web;
    private View offlineView;
    private ValueCallback<Uri[]> fileCallback;
    private PermissionRequest pendingPermission;
    private CustomerDisplay customerDisplay;
    private int loadedRevision = -1;
    private DeviceMonitor devices;
    private boolean pageShown;

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        prefs = new Prefs(this);
        if (prefs.server() == null) {
            startActivity(new Intent(this, SetupActivity.class).putExtra(SetupActivity.EXTRA_FIRST_RUN, true));
            finish();
            return;
        }
        root = new FrameLayout(this);
        root.setFitsSystemWindows(true);
        root.setBackgroundColor(Color.parseColor("#F8FAFC"));
        web = new WebView(this);
        root.addView(web, new FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT));
        setContentView(root);
        printer = new ReceiptPrinter(this, root);
        ScanActivity.receiver = this;
        devices = new DeviceMonitor(this);
        devices.start();
        handleUsbIntent(getIntent());
        configureWebView();
        applyWindowPrefs();
        if (savedInstanceState != null) {
            web.restoreState(savedInstanceState);
            loadedRevision = prefs.revision();
        } else {
            loadKasir();
        }
    }

    private void loadKasir() {
        hideOffline();
        loadedRevision = prefs.revision();
        web.loadUrl(prefs.server() + "/pos");
    }

    @SuppressLint({"SetJavaScriptEnabled", "AddJavascriptInterface"})
    private void configureWebView() {
        WebSettings s = web.getSettings();
        s.setJavaScriptEnabled(true);
        s.setDomStorageEnabled(true);
        s.setDatabaseEnabled(true);
        s.setMediaPlaybackRequiresUserGesture(false);
        s.setAllowFileAccess(false);
        s.setAllowContentAccess(true);
        s.setSupportMultipleWindows(true);
        s.setJavaScriptCanOpenWindowsAutomatically(true);
        s.setLoadWithOverviewMode(true);
        s.setUseWideViewPort(true);
        s.setTextZoom(100);
        s.setUserAgentString(s.getUserAgentString() + " AisyahMartAndroid/" + BuildConfig.VERSION_NAME);

        CookieManager cm = CookieManager.getInstance();
        cm.setAcceptCookie(true);
        cm.setAcceptThirdPartyCookies(web, false);

        web.addJavascriptInterface(new Bridge(this), "MartAndroid");
        web.addJavascriptInterface(new PrintHook(), "MartPrint");

        web.setWebViewClient(new WebViewClient() {
            @Override
            public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
                return handleNavigation(request.getUrl());
            }

            @Override
            public void onPageStarted(WebView view, String url, android.graphics.Bitmap favicon) {
                currentUrl = url;
            }

            @Override
            public void onPageFinished(WebView view, String url) {
                currentUrl = url;
                if (!pageShown && url != null && url.contains("/pos")) {
                    pageShown = true;
                    devices.pageReady();
                }
                CookieManager.getInstance().flush();
                // window.print() tidak didukung WebView → arahkan ke dialog cetak Android
                view.evaluateJavascript("window.print=function(){MartPrint.print()};", null);
            }

            @Override
            public void onReceivedError(WebView view, WebResourceRequest request, WebResourceError error) {
                if (request.isForMainFrame()) showOffline(String.valueOf(error.getDescription()));
            }
        });

        web.setWebChromeClient(new WebChromeClient() {
            @Override
            public void onPermissionRequest(PermissionRequest request) {
                runOnUiThread(() -> handlePermission(request));
            }

            @Override
            public boolean onShowFileChooser(WebView view, ValueCallback<Uri[]> callback, FileChooserParams params) {
                if (fileCallback != null) fileCallback.onReceiveValue(null);
                fileCallback = callback;
                try {
                    startActivityForResult(Intent.createChooser(params.createIntent(), "Pilih file"), REQ_FILE);
                } catch (ActivityNotFoundException e) {
                    fileCallback = null;
                    return false;
                }
                return true;
            }

            @Override
            public boolean onCreateWindow(WebView view, boolean isDialog, boolean isUserGesture, Message resultMsg) {
                // window.open(...): tangkap alamatnya lalu putuskan (struk → cetak, halaman server → jendela baru)
                WebView catcher = new WebView(MainActivity.this);
                catcher.setWebViewClient(new WebViewClient() {
                    @Override
                    public boolean shouldOverrideUrlLoading(WebView v, WebResourceRequest r) {
                        openPopup(r.getUrl());
                        v.destroy();
                        return true;
                    }
                });
                ((WebView.WebViewTransport) resultMsg.obj).setWebView(catcher);
                resultMsg.sendToTarget();
                return true;
            }
        });

        web.setDownloadListener((url, userAgent, contentDisposition, mimeType, contentLength) -> download(url, userAgent, contentDisposition, mimeType));
    }

    /** Halaman server toko tetap di aplikasi; tautan lain (WhatsApp, maps, situs luar) dibuka di aplikasi lain. */
    private boolean handleNavigation(Uri uri) {
        String origin = prefs.origin();
        if (origin != null && origin.equals(Prefs.originOf(uri.toString()))) return false;
        try {
            startActivity(new Intent(Intent.ACTION_VIEW, uri));
        } catch (ActivityNotFoundException e) {
            Toast.makeText(this, "Tidak ada aplikasi untuk membuka tautan ini.", Toast.LENGTH_SHORT).show();
        }
        return true;
    }

    private void openPopup(Uri uri) {
        String url = uri.toString();
        String origin = prefs.origin();
        if (origin == null || !origin.equals(Prefs.originOf(url))) {
            handleNavigation(uri);
            return;
        }
        String path = uri.getPath() == null ? "" : uri.getPath();
        if (path.startsWith("/pos/display")) {
            String r = openCustomerDisplay();
            try {
                JSONObject o = new JSONObject(r);
                if (!o.optBoolean("ok")) Toast.makeText(this, o.optString("error"), Toast.LENGTH_LONG).show();
            } catch (Exception ignored) {
            }
            return;
        }
        if (path.matches("^/sales/\\d+/print$")) {
            printer.printUrl(url, json -> runOnUiThread(() -> toastResult(json)));
            return;
        }
        startActivity(new Intent(this, PopupActivity.class).putExtra(PopupActivity.EXTRA_URL, url));
    }

    private void toastResult(String json) {
        try {
            JSONObject o = new JSONObject(json);
            if (!o.optBoolean("ok")) Toast.makeText(this, o.optString("error", "Gagal mencetak."), Toast.LENGTH_LONG).show();
        } catch (Exception ignored) {
        }
    }

    private void handlePermission(PermissionRequest request) {
        String origin = prefs.origin();
        if (origin == null || !origin.equals(Prefs.originOf(request.getOrigin().toString()))) {
            request.deny();
            return;
        }
        boolean wantsCamera = false;
        for (String r : request.getResources()) if (PermissionRequest.RESOURCE_VIDEO_CAPTURE.equals(r)) wantsCamera = true;
        if (!wantsCamera) {
            request.deny();
            return;
        }
        if (checkSelfPermission(Manifest.permission.CAMERA) == PackageManager.PERMISSION_GRANTED) {
            request.grant(new String[]{PermissionRequest.RESOURCE_VIDEO_CAPTURE});
        } else {
            pendingPermission = request;
            requestPermissions(new String[]{Manifest.permission.CAMERA}, REQ_CAMERA);
        }
    }

    @Override
    public void onRequestPermissionsResult(int requestCode, String[] permissions, int[] grantResults) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults);
        if (requestCode == REQ_BT && devices != null) devices.scanPrinters(true);
        if (requestCode == REQ_CAMERA && pendingPermission != null) {
            if (grantResults.length > 0 && grantResults[0] == PackageManager.PERMISSION_GRANTED) {
                pendingPermission.grant(new String[]{PermissionRequest.RESOURCE_VIDEO_CAPTURE});
            } else {
                pendingPermission.deny();
                Toast.makeText(this, "Izin kamera ditolak — scan dengan kamera tidak bisa dipakai.", Toast.LENGTH_LONG).show();
            }
            pendingPermission = null;
        }
    }

    @Override
    protected void onActivityResult(int requestCode, int resultCode, Intent data) {
        super.onActivityResult(requestCode, resultCode, data);
        if (requestCode == REQ_FILE && fileCallback != null) {
            fileCallback.onReceiveValue(WebChromeClient.FileChooserParams.parseResult(resultCode, data));
            fileCallback = null;
        }
    }

    private void download(String url, String userAgent, String contentDisposition, String mimeType) {
        try {
            String name = URLUtil.guessFileName(url, contentDisposition, mimeType);
            DownloadManager.Request r = new DownloadManager.Request(Uri.parse(url))
                    .setMimeType(mimeType)
                    .addRequestHeader("Cookie", CookieManager.getInstance().getCookie(url))
                    .addRequestHeader("User-Agent", userAgent)
                    .setTitle(name)
                    .setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED)
                    .setDestinationInExternalPublicDir(Environment.DIRECTORY_DOWNLOADS, name);
            ((DownloadManager) getSystemService(DOWNLOAD_SERVICE)).enqueue(r);
            Toast.makeText(this, "Mengunduh " + name + " ke folder Download…", Toast.LENGTH_SHORT).show();
        } catch (Exception e) {
            Toast.makeText(this, "Gagal mengunduh: " + e.getMessage(), Toast.LENGTH_LONG).show();
        }
    }

    // ---------------------------------------------------------------- tampilan

    private void showOffline(String reason) {
        if (offlineView != null) return;
        LinearLayout box = new LinearLayout(this);
        box.setOrientation(LinearLayout.VERTICAL);
        box.setGravity(Gravity.CENTER);
        box.setPadding(48, 48, 48, 48);
        box.setBackgroundColor(Color.parseColor("#F8FAFC"));
        TextView title = new TextView(this);
        title.setText("Tidak terhubung ke server");
        title.setTextSize(20);
        title.setTextColor(Color.parseColor("#0F172A"));
        title.setGravity(Gravity.CENTER);
        TextView msg = new TextView(this);
        msg.setText("Server " + prefs.server() + " tidak bisa dihubungi (" + reason + ").\nPastikan HP/tablet tersambung ke Wi-Fi toko dan server menyala.");
        msg.setTextColor(Color.parseColor("#64748B"));
        msg.setGravity(Gravity.CENTER);
        msg.setPadding(0, 16, 0, 24);
        Button retry = new Button(this);
        retry.setText("Coba lagi");
        retry.setAllCaps(false);
        retry.setOnClickListener(v -> loadKasir());
        Button settings = new Button(this);
        settings.setText("Pengaturan perangkat");
        settings.setAllCaps(false);
        settings.setOnClickListener(v -> startActivity(new Intent(this, SetupActivity.class)));
        box.addView(title);
        box.addView(msg);
        box.addView(retry);
        box.addView(settings);
        offlineView = box;
        root.addView(box, new FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT));
    }

    private void hideOffline() {
        if (offlineView != null) {
            root.removeView(offlineView);
            offlineView = null;
        }
    }

    private void applyWindowPrefs() {
        if (prefs.keepAwake()) getWindow().addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON);
        else getWindow().clearFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON);
        if (Build.VERSION.SDK_INT >= 30) {
            WindowInsetsController c = getWindow().getInsetsController();
            if (c != null) {
                if (prefs.fullscreen()) {
                    c.hide(WindowInsets.Type.systemBars());
                    c.setSystemBarsBehavior(WindowInsetsController.BEHAVIOR_SHOW_TRANSIENT_BARS_BY_SWIPE);
                } else {
                    c.show(WindowInsets.Type.systemBars());
                }
            }
        } else {
            getWindow().getDecorView().setSystemUiVisibility(prefs.fullscreen()
                    ? View.SYSTEM_UI_FLAG_FULLSCREEN | View.SYSTEM_UI_FLAG_HIDE_NAVIGATION | View.SYSTEM_UI_FLAG_IMMERSIVE_STICKY | View.SYSTEM_UI_FLAG_LAYOUT_STABLE
                    : View.SYSTEM_UI_FLAG_VISIBLE);
        }
        applySystemBars();
    }

    /** Warna bilah status mengikuti tema terang/gelap dari halaman kasir. */
    void applySystemBars() {
        String mode = prefs.theme();
        boolean dark = "dark".equals(mode) || ("system".equals(mode)
                && (getResources().getConfiguration().uiMode & Configuration.UI_MODE_NIGHT_MASK) == Configuration.UI_MODE_NIGHT_YES);
        int bg = dark ? Color.parseColor("#0B1220") : Color.parseColor("#F8FAFC");
        getWindow().setStatusBarColor(bg);
        getWindow().setNavigationBarColor(bg);
        root.setBackgroundColor(bg);
        View decor = getWindow().getDecorView();
        if (Build.VERSION.SDK_INT >= 30) {
            WindowInsetsController c = getWindow().getInsetsController();
            if (c != null) c.setSystemBarsAppearance(dark ? 0 : WindowInsetsController.APPEARANCE_LIGHT_STATUS_BARS | WindowInsetsController.APPEARANCE_LIGHT_NAVIGATION_BARS,
                    WindowInsetsController.APPEARANCE_LIGHT_STATUS_BARS | WindowInsetsController.APPEARANCE_LIGHT_NAVIGATION_BARS);
        } else if (!prefs.fullscreen()) {
            decor.setSystemUiVisibility(dark ? 0 : View.SYSTEM_UI_FLAG_LIGHT_STATUS_BAR);
        }
    }

    /** Layar pelanggan di monitor/layar kedua (mesin kasir Android dua layar). */
    String openCustomerDisplay() {
        DisplayManager dm = (DisplayManager) getSystemService(DISPLAY_SERVICE);
        Display[] displays = dm == null ? new Display[0] : dm.getDisplays(DisplayManager.DISPLAY_CATEGORY_PRESENTATION);
        if (displays.length == 0) {
            return ReceiptPrinter.result(false, "Tidak ada layar kedua yang tersambung ke perangkat ini.", false);
        }
        if (customerDisplay != null && customerDisplay.isShowing()) return ReceiptPrinter.result(true, null, false);
        if (customerDisplay != null) customerDisplay.dismiss();
        customerDisplay = new CustomerDisplay(this, displays[0], prefs.server() + "/pos/display");
        customerDisplay.show();
        return ReceiptPrinter.result(true, null, false);
    }

    /** Kabar perangkat ke halaman kasir (muncul sebagai pemberitahuan kecil). */
    void deviceEvent(String kind, String action, String name, boolean used) {
        runOnUiThread(() -> {
            if (web == null) return;
            try {
                JSONObject d = new JSONObject().put("kind", kind).put("action", action).put("name", name == null ? "" : name).put("used", used);
                web.evaluateJavascript("window.dispatchEvent(new CustomEvent('mart-device',{detail:" + d + "}))", null);
            } catch (org.json.JSONException ignored) {
            }
        });
    }

    java.util.List<String> scanners() {
        return devices == null ? new java.util.ArrayList<>() : devices.scanners();
    }

    /** Tutup layar pelanggan bila layar itu dilepas. */
    boolean closeCustomerDisplay(int displayId) {
        if (customerDisplay != null && customerDisplay.isShowing() && customerDisplay.displayId() == displayId) {
            customerDisplay.dismiss();
            customerDisplay = null;
            return true;
        }
        return false;
    }

    @Override
    protected void onNewIntent(Intent intent) {
        super.onNewIntent(intent);
        handleUsbIntent(intent);
    }

    /** Printer USB dicolok saat aplikasi tertutup → Android membuka aplikasi ini lewat intent. */
    private void handleUsbIntent(Intent intent) {
        if (intent != null && android.hardware.usb.UsbManager.ACTION_USB_DEVICE_ATTACHED.equals(intent.getAction()) && devices != null) {
            devices.onUsbAttached(intent.getParcelableExtra(android.hardware.usb.UsbManager.EXTRA_DEVICE));
        }
    }

    /** Kirim hasil panggilan jembatan kembali ke halaman. */
    void callback(String id, String json) {
        if (id == null || !id.matches("\\d+")) return;
        runOnUiThread(() -> {
            if (web != null) web.evaluateJavascript("window.__martAndroidDone&&window.__martAndroidDone(" + id + "," + JSONObject.quote(json) + ")", null);
        });
    }

    // ---------------------------------------------------------------- siklus hidup

    @Override
    protected void onResume() {
        super.onResume();
        if (web == null) return;
        web.onResume();
        applyWindowPrefs();
        if (loadedRevision != prefs.revision()) loadKasir(); // pengaturan diubah → muat ulang
    }

    @Override
    protected void onPause() {
        super.onPause();
        if (web != null) web.onPause();
        CookieManager.getInstance().flush();
    }

    @Override
    protected void onSaveInstanceState(Bundle outState) {
        super.onSaveInstanceState(outState);
        if (web != null) web.saveState(outState);
    }

    /** Barcode dari pemindai kamera → halaman kasir (diproses seperti scan dari alat scanner). */
    @Override
    public void onNativeScan(String code) {
        runOnUiThread(() -> {
            if (web != null) web.evaluateJavascript("window.dispatchEvent(new CustomEvent('mart-native-scan',{detail:" + JSONObject.quote(code) + "}))", null);
        });
    }

    @Override
    protected void onDestroy() {
        if (devices != null) devices.stop();
        if (ScanActivity.receiver == this) ScanActivity.receiver = null;
        if (customerDisplay != null) customerDisplay.dismiss();
        if (web != null) web.destroy();
        super.onDestroy();
    }

    /** Tombol Kembali: tutup dulu jendela/menu yang terbuka di halaman kasir, baru mundur halaman, terakhir tawarkan keluar. */
    private static final String CLOSE_OVERLAY_JS = "(function(){var d=document.querySelector('[role=dialog][data-state=open],[role=alertdialog][data-state=open],[role=menu][data-state=open],[data-radix-popper-content-wrapper]');"
            + "if(!d)return 'none';var t=document.activeElement||document.body;t.dispatchEvent(new KeyboardEvent('keydown',{key:'Escape',code:'Escape',keyCode:27,bubbles:true,cancelable:true}));return 'closed';})()";

    @Override
    public void onBackPressed() {
        if (offlineView == null && web != null) {
            web.evaluateJavascript(CLOSE_OVERLAY_JS, v -> {
                if (v != null && v.contains("closed")) return;
                if (web.canGoBack()) web.goBack();
                else confirmExit();
            });
            return;
        }
        confirmExit();
    }

    private void confirmExit() {
        new AlertDialog.Builder(this)
                .setTitle("Tutup Aisyah Mart?")
                .setMessage("Transaksi yang belum dibayar tetap tersimpan di keranjang perangkat ini.")
                .setNegativeButton("Batal", null)
                .setPositiveButton("Tutup", (d, w) -> finish())
                .show();
    }

    /** window.print() dari halaman (mis. cetak laporan) → dialog cetak Android. */
    private final class PrintHook {
        @JavascriptInterface
        public void print() {
            runOnUiThread(() -> {
                android.print.PrintManager pm = (android.print.PrintManager) getSystemService(PRINT_SERVICE);
                if (pm != null && web != null) {
                    String job = getString(R.string.app_name);
                    pm.print(job, web.createPrintDocumentAdapter(job), null);
                }
            });
        }
    }
}
