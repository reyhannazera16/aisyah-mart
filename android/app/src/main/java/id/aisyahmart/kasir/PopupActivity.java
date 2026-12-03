package id.aisyahmart.kasir;

import android.annotation.SuppressLint;
import android.app.Activity;
import android.content.Intent;
import android.graphics.Color;
import android.net.Uri;
import android.os.Bundle;
import android.print.PrintManager;
import android.view.Gravity;
import android.view.ViewGroup;
import android.webkit.JavascriptInterface;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.Button;
import android.widget.LinearLayout;
import android.widget.TextView;

/** Jendela tambahan untuk halaman server yang dibuka dengan window.open (mis. cetak laporan). */
public class PopupActivity extends Activity {
    public static final String EXTRA_URL = "url";
    private WebView web;

    @SuppressLint({"SetJavaScriptEnabled", "AddJavascriptInterface"})
    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        Prefs prefs = new Prefs(this);
        String url = getIntent().getStringExtra(EXTRA_URL);
        if (url == null || prefs.origin() == null || !prefs.origin().equals(Prefs.originOf(url))) {
            finish();
            return;
        }
        LinearLayout root = new LinearLayout(this);
        root.setOrientation(LinearLayout.VERTICAL);
        root.setFitsSystemWindows(true);
        root.setBackgroundColor(Color.WHITE);

        LinearLayout bar = new LinearLayout(this);
        bar.setGravity(Gravity.CENTER_VERTICAL);
        bar.setPadding(24, 8, 8, 8);
        bar.setBackgroundColor(Color.parseColor("#F1F5F9"));
        TextView title = new TextView(this);
        title.setTextColor(Color.parseColor("#0F172A"));
        title.setSingleLine(true);
        title.setTextSize(15);
        bar.addView(title, new LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1));
        Button print = new Button(this);
        print.setText("Cetak");
        print.setAllCaps(false);
        print.setOnClickListener(v -> printPage());
        bar.addView(print);
        Button close = new Button(this);
        close.setText("Tutup");
        close.setAllCaps(false);
        close.setOnClickListener(v -> finish());
        bar.addView(close);
        root.addView(bar);

        web = new WebView(this);
        WebSettings s = web.getSettings();
        s.setJavaScriptEnabled(true);
        s.setDomStorageEnabled(true);
        s.setAllowFileAccess(false);
        s.setUseWideViewPort(true);
        s.setLoadWithOverviewMode(true);
        s.setBuiltInZoomControls(true);
        s.setDisplayZoomControls(false);
        web.addJavascriptInterface(new Object() {
            @JavascriptInterface
            public void print() {
                runOnUiThread(PopupActivity.this::printPage);
            }
        }, "MartPrint");
        web.setWebViewClient(new WebViewClient() {
            @Override
            public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
                if (prefs.origin().equals(Prefs.originOf(request.getUrl().toString()))) return false;
                startActivity(new Intent(Intent.ACTION_VIEW, request.getUrl()));
                return true;
            }

            @Override
            public void onPageFinished(WebView view, String u) {
                title.setText(view.getTitle());
                view.evaluateJavascript("window.print=function(){MartPrint.print()};", null);
            }
        });
        root.addView(web, new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, 0, 1));
        setContentView(root);
        web.loadUrl(Uri.parse(url).toString());
    }

    private void printPage() {
        PrintManager pm = (PrintManager) getSystemService(PRINT_SERVICE);
        if (pm != null && web != null) {
            String job = getString(R.string.app_name);
            pm.print(job, web.createPrintDocumentAdapter(job), null);
        }
    }

    @Override
    protected void onDestroy() {
        if (web != null) web.destroy();
        super.onDestroy();
    }
}
