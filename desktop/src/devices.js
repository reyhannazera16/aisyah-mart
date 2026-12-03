// Perangkat kasir: cetak struk langsung (tanpa dialog) & buka laci kas (perintah ESC/POS lewat printer).
const fs = require('node:fs');
const path = require('node:path');
const { execFile } = require('node:child_process');
const { app, BrowserWindow } = require('electron');

/** Cetak halaman struk dari server di jendela tersembunyi (memakai sesi login yang sama). */
function printReceipt(url, { session, printerName, silentPrint, copies, javascript = true }) {
  return new Promise((resolve) => {
    const win = new BrowserWindow({
      show: false,
      width: 420,
      height: 800,
      webPreferences: { session, contextIsolation: true, nodeIntegration: false, sandbox: true, javascript },
    });
    const done = (result) => {
      if (!win.isDestroyed()) win.destroy();
      resolve(result);
    };
    const timer = setTimeout(() => done({ ok: false, error: 'Struk tidak termuat dalam 20 detik. Periksa koneksi ke server.' }), 20000);
    win.webContents.once('did-fail-load', (_e, code, desc) => {
      clearTimeout(timer);
      done({ ok: false, error: `Gagal memuat struk (${desc || code}).` });
    });
    win.webContents.once('did-finish-load', () => {
      // beri waktu QR/gambar selesai digambar
      setTimeout(() => {
        clearTimeout(timer);
        win.webContents.print(
          { silent: silentPrint, deviceName: printerName || undefined, copies, printBackground: false, margins: { marginType: 'none' } },
          (success, reason) => done(success ? { ok: true } : { ok: false, error: reason === 'cancelled' ? 'Cetak dibatalkan.' : `Printer menolak: ${reason || 'tidak diketahui'}. Cek printer menyala & kertas.` }),
        );
      }, 400);
    });
    win.loadURL(url);
  });
}

// Skrip PowerShell yang mengirim byte mentah ke printer via winspool (tanpa modul native).
const RAW_PS1 = `param([string]$Printer, [string]$Hex)
$ErrorActionPreference = 'Stop'
Add-Type -TypeDefinition @"
using System; using System.Runtime.InteropServices;
public class MartRaw {
  [StructLayout(LayoutKind.Sequential, CharSet=CharSet.Unicode)] public class DOCINFO { public string pDocName; public string pOutputFile; public string pDataType; }
  [DllImport("winspool.drv", CharSet=CharSet.Unicode, SetLastError=true)] public static extern bool OpenPrinter(string n, out IntPtr h, IntPtr d);
  [DllImport("winspool.drv", SetLastError=true)] public static extern bool ClosePrinter(IntPtr h);
  [DllImport("winspool.drv", CharSet=CharSet.Unicode, SetLastError=true)] public static extern int StartDocPrinter(IntPtr h, int l, DOCINFO di);
  [DllImport("winspool.drv", SetLastError=true)] public static extern bool EndDocPrinter(IntPtr h);
  [DllImport("winspool.drv", SetLastError=true)] public static extern bool StartPagePrinter(IntPtr h);
  [DllImport("winspool.drv", SetLastError=true)] public static extern bool EndPagePrinter(IntPtr h);
  [DllImport("winspool.drv", SetLastError=true)] public static extern bool WritePrinter(IntPtr h, byte[] b, int c, out int w);
  public static void Send(string printer, byte[] data) {
    IntPtr h; if (!OpenPrinter(printer, out h, IntPtr.Zero)) throw new Exception("Printer tidak ditemukan: " + printer);
    try {
      var di = new DOCINFO(); di.pDocName = "Aisyah Mart - laci"; di.pDataType = "RAW";
      if (StartDocPrinter(h, 1, di) == 0) throw new Exception("StartDoc gagal");
      StartPagePrinter(h); int w; WritePrinter(h, data, data.Length, out w); EndPagePrinter(h); EndDocPrinter(h);
    } finally { ClosePrinter(h); }
  }
}
"@
$bytes = [byte[]]($Hex -split '(..)' | Where-Object { $_ } | ForEach-Object { [Convert]::ToByte($_, 16) })
[MartRaw]::Send($Printer, $bytes)
`;

/** Buka laci kas: kirim ESC p 0 25 250 (pin 2) lalu pin 5, ke printer yang tersambung ke laci. */
function openDrawer(printerName) {
  return new Promise((resolve) => {
    if (process.platform !== 'win32') return resolve({ ok: false, error: 'Buka laci otomatis saat ini hanya untuk Windows.' });
    if (!printerName) return resolve({ ok: false, error: 'Pilih printer yang tersambung ke laci kas di Pengaturan perangkat.' });
    const script = path.join(app.getPath('userData'), 'raw-print.ps1');
    try {
      fs.writeFileSync(script, RAW_PS1);
    } catch (e) {
      return resolve({ ok: false, error: `Tidak bisa menyiapkan perintah laci: ${e.message}` });
    }
    const hex = '1b700019fa' + '1b700119fa'; // pin 2 & pin 5 (laci berbeda merek memakai pin berbeda)
    execFile('powershell.exe', ['-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', script, '-Printer', printerName, '-Hex', hex], { windowsHide: true, timeout: 15000 }, (err, _out, stderr) => {
      if (err) return resolve({ ok: false, error: `Laci tidak terbuka: ${(stderr || err.message).toString().split('\n')[0].trim()}` });
      resolve({ ok: true });
    });
  });
}

module.exports = { printReceipt, openDrawer };
