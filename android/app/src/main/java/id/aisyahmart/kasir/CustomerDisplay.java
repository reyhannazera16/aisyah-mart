package id.aisyahmart.kasir;

import android.annotation.SuppressLint;
import android.app.Presentation;
import android.content.Context;
import android.os.Bundle;
import android.view.Display;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;

/** Layar pelanggan (halaman /pos/display) di layar kedua mesin kasir Android. */
public final class CustomerDisplay extends Presentation {
    private final String url;
    private WebView web;

    public CustomerDisplay(Context outer, Display display, String url) {
        super(outer, display);
        this.url = url;
    }

    @SuppressLint("SetJavaScriptEnabled")
    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        web = new WebView(getContext());
        WebSettings s = web.getSettings();
        s.setJavaScriptEnabled(true);
        s.setDomStorageEnabled(true);
        s.setMediaPlaybackRequiresUserGesture(false);
        web.setWebViewClient(new WebViewClient());
        setContentView(web);
        web.loadUrl(url);
    }

    public int displayId() {
        return getDisplay().getDisplayId();
    }

    @Override
    protected void onStop() {
        if (web != null) web.destroy();
        super.onStop();
    }
}
