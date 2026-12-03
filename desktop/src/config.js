// Pengaturan perangkat kasir disimpan lokal di folder data aplikasi (bukan di server):
// alamat server, printer struk, lebar kertas, laci kas, layar penuh, jalan saat Windows menyala.
const fs = require('node:fs');
const path = require('node:path');
const { app } = require('electron');

const DEFAULTS = {
  serverUrl: '',
  printerName: '', // kosong = otomatis: printer struk yang terdeteksi, atau printer default Windows
  paper: '80mm', // 58mm | 80mm
  copies: 1,
  silentPrint: true, // cetak langsung tanpa dialog
  drawerEnabled: false,
  drawerPrinter: '', // printer yang tersambung ke laci (biasanya sama dengan printer struk)
  drawerOnCash: true, // buka laci otomatis saat ada pembayaran tunai
  fullscreen: false,
  startWithWindows: false,
  zoom: 1,
  customerDisplay: 'auto', // auto = buka sendiri bila ada monitor kedua | on = selalu | off = tidak
  displayId: '', // id monitor untuk layar pelanggan (kosong = monitor kedua pertama)
  theme: 'light', // light | dark | system — bawaan terang
  scannerSerial: true, // scanner COM / USB virtual COM / Bluetooth SPP
  serialPort: '', // nama port (mis. COM3); kosong = semua port yang dicolok
  baudRate: 9600,
  scannerHid: true, // scanner USB HID POS
};

const file = () => path.join(app.getPath('userData'), 'settings.json');

/** localhost, IP jaringan lokal, atau domain .test/.local (server di toko, bukan internet). */
function isLocalHost(host) {
  return ['localhost', '127.0.0.1', '[::1]'].includes(host) || /^(10|192\.168|172\.(1[6-9]|2\d|3[01]))\./.test(host) || host.endsWith('.test') || host.endsWith('.local');
}

function load() {
  try {
    return { ...DEFAULTS, ...JSON.parse(fs.readFileSync(file(), 'utf8')) };
  } catch {
    return { ...DEFAULTS };
  }
}

/** Normalisasi & validasi; melempar Error berbahasa Indonesia bila tidak valid. */
function sanitize(input) {
  const s = { ...load(), ...input };
  let url = String(s.serverUrl || '').trim().replace(/\/+$/, '');
  if (url && !/^https?:\/\//i.test(url)) {
    // tanpa skema: server di jaringan lokal (localhost/LAN) memakai http, server internet memakai https
    const host = url.split(/[/:]/)[0];
    url = `${isLocalHost(host) ? 'http' : 'https'}://${url}`;
  }
  if (url) {
    let u;
    try {
      u = new URL(url);
    } catch {
      throw new Error('Alamat server tidak valid. Contoh: https://kasir.tokoanda.com');
    }
    if (u.protocol === 'http:' && !isLocalHost(u.hostname)) throw new Error('Server di internet wajib memakai https:// agar login & transaksi aman.');
    url = u.origin;
  }
  return {
    serverUrl: url,
    printerName: String(s.printerName || ''),
    paper: s.paper === '58mm' ? '58mm' : '80mm',
    copies: Math.min(5, Math.max(1, parseInt(s.copies, 10) || 1)),
    silentPrint: !!s.silentPrint,
    drawerEnabled: !!s.drawerEnabled,
    drawerPrinter: String(s.drawerPrinter || ''),
    drawerOnCash: !!s.drawerOnCash,
    fullscreen: !!s.fullscreen,
    startWithWindows: !!s.startWithWindows,
    zoom: Math.min(2, Math.max(0.5, Number(s.zoom) || 1)),
    customerDisplay: ['auto', 'on', 'off'].includes(s.customerDisplay) ? s.customerDisplay : s.customerDisplay === true ? 'on' : 'auto',
    displayId: String(s.displayId || ''),
    theme: ['light', 'dark', 'system'].includes(s.theme) ? s.theme : 'light',
    scannerSerial: s.scannerSerial !== false,
    serialPort: String(s.serialPort || '').slice(0, 60),
    baudRate: [1200, 2400, 4800, 9600, 19200, 38400, 57600, 115200].includes(Number(s.baudRate)) ? Number(s.baudRate) : 9600,
    scannerHid: s.scannerHid !== false,
  };
}

function save(input) {
  const s = sanitize(input);
  fs.mkdirSync(path.dirname(file()), { recursive: true });
  fs.writeFileSync(file(), JSON.stringify(s, null, 2));
  return s;
}

module.exports = { load, save, sanitize, DEFAULTS };
