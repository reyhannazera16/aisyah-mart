package id.aisyahmart.kasir;

import android.graphics.Bitmap;
import android.graphics.Color;

import java.io.ByteArrayOutputStream;
import java.nio.charset.Charset;

/** Perintah ESC/POS untuk printer thermal: gambar struk (raster), potong kertas, buka laci. */
public final class EscPos {
    private EscPos() {}

    public static final byte[] INIT = {0x1B, 0x40};
    /** Pulsa ke laci kas (pin 2) lewat port RJ11 printer. */
    public static final byte[] DRAWER = {0x1B, 0x70, 0x00, 0x19, (byte) 0xFA};
    public static final byte[] CUT = {0x1D, 0x56, 0x42, 0x00};

    /** Lebar area cetak dalam titik (203 dpi): 58 mm → 384, 80 mm → 576. */
    public static int dots(String paper) {
        return "80mm".equals(paper) ? 576 : 384;
    }

    /** Ubah gambar struk menjadi perintah raster GS v 0, dicicil per 128 baris agar buffer printer tidak penuh. */
    public static byte[] raster(Bitmap bmp, boolean cut) {
        int w = bmp.getWidth(), h = bmp.getHeight();
        int bytesPerRow = (w + 7) / 8;
        ByteArrayOutputStream out = new ByteArrayOutputStream(bytesPerRow * h + 64);
        out.write(INIT, 0, INIT.length);
        int[] row = new int[w];
        for (int y0 = 0; y0 < h; y0 += 128) {
            int rows = Math.min(128, h - y0);
            out.write(new byte[]{0x1D, 0x76, 0x30, 0x00, (byte) (bytesPerRow & 0xFF), (byte) ((bytesPerRow >> 8) & 0xFF), (byte) (rows & 0xFF), (byte) ((rows >> 8) & 0xFF)}, 0, 8);
            for (int y = y0; y < y0 + rows; y++) {
                bmp.getPixels(row, 0, w, 0, y, w, 1);
                for (int bx = 0; bx < bytesPerRow; bx++) {
                    int b = 0;
                    for (int bit = 0; bit < 8; bit++) {
                        int x = bx * 8 + bit;
                        if (x < w && dark(row[x])) b |= 0x80 >> bit;
                    }
                    out.write(b);
                }
            }
        }
        feedAndCut(out, cut);
        return out.toByteArray();
    }

    /** Struk teks sederhana (untuk tes printer). */
    public static byte[] text(String body, boolean cut) {
        ByteArrayOutputStream out = new ByteArrayOutputStream();
        out.write(INIT, 0, INIT.length);
        byte[] t = body.getBytes(Charset.forName("US-ASCII"));
        out.write(t, 0, t.length);
        feedAndCut(out, cut);
        return out.toByteArray();
    }

    private static void feedAndCut(ByteArrayOutputStream out, boolean cut) {
        out.write(new byte[]{0x1B, 0x64, 0x04}, 0, 3); // maju 4 baris agar struk bisa disobek
        if (cut) out.write(CUT, 0, CUT.length);
    }

    private static boolean dark(int c) {
        if (Color.alpha(c) < 128) return false;
        int lum = (Color.red(c) * 299 + Color.green(c) * 587 + Color.blue(c) * 114) / 1000;
        return lum < 160;
    }
}
