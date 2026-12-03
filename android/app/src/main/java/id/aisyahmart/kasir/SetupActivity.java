package id.aisyahmart.kasir;

import android.Manifest;
import android.app.Activity;
import android.app.AlertDialog;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.graphics.Color;
import android.os.Build;
import android.os.Bundle;
import android.print.PrintManager;
import android.view.View;
import android.view.inputmethod.EditorInfo;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.Button;
import android.widget.CheckBox;
import android.widget.EditText;
import android.widget.RadioButton;
import android.widget.RadioGroup;
import android.widget.TextView;
import android.widget.Toast;

import java.io.ByteArrayOutputStream;
import java.io.InputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.util.List;

/** Pengaturan perangkat: alamat server, printer struk (Bluetooth / dialog cetak), lebar kertas, laci kas. */
public class SetupActivity extends Activity {
    public static final String EXTRA_FIRST_RUN = "first_run";
    private static final int REQ_BT = 21;

    private Prefs prefs;
    private EditText serverUrl;
    private TextView connMsg, printMsg, btName;
    private RadioButton modeBluetooth, modeUsb, modeSystem, paper58, paper80;
    private CheckBox autoCut, drawerEnabled, drawerOnCash, keepAwake, fullscreen, autoDisplay;
    private View btBox;
    private String pickedAddress, pickedName;
    private boolean firstRun;
    private WebView testPrintView;

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        setContentView(R.layout.activity_setup);
        prefs = new Prefs(this);
        firstRun = getIntent().getBooleanExtra(EXTRA_FIRST_RUN, false) || prefs.server() == null;

        serverUrl = findViewById(R.id.serverUrl);
        connMsg = findViewById(R.id.connMsg);
        printMsg = findViewById(R.id.printMsg);
        btName = findViewById(R.id.btName);
        modeBluetooth = findViewById(R.id.modeBluetooth);
        modeSystem = findViewById(R.id.modeSystem);
        modeUsb = findViewById(R.id.modeUsb);
        autoDisplay = findViewById(R.id.autoDisplay);
        paper58 = findViewById(R.id.paper58);
        paper80 = findViewById(R.id.paper80);
        autoCut = findViewById(R.id.autoCut);
        drawerEnabled = findViewById(R.id.drawerEnabled);
        drawerOnCash = findViewById(R.id.drawerOnCash);
        keepAwake = findViewById(R.id.keepAwake);
        fullscreen = findViewById(R.id.fullscreen);
        btBox = findViewById(R.id.btBox);

        if (firstRun) {
            ((TextView) findViewById(R.id.title)).setText("Selamat datang di Aisyah Mart");
            ((TextView) findViewById(R.id.intro)).setText("Isi alamat server Aisyah Mart toko Anda, lalu tekan Simpan. Setelah itu login dengan akun kasir.");
        }
        ((TextView) findViewById(R.id.version)).setText("Aisyah Mart Kasir untuk Android · versi " + BuildConfig.VERSION_NAME);

        // isi dari pengaturan tersimpan
        if (prefs.server() != null) serverUrl.setText(prefs.server());
        boolean bt = Prefs.MODE_BLUETOOTH.equals(prefs.printMode());
        boolean usb = Prefs.MODE_USB.equals(prefs.printMode());
        modeBluetooth.setChecked(bt);
        modeUsb.setChecked(usb);
        modeSystem.setChecked(!bt && !usb);
        autoDisplay.setChecked(prefs.autoCustomerDisplay());
        pickedAddress = prefs.btAddress();
        pickedName = prefs.btName();
        btName.setText(pickedName == null ? "Belum dipilih" : pickedName);
        paper80.setChecked("80mm".equals(prefs.paper()));
        paper58.setChecked(!"80mm".equals(prefs.paper()));
        autoCut.setChecked(prefs.autoCut());
        drawerEnabled.setChecked(prefs.drawerEnabled());
        drawerOnCash.setChecked(prefs.drawerOnCash());
        keepAwake.setChecked(prefs.keepAwake());
        fullscreen.setChecked(prefs.fullscreen());
        updateVisibility();

