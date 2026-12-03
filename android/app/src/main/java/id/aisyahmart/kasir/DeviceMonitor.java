package id.aisyahmart.kasir;

import android.Manifest;
import android.annotation.SuppressLint;
import android.bluetooth.BluetoothClass;
import android.bluetooth.BluetoothDevice;
import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.content.IntentFilter;
import android.content.pm.PackageManager;
import android.hardware.display.DisplayManager;
import android.hardware.input.InputManager;
import android.hardware.usb.UsbDevice;
import android.hardware.usb.UsbManager;
import android.os.Build;
import android.os.Handler;
import android.os.Looper;
import android.view.Display;
import android.view.InputDevice;

import java.util.HashMap;
import java.util.List;
import java.util.Map;
import java.util.regex.Pattern;

/**
 * Deteksi perangkat otomatis di aplikasi kasir Android:
 *  - layar kedua (mesin kasir dua layar / HDMI) → layar pelanggan dibuka sendiri;
 *  - printer Bluetooth yang sudah dipasangkan / baru tersambung → langsung dipakai;
 *  - printer USB (kabel OTG) → minta izin sekali lalu dipakai;
 *  - scanner (USB/Bluetooth mode keyboard) → kabar "scanner tersambung".
 * Setiap kejadian diteruskan ke halaman kasir sebagai pemberitahuan.
 */
final class DeviceMonitor implements DisplayManager.DisplayListener, InputManager.InputDeviceListener {
    private static final Pattern PRINTER_NAME = Pattern.compile("(?i)(print|pos|rpp|mtp|ptp|thermal|58|80|xp-|zj|pt-?2|sunmi|goojprt|panda|epson|star|bixolon|iware|eppos|blueprint)");

    private final MainActivity activity;
    private final Prefs prefs;
    private final Handler main = new Handler(Looper.getMainLooper());
    private final Map<Integer, String> keyboards = new HashMap<>();
    private boolean started;

    private final BroadcastReceiver system = new BroadcastReceiver() {
        @Override
        public void onReceive(Context c, Intent i) {
            String action = i.getAction();
            if (action == null) return;
            switch (action) {
                case BluetoothDevice.ACTION_ACL_CONNECTED -> onBluetooth(i.getParcelableExtra(BluetoothDevice.EXTRA_DEVICE), true);
                case BluetoothDevice.ACTION_ACL_DISCONNECTED -> onBluetooth(i.getParcelableExtra(BluetoothDevice.EXTRA_DEVICE), false);
                case UsbManager.ACTION_USB_DEVICE_ATTACHED -> onUsbAttached(i.getParcelableExtra(UsbManager.EXTRA_DEVICE));
                case UsbManager.ACTION_USB_DEVICE_DETACHED -> onUsbDetached(i.getParcelableExtra(UsbManager.EXTRA_DEVICE));
                default -> { }
            }
        }
    };

    private final BroadcastReceiver usbPermission = new BroadcastReceiver() {
        @Override
        public void onReceive(Context c, Intent i) {
            UsbDevice d = i.getParcelableExtra(UsbManager.EXTRA_DEVICE);
            if (i.getBooleanExtra(UsbManager.EXTRA_PERMISSION_GRANTED, false) && d != null) useUsb(d);
            else activity.deviceEvent("printer", "removed", "Izin printer USB ditolak", false);
        }
    };

    DeviceMonitor(MainActivity activity) {
        this.activity = activity;
        this.prefs = activity.prefs;
    }

