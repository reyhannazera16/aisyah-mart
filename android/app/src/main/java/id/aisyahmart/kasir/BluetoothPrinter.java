package id.aisyahmart.kasir;

import android.Manifest;
import android.annotation.SuppressLint;
import android.bluetooth.BluetoothAdapter;
import android.bluetooth.BluetoothDevice;
import android.bluetooth.BluetoothManager;
import android.bluetooth.BluetoothSocket;
import android.content.Context;
import android.content.pm.PackageManager;
import android.os.Build;

import java.io.IOException;
import java.io.OutputStream;
import java.util.ArrayList;
import java.util.List;
import java.util.UUID;

/** Kirim data mentah ESC/POS ke printer thermal Bluetooth (profil Serial Port / SPP). */
public final class BluetoothPrinter {
    private static final UUID SPP = UUID.fromString("00001101-0000-1000-8000-00805F9B34FB");
    private static final Object LOCK = new Object();

    private BluetoothPrinter() {}

    public static boolean hasPermission(Context c) {
        return Build.VERSION.SDK_INT < 31 || c.checkSelfPermission(Manifest.permission.BLUETOOTH_CONNECT) == PackageManager.PERMISSION_GRANTED;
    }

    static BluetoothAdapter adapter(Context c) {
        BluetoothManager m = (BluetoothManager) c.getSystemService(Context.BLUETOOTH_SERVICE);
        return m == null ? null : m.getAdapter();
    }

    /** Perangkat Bluetooth yang sudah dipasangkan: [nama, alamat]. */
    @SuppressLint("MissingPermission")
    public static List<String[]> bonded(Context c) {
        List<String[]> out = new ArrayList<>();
        BluetoothAdapter a = adapter(c);
        if (a == null || !hasPermission(c)) return out;
        for (BluetoothDevice d : a.getBondedDevices()) {
            String name = d.getName();
            out.add(new String[]{name == null || name.isEmpty() ? d.getAddress() : name, d.getAddress()});
        }
        return out;
    }

    /** Perangkat terpasang beserta kelasnya: [nama, alamat, kelas]. */
    @SuppressLint("MissingPermission")
    public static List<String[]> bondedWithClass(Context c) {
        List<String[]> out = new ArrayList<>();
        BluetoothAdapter a = adapter(c);
        if (a == null || !hasPermission(c)) return out;
        for (BluetoothDevice d : a.getBondedDevices()) {
            String name = d.getName();
            int cls = d.getBluetoothClass() == null ? 0 : d.getBluetoothClass().getDeviceClass();
            out.add(new String[]{name == null || name.isEmpty() ? d.getAddress() : name, d.getAddress(), String.valueOf(cls)});
        }
        return out;
    }

    /** Kirim data (dipanggil di thread latar). Melempar IOException dengan pesan yang bisa ditampilkan ke kasir. */
    @SuppressLint("MissingPermission")
    public static void send(Context c, String address, byte[] data) throws IOException {
        if (address == null) throw new IOException("Printer Bluetooth belum dipilih di Pengaturan perangkat.");
        if (!hasPermission(c)) throw new IOException("Izin \"Perangkat terdekat\" belum diberikan. Buka Pengaturan perangkat lalu pilih printer lagi.");
        BluetoothAdapter a = adapter(c);
        if (a == null) throw new IOException("Perangkat ini tidak punya Bluetooth.");
        if (!a.isEnabled()) throw new IOException("Bluetooth mati. Nyalakan Bluetooth lalu coba lagi.");
        synchronized (LOCK) { // satu pekerjaan cetak dalam satu waktu
            BluetoothDevice d = a.getRemoteDevice(address);
            try { a.cancelDiscovery(); } catch (SecurityException ignored) { }
            BluetoothSocket s = null;
            try {
                try {
                    s = d.createRfcommSocketToServiceRecord(SPP);
                    s.connect();
                } catch (IOException first) {
                    closeQuietly(s);
                    s = d.createInsecureRfcommSocketToServiceRecord(SPP);
                    s.connect();
                }
                OutputStream out = s.getOutputStream();
                // dicicil: printer murah sering kehilangan data bila dikirim sekaligus
                for (int i = 0; i < data.length; i += 512) {
                    out.write(data, i, Math.min(512, data.length - i));
                    out.flush();
                    sleep(15);
                }
                sleep(400);
            } catch (IOException e) {
                throw new IOException("Tidak bisa terhubung ke printer " + (d.getName() == null ? address : d.getName()) + ". Pastikan printer menyala dan dekat.", e);
            } finally {
                closeQuietly(s);
            }
        }
    }

    private static void closeQuietly(BluetoothSocket s) {
        if (s == null) return;
        try { s.close(); } catch (IOException ignored) { }
    }

    private static void sleep(long ms) {
        try { Thread.sleep(ms); } catch (InterruptedException ignored) { Thread.currentThread().interrupt(); }
    }
}