        ((RadioGroup) findViewById(R.id.printMode)).setOnCheckedChangeListener((g, id) -> updateVisibility());
        drawerEnabled.setOnCheckedChangeListener((b, c) -> updateVisibility());
        serverUrl.setOnEditorActionListener((v, actionId, e) -> {
            if (actionId == EditorInfo.IME_ACTION_DONE) testConnection();
            return false;
        });
        findViewById(R.id.testConn).setOnClickListener(v -> testConnection());
        findViewById(R.id.pickPrinter).setOnClickListener(v -> pickPrinter());
        findViewById(R.id.testPrint).setOnClickListener(v -> testPrint());
        findViewById(R.id.save).setOnClickListener(v -> save());
    }

    private void updateVisibility() {
        btBox.setVisibility(modeSystem.isChecked() ? View.GONE : View.VISIBLE);
        findViewById(R.id.pickPrinter).setEnabled(modeBluetooth.isChecked());
        drawerOnCash.setEnabled(drawerEnabled.isChecked());
    }

    private void message(TextView view, boolean ok, String text) {
        view.setTextColor(ok ? Color.parseColor("#16A34A") : Color.parseColor("#DC2626"));
        view.setText(text);
    }

    // ---------------------------------------------------------------- server

    private void testConnection() {
        String url = Prefs.normalize(serverUrl.getText().toString());
        if (url == null) {
            message(connMsg, false, "Alamat server belum benar.");
            return;
        }
        connMsg.setTextColor(Color.parseColor("#64748B"));
        connMsg.setText("Menghubungi server…");
        new Thread(() -> {
            String err = check(url);
            runOnUiThread(() -> message(connMsg, err == null, err == null ? "Terhubung ke server Aisyah Mart." : err));
        }).start();
    }

    /** null = server Aisyah Mart menjawab. */
    private static String check(String base) {
        HttpURLConnection c = null;
        try {
            c = (HttpURLConnection) new URL(base + "/login").openConnection();
            c.setConnectTimeout(6000);
            c.setReadTimeout(8000);
            c.setInstanceFollowRedirects(true);
            int code = c.getResponseCode();
            if (code >= 500) return "Server menjawab dengan galat (" + code + ").";
            InputStream in = code >= 400 ? c.getErrorStream() : c.getInputStream();
            ByteArrayOutputStream buf = new ByteArrayOutputStream();
            byte[] b = new byte[8192];
            int n;
            while (in != null && (n = in.read(b)) > 0 && buf.size() < 400_000) buf.write(b, 0, n);
            String html = buf.toString("UTF-8");
            if (html.contains("csrf-token") || html.contains("data-page") || html.contains("Aisyah Mart")) return null;
            return "Server terhubung, tetapi sepertinya bukan server Aisyah Mart.";
        } catch (java.net.UnknownHostException e) {
            return "Alamat server tidak dikenal.";
        } catch (java.net.SocketTimeoutException e) {
            return "Server tidak menjawab. Pastikan satu jaringan Wi-Fi dengan server.";
        } catch (Exception e) {
            return "Tidak bisa terhubung: " + e.getMessage();
        } finally {
            if (c != null) c.disconnect();
        }
    }

    // ---------------------------------------------------------------- printer

    private void pickPrinter() {
        if (Build.VERSION.SDK_INT >= 31 && checkSelfPermission(Manifest.permission.BLUETOOTH_CONNECT) != PackageManager.PERMISSION_GRANTED) {
            requestPermissions(new String[]{Manifest.permission.BLUETOOTH_CONNECT}, REQ_BT);
            return;
        }
        if (BluetoothPrinter.adapter(this) == null) {
            message(printMsg, false, "Perangkat ini tidak punya Bluetooth.");
            return;
        }
        List<String[]> devices = BluetoothPrinter.bonded(this);
        if (devices.isEmpty()) {
            new AlertDialog.Builder(this)
                    .setTitle("Belum ada printer terpasang")
                    .setMessage("Nyalakan printer, lalu pasangkan (pair) di Pengaturan → Bluetooth Android. Setelah itu kembali ke sini.")
                    .setPositiveButton("Buka pengaturan Bluetooth", (d, w) -> startActivity(new Intent(android.provider.Settings.ACTION_BLUETOOTH_SETTINGS)))
                    .setNegativeButton("Tutup", null)
                    .show();
            return;
        }
        String[] labels = new String[devices.size()];
        for (int i = 0; i < devices.size(); i++) labels[i] = devices.get(i)[0] + "\n" + devices.get(i)[1];
        new AlertDialog.Builder(this)
                .setTitle("Pilih printer struk")
                .setItems(labels, (d, which) -> {
                    pickedName = devices.get(which)[0];
                    pickedAddress = devices.get(which)[1];
                    btName.setText(pickedName);
                    printMsg.setText("");
                })
                .show();
    }

    @Override
    public void onRequestPermissionsResult(int requestCode, String[] permissions, int[] grantResults) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults);
        if (requestCode == REQ_BT) {
            if (grantResults.length > 0 && grantResults[0] == PackageManager.PERMISSION_GRANTED) pickPrinter();
            else message(printMsg, false, "Izin \"Perangkat terdekat\" diperlukan untuk printer Bluetooth.");
        }
    }

    private void testPrint() {
        String sample = "AISYAH MART\nTes printer struk\n--------------------------------\nPrinter siap dipakai.\n" + new java.text.SimpleDateFormat("dd/MM/yyyy HH:mm", new java.util.Locale("id")).format(new java.util.Date()) + "\n";
        if (modeUsb.isChecked()) {
            printMsg.setTextColor(Color.parseColor("#64748B"));
            printMsg.setText("Mengirim ke printer USB…");
            final boolean cut = autoCut.isChecked();
            new Thread(() -> {
                String err = null;
                try {
                    UsbPrinter.send(this, EscPos.text(sample, cut));
                } catch (Exception e) {
                    err = e.getMessage();
                }
                String fe = err;
                runOnUiThread(() -> message(printMsg, fe == null, fe == null ? "Terkirim. Struk tes keluar dari printer USB?" : fe));
            }).start();
        } else if (modeBluetooth.isChecked()) {
            if (pickedAddress == null) {
                message(printMsg, false, "Pilih printer dulu.");
                return;
            }
            printMsg.setTextColor(Color.parseColor("#64748B"));
            printMsg.setText("Mengirim ke printer…");
            final String addr = pickedAddress;
            final boolean cut = autoCut.isChecked();
            final boolean drawer = drawerEnabled.isChecked();
            new Thread(() -> {
                String err = null;
                try {
                    byte[] text = EscPos.text(sample, cut);
                    BluetoothPrinter.send(this, addr, drawer ? concat(text, EscPos.DRAWER) : text);
                } catch (Exception e) {
                    err = e.getMessage();
                }
                String fe = err;
                runOnUiThread(() -> message(printMsg, fe == null, fe == null ? "Terkirim. Struk tes keluar dari printer?" + (drawer ? " Laci ikut terbuka?" : "") : fe));
            }).start();
        } else {
            testPrintView = new WebView(this);
            testPrintView.setWebViewClient(new WebViewClient() {
                @Override
                public void onPageFinished(WebView view, String url) {
                    PrintManager pm = (PrintManager) getSystemService(PRINT_SERVICE);
                    if (pm != null) pm.print("Tes printer", view.createPrintDocumentAdapter("Tes printer"), null);
                }
            });
            testPrintView.loadDataWithBaseURL(null, "<pre style='font:14px monospace'>" + sample + "</pre>", "text/html", "utf-8", null);
        }
    }

    private static byte[] concat(byte[] a, byte[] b) {
        byte[] out = new byte[a.length + b.length];
        System.arraycopy(a, 0, out, 0, a.length);
        System.arraycopy(b, 0, out, a.length, b.length);
        return out;
    }

    // ---------------------------------------------------------------- simpan

    private void save() {
        String url = Prefs.normalize(serverUrl.getText().toString());
        if (url == null) {
            message(connMsg, false, "Isi alamat server, mis. http://192.168.1.10:8000");
            serverUrl.requestFocus();
            return;
        }
        if (modeBluetooth.isChecked() && pickedAddress == null) {
            message(printMsg, false, "Pilih printer Bluetooth, atau pakai \"Dialog cetak Android\".");
            return;
        }
        prefs.edit()
                .putString("server_url", url)
                .putString("print_mode", modeBluetooth.isChecked() ? Prefs.MODE_BLUETOOTH : modeUsb.isChecked() ? Prefs.MODE_USB : Prefs.MODE_SYSTEM)
                .putBoolean("print_mode_explicit", true)
                .putBoolean("auto_customer_display", autoDisplay.isChecked())
                .putString("bt_address", pickedAddress)
                .putString("bt_name", pickedName)
                .putString("paper", paper80.isChecked() ? "80mm" : "58mm")
                .putBoolean("auto_cut", autoCut.isChecked())
                .putBoolean("drawer_enabled", drawerEnabled.isChecked())
                .putBoolean("drawer_on_cash", drawerOnCash.isChecked())
                .putBoolean("keep_awake", keepAwake.isChecked())
                .putBoolean("fullscreen", fullscreen.isChecked())
                .putInt("revision", url.equals(prefs.server()) ? prefs.revision() : prefs.revision() + 1) // ganti server → muat ulang kasir
                .apply();
        Toast.makeText(this, "Pengaturan disimpan.", Toast.LENGTH_SHORT).show();
        if (firstRun) startActivity(new Intent(this, MainActivity.class));
        finish();
    }

    @Override
    protected void onDestroy() {
        if (testPrintView != null) testPrintView.destroy();
        super.onDestroy();
    }
}
