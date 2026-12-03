package id.aisyahmart.kasir;

import android.app.Activity;
import android.app.PendingIntent;
import android.content.Context;
import android.content.Intent;
import android.hardware.usb.UsbConstants;
import android.hardware.usb.UsbDevice;
import android.hardware.usb.UsbDeviceConnection;
import android.hardware.usb.UsbEndpoint;
import android.hardware.usb.UsbInterface;
import android.hardware.usb.UsbManager;
import android.os.Build;

import java.io.IOException;

/** Printer struk USB lewat kabel OTG: dikenali otomatis saat dicolok, struk dikirim sebagai ESC/POS. */
public final class UsbPrinter {
    public static final String ACTION_PERMISSION = "id.aisyahmart.kasir.USB_PERMISSION";
    // produsen printer struk umum yang memakai kelas USB "vendor" (bukan kelas printer)
    private static final int[] VENDORS = {0x0416, 0x0483, 0x04b8, 0x0519, 0x0fe6, 0x154f, 0x1fc9, 0x28e9, 0x0dd4, 0x1504, 0x2730, 0x20d1, 0x1a86, 0x6868, 0x1659};

    private UsbPrinter() {}

    static UsbManager manager(Context c) {
        return (UsbManager) c.getSystemService(Context.USB_SERVICE);
    }

    public static boolean isPrinter(UsbDevice d) {
        if (d == null) return false;
        for (int i = 0; i < d.getInterfaceCount(); i++) {
            if (d.getInterface(i).getInterfaceClass() == UsbConstants.USB_CLASS_PRINTER) return true;
        }
        for (int v : VENDORS) if (d.getVendorId() == v && outEndpoint(d) != null) return true;
        return false;
    }

    public static UsbDevice find(Context c) {
        UsbManager m = manager(c);
        if (m == null) return null;
        for (UsbDevice d : m.getDeviceList().values()) if (isPrinter(d)) return d;
        return null;
    }

    public static String name(UsbDevice d) {
        String n = Build.VERSION.SDK_INT >= 21 ? d.getProductName() : null;
        return n == null || n.isEmpty() ? "Printer USB" : n;
    }

    /** Minta izin memakai printer (Android menampilkan dialog sekali; bisa dicentang "selalu"). */
    public static void requestPermission(Activity a, UsbDevice d) {
        UsbManager m = manager(a);
        if (m == null || m.hasPermission(d)) return;
        int flags = Build.VERSION.SDK_INT >= 31 ? PendingIntent.FLAG_MUTABLE : 0;
        PendingIntent pi = PendingIntent.getBroadcast(a, 0, new Intent(ACTION_PERMISSION).setPackage(a.getPackageName()), flags);
        m.requestPermission(d, pi);
    }

    private static Object[] outEndpoint(UsbDevice d) {
        for (int i = 0; i < d.getInterfaceCount(); i++) {
            UsbInterface intf = d.getInterface(i);
            for (int e = 0; e < intf.getEndpointCount(); e++) {
                UsbEndpoint ep = intf.getEndpoint(e);
                if (ep.getType() == UsbConstants.USB_ENDPOINT_XFER_BULK && ep.getDirection() == UsbConstants.USB_DIR_OUT) return new Object[]{intf, ep};
            }
        }
        return null;
    }

    /** Kirim data (thread latar). */
    public static void send(Context c, byte[] data) throws IOException {
        UsbManager m = manager(c);
        UsbDevice d = find(c);
        if (m == null || d == null) throw new IOException("Printer USB tidak terdeteksi. Colokkan printer dengan kabel OTG.");
        if (!m.hasPermission(d)) throw new IOException("Izin printer USB belum diberikan. Cabut lalu colok lagi printernya, lalu pilih Izinkan.");
        Object[] io = outEndpoint(d);
        if (io == null) throw new IOException("Printer USB tidak punya jalur kirim data.");
        UsbInterface intf = (UsbInterface) io[0];
        UsbEndpoint ep = (UsbEndpoint) io[1];
        UsbDeviceConnection conn = m.openDevice(d);
        if (conn == null) throw new IOException("Printer USB tidak bisa dibuka.");
        try {
            conn.claimInterface(intf, true);
            for (int off = 0; off < data.length; off += 4096) {
                int len = Math.min(4096, data.length - off);
                if (conn.bulkTransfer(ep, data, off, len, 8000) < 0) throw new IOException("Pengiriman ke printer USB gagal. Periksa kabel & kertas.");
            }
        } finally {
            conn.releaseInterface(intf);
            conn.close();
        }
    }
}