    @SuppressLint({"UnspecifiedRegisterReceiverFlag", "WrongConstant"})
    void start() {
        if (started) return;
        started = true;
        DisplayManager dm = (DisplayManager) activity.getSystemService(Context.DISPLAY_SERVICE);
        if (dm != null) dm.registerDisplayListener(this, main);
        InputManager im = (InputManager) activity.getSystemService(Context.INPUT_SERVICE);
        if (im != null) {
            im.registerInputDeviceListener(this, main);
            for (int id : InputDevice.getDeviceIds()) {
                InputDevice d = InputDevice.getDevice(id);
                if (isExternalKeyboard(d)) keyboards.put(id, d.getName());
            }
        }
        IntentFilter f = new IntentFilter();
        f.addAction(BluetoothDevice.ACTION_ACL_CONNECTED);
        f.addAction(BluetoothDevice.ACTION_ACL_DISCONNECTED);
        f.addAction(UsbManager.ACTION_USB_DEVICE_ATTACHED);
        f.addAction(UsbManager.ACTION_USB_DEVICE_DETACHED);
        IntentFilter p = new IntentFilter(UsbPrinter.ACTION_PERMISSION);
        if (Build.VERSION.SDK_INT >= 33) {
            activity.registerReceiver(system, f, Context.RECEIVER_EXPORTED);
            activity.registerReceiver(usbPermission, p, Context.RECEIVER_NOT_EXPORTED);
        } else {
            activity.registerReceiver(system, f);
            activity.registerReceiver(usbPermission, p);
        }
        // izin "Perangkat terdekat" dibutuhkan untuk mengenali printer Bluetooth secara otomatis
        if (Build.VERSION.SDK_INT >= 31 && BluetoothPrinter.adapter(activity) != null
                && activity.checkSelfPermission(Manifest.permission.BLUETOOTH_CONNECT) != PackageManager.PERMISSION_GRANTED) {
            activity.requestPermissions(new String[]{Manifest.permission.BLUETOOTH_CONNECT}, MainActivity.REQ_BT);
        }
        scanPrinters(false);
    }

    void stop() {
        if (!started) return;
        started = false;
        DisplayManager dm = (DisplayManager) activity.getSystemService(Context.DISPLAY_SERVICE);
        if (dm != null) dm.unregisterDisplayListener(this);
        InputManager im = (InputManager) activity.getSystemService(Context.INPUT_SERVICE);
        if (im != null) im.unregisterInputDeviceListener(this);
        try {
            activity.unregisterReceiver(system);
            activity.unregisterReceiver(usbPermission);
        } catch (IllegalArgumentException ignored) {
        }
    }

    /** Dipanggil setelah halaman kasir tampil: buka layar pelanggan bila layar kedua sudah tersambung. */
    void pageReady() {
        if (!prefs.autoCustomerDisplay()) return;
        DisplayManager dm = (DisplayManager) activity.getSystemService(Context.DISPLAY_SERVICE);
        if (dm != null && dm.getDisplays(DisplayManager.DISPLAY_CATEGORY_PRESENTATION).length > 0) activity.openCustomerDisplay();
    }

    /** Cari printer yang sudah tersambung saat aplikasi dibuka. */
    void scanPrinters(boolean announce) {
        UsbDevice usb = UsbPrinter.find(activity);
        if (usb != null) {
            onUsbAttached(usb);
            return;
        }
        if (prefs.printModeExplicit() && Prefs.MODE_SYSTEM.equals(prefs.printMode())) return;
        if (Prefs.MODE_BLUETOOTH.equals(prefs.printMode()) && prefs.btAddress() != null) return;
        for (String[] d : BluetoothPrinter.bondedWithClass(activity)) {
            if (looksLikePrinter(d[0], Integer.parseInt(d[2]))) {
                prefs.edit().putString("print_mode", Prefs.MODE_BLUETOOTH).putString("bt_address", d[1]).putString("bt_name", d[0]).apply();
                activity.deviceEvent("printer", "added", d[0], true);
                return;
            }
        }
    }

    private static boolean looksLikePrinter(String name, int deviceClass) {
        return (deviceClass & 0x1F00) == BluetoothClass.Device.Major.IMAGING || (name != null && PRINTER_NAME.matcher(name).find());
    }

