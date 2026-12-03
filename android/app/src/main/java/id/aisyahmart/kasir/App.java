package id.aisyahmart.kasir;

import android.app.Application;
import android.webkit.WebView;

public class App extends Application {
    @Override
    public void onCreate() {
        super.onCreate();
        // wajib sebelum WebView pertama dibuat: agar struk bisa dirender utuh ke gambar untuk printer thermal
        WebView.enableSlowWholeDocumentDraw();
    }
}