    @SuppressLint("MissingPermission")
    private void onBluetooth(BluetoothDevice d, boolean connected) {
        if (d == null || !BluetoothPrinter.hasPermission(activity)) return;
        String name = d.getName() == null ? d.getAddress() : d.getName();
        int cls = d.getBluetoothClass() == null ? 0 : d.getBluetoothClass().getDeviceClass();
        boolean mine = d.getAddress().equals(prefs.btAddress());
        if (!mine && !looksLikePrinter(name, cls)) {
            // bukan printer: kemungkinan scanner Bluetooth (dilaporkan lewat daftar keyboard)
            return;
        }
        if (connected && !mine && prefs.btAddress() == null && !(prefs.printModeExplicit() && Prefs.MODE_SYSTEM.equals(prefs.printMode()))) {
            prefs.edit().putString("print_mode", Prefs.MODE_BLUETOOTH).putString("bt_address", d.getAddress()).putString("bt_name", name).apply();
            mine = true;
        }
        activity.deviceEvent("printer", connected ? "added" : "removed", name, mine && Prefs.MODE_BLUETOOTH.equals(prefs.printMode()));
    }

    void onUsbAttached(UsbDevice d) {
        if (!UsbPrinter.isPrinter(d)) return;
        UsbManager m = UsbPrinter.manager(activity);
        if (m != null && m.hasPermission(d)) useUsb(d);
        else UsbPrinter.requestPermission(activity, d);
    }

    private void useUsb(UsbDevice d) {
        prefs.edit().putString("print_mode", Prefs.MODE_USB).putString("usb_name", UsbPrinter.name(d)).apply();
        activity.deviceEvent("printer", "added", UsbPrinter.name(d), true);
    }

    private void onUsbDetached(UsbDevice d) {
        if (!UsbPrinter.isPrinter(d)) return;
        activity.deviceEvent("printer", "removed", UsbPrinter.name(d), false);
        // kembali ke printer Bluetooth bila ada
        if (Prefs.MODE_USB.equals(prefs.printMode())) {
            prefs.edit().putString("print_mode", prefs.btAddress() != null ? Prefs.MODE_BLUETOOTH : Prefs.MODE_SYSTEM).apply();
        }
    }

    // ── layar kedua ──
    @Override
    public void onDisplayAdded(int displayId) {
        DisplayManager dm = (DisplayManager) activity.getSystemService(Context.DISPLAY_SERVICE);
        if (dm == null) return;
        for (Display d : dm.getDisplays(DisplayManager.DISPLAY_CATEGORY_PRESENTATION)) {
            if (d.getDisplayId() == displayId) {
                activity.deviceEvent("display", "added", d.getName(), true);
                if (prefs.autoCustomerDisplay()) main.postDelayed(activity::openCustomerDisplay, 800);
                return;
            }
        }
    }

    @Override
    public void onDisplayRemoved(int displayId) {
        if (activity.closeCustomerDisplay(displayId)) activity.deviceEvent("display", "removed", "", false);
    }

    @Override
    public void onDisplayChanged(int displayId) {
    }

    // ── scanner / keyboard eksternal ──
    private static boolean isExternalKeyboard(InputDevice d) {
        if (d == null || d.isVirtual()) return false;
        if ((d.getSources() & InputDevice.SOURCE_KEYBOARD) != InputDevice.SOURCE_KEYBOARD) return false;
        if (d.getKeyboardType() != InputDevice.KEYBOARD_TYPE_ALPHABETIC) return false;
        return Build.VERSION.SDK_INT < 29 || d.isExternal();
    }

    @Override
    public void onInputDeviceAdded(int deviceId) {
        InputDevice d = InputDevice.getDevice(deviceId);
        if (!isExternalKeyboard(d) || keyboards.containsKey(deviceId)) return;
        keyboards.put(deviceId, d.getName());
        activity.deviceEvent("scanner", "added", d.getName(), true);
    }

    @Override
    public void onInputDeviceRemoved(int deviceId) {
        String name = keyboards.remove(deviceId);
        if (name != null) activity.deviceEvent("scanner", "removed", name, false);
    }

    @Override
    public void onInputDeviceChanged(int deviceId) {
    }

    /** Daftar scanner/keyboard eksternal yang sedang tersambung (untuk panel perangkat). */
    List<String> scanners() {
        return new java.util.ArrayList<>(keyboards.values());
    }
}
