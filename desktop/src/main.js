// Aisyah Mart — aplikasi kasir desktop yang membuka halaman kasir dari server Aisyah Mart.
// Semua data (produk, harga, stok, transaksi, login) tetap di server; aplikasi ini menambah
// kemampuan perangkat: cetak struk langsung ke printer, buka laci kas, layar penuh, dan layar offline.
const path = require('node:path');
const { app, BrowserWindow, ipcMain, shell, session: electronSession, net, Menu, dialog, screen, nativeTheme } = require('electron');
// Nama aplikasi berganti dari "Mart Kasir" → "Aisyah Mart": tetap pakai folder data lama bila ada,
// supaya alamat server, pengaturan printer, dan login kasir tidak hilang setelah update.
{
  const legacy = path.join(app.getPath('appData'), 'Mart Kasir');
  if (require('node:fs').existsSync(legacy)) app.setPath('userData', legacy);
}
const config = require('./config');
const devices = require('./devices');

const PARTITION = 'persist:mart-kasir';
let mainWindow = null;
let setupWindow = null;
let displayWindow = null;
let settings = null;

if (!app.requestSingleInstanceLock()) {
  app.quit();
}

function serverOrigin() {
  try {
    return settings.serverUrl ? new URL(settings.serverUrl).origin : null;
  } catch {
    return null;
  }
}

function isServerUrl(url) {
  try {
    return new URL(url).origin === serverOrigin();
  } catch {
    return false;
  }
}

/** IPC dari halaman: hanya halaman server kita (atau halaman lokal aplikasi) yang boleh memanggil perangkat. */
function trustedSender(event) {
  const url = event.senderFrame?.url || '';
  return isServerUrl(url) || url.startsWith('file://');
}

/** Tema aplikasi (terang bawaan): halaman lokal & web kasir mengikuti nativeTheme. */
function applyTheme() {
  nativeTheme.themeSource = settings.theme || 'light';
}
const bg = () => (nativeTheme.shouldUseDarkColors ? '#0b1220' : '#f8fafc');

/**
 * Izin perangkat untuk server kasir saja: kamera (scan barcode), scanner serial/COM, dan scanner USB HID POS.
 * Port serial dipilih otomatis (port yang diatur, atau semua port) tanpa dialog.
 */
function setupDevicePermissions(ses) {
  const fromServer = (url) => {
    try {
      return new URL(url).origin === serverOrigin();
    } catch {
      return false;
    }
  };
  ses.setPermissionRequestHandler((wc, permission, cb, details) => {
    if (permission === 'clipboard-sanitized-write') return cb(true);
    if (permission === 'media') return cb(fromServer(details.requestingUrl || wc.getURL()) && (details.mediaTypes || []).every((t) => t === 'video'));
    cb(false);
  });
  ses.setPermissionCheckHandler((_wc, permission, origin) => {
    if (permission === 'serial') return settings.scannerSerial && fromServer(origin);
    if (permission === 'hid') return settings.scannerHid && fromServer(origin);
    if (permission === 'media') return fromServer(origin);
    return true;
  });
  ses.setDevicePermissionHandler((details) => {
    if (!fromServer(details.origin)) return false;
    if (details.deviceType === 'serial') return settings.scannerSerial && (!settings.serialPort || details.device?.portName === settings.serialPort);
    if (details.deviceType === 'hid') return settings.scannerHid;
    return false;
  });
  ses.on('select-serial-port', (event, portList, _wc, cb) => {
    event.preventDefault();
    const pick = settings.serialPort ? portList.find((p) => p.portName === settings.serialPort) : portList[0];
    cb(settings.scannerSerial && pick ? pick.portId : '');
  });
  ses.on('select-hid-device', (event, details, cb) => {
    event.preventDefault();
    cb(settings.scannerHid && details.deviceList[0] ? details.deviceList[0].deviceId : '');
  });
}

function createMainWindow() {
  const ses = electronSession.fromPartition(PARTITION);
  ses.setUserAgent(`${ses.getUserAgent()} MartKasir/${app.getVersion()}`);
  setupDevicePermissions(ses);

  mainWindow = new BrowserWindow({
    width: 1366,
    height: 800,
    minWidth: 1024,
    minHeight: 640,
    show: false,
    title: 'Aisyah Mart',
    autoHideMenuBar: true,
    fullscreen: settings.fullscreen,
    backgroundColor: bg(),
    webPreferences: {
      partition: PARTITION,
      preload: path.join(__dirname, 'preload.js'),
      contextIsolation: true,
      nodeIntegration: false,
      sandbox: true,
      spellcheck: false,
    },
  });
  Menu.setApplicationMenu(null);
  mainWindow.once('ready-to-show', () => mainWindow.show());
  mainWindow.webContents.on('did-finish-load', () => mainWindow.webContents.setZoomFactor(settings.zoom));

  // navigasi hanya di dalam server; tautan lain dibuka di browser biasa
  mainWindow.webContents.on('will-navigate', (e, url) => {
    if (isServerUrl(url) || url.startsWith('file://')) return;
    e.preventDefault();
    if (/^https?:\/\//.test(url)) shell.openExternal(url);
  });
  mainWindow.webContents.setWindowOpenHandler(({ url }) => {
    if (isServerUrl(url)) {
      return { action: 'allow', overrideBrowserWindowOptions: { autoHideMenuBar: true, webPreferences: { partition: PARTITION, contextIsolation: true, sandbox: true } } };
    }
    if (/^https?:\/\//.test(url)) shell.openExternal(url);
    return { action: 'deny' };
  });

  // server tidak bisa dihubungi → layar offline dengan tombol coba lagi
  mainWindow.webContents.on('did-fail-load', (_e, code, desc, url, isMainFrame) => {
    if (!isMainFrame || code === -3 /* dibatalkan */ || url.startsWith('file://')) return;
    mainWindow.loadFile(path.join(__dirname, 'offline.html'), { query: { url, error: `${desc} (${code})` } });
  });

  mainWindow.webContents.on('before-input-event', (e, input) => {
    if (input.type !== 'keyDown') return;
    if (input.key === 'F11') {
      mainWindow.setFullScreen(!mainWindow.isFullScreen());
      e.preventDefault();
    } else if (input.key === 'F5' || (input.control && input.key.toLowerCase() === 'r')) {
      mainWindow.webContents.reload();
      e.preventDefault();
    } else if (input.control && input.shift && input.key.toLowerCase() === 's') {
      openSetup();
      e.preventDefault();
    } else if (input.control && input.shift && input.key.toLowerCase() === 'i' && !app.isPackaged) {
      mainWindow.webContents.toggleDevTools();
    }
  });

  mainWindow.on('close', (e) => {
    const choice = dialog.showMessageBoxSync(mainWindow, {
      type: 'question',
      buttons: ['Tutup aplikasi', 'Batal'],
      defaultId: 1,
      cancelId: 1,
      title: 'Tutup Aisyah Mart?',
      message: 'Tutup aplikasi kasir?',
      detail: 'Pastikan transaksi sudah selesai. Untuk mengakhiri shift, gunakan "Tutup kasir" di layar kasir.',
    });
    if (choice !== 0) e.preventDefault();
  });
  mainWindow.on('closed', () => {
    mainWindow = null;
    if (displayWindow) displayWindow.destroy();
  });

  mainWindow.loadURL(`${settings.serverUrl}/pos`);
  mainWindow.webContents.once('did-finish-load', () => {
    if (customerDisplayWanted()) openCustomerDisplay();
    watchPrinters();
  });
}

// ── Perangkat otomatis: monitor kedua & printer ──
const THERMAL = /(pos|thermal|receipt|struk|kasir|xp-?\d|tm-?[tu]\d|rp-?\d|gp-?\d|zj-?\d|58|80|epson tm|bixolon|star (tsp|mc)|sewoo|xprinter|eppos|iware|panda|blueprint)/i;
let knownPrinters = null;

/** Kirim kabar perangkat ke halaman kasir (muncul sebagai pemberitahuan kecil). */
function notifyDevice(detail) {
  if (mainWindow && !mainWindow.isDestroyed()) mainWindow.webContents.send('mart:device', detail);
}

/** Printer yang dipakai: pilihan di pengaturan bila ada; selain itu printer struk yang terdeteksi, lalu printer default. */
async function resolvePrinter(preferred) {
  const wc = (mainWindow || setupWindow)?.webContents;
  if (!wc) return preferred || undefined;
  const list = await wc.getPrintersAsync();
  if (preferred && list.some((p) => p.name === preferred)) return preferred;
  const thermal = list.find((p) => THERMAL.test(`${p.name} ${p.displayName || ''}`));
  return (thermal || list.find((p) => p.isDefault) || list[0])?.name;
}

async function watchPrinters() {
  if (!mainWindow || mainWindow.isDestroyed()) return;
  try {
    const list = (await mainWindow.webContents.getPrintersAsync()).map((p) => p.name);
    if (knownPrinters) {
      for (const name of list.filter((n) => !knownPrinters.includes(n))) {
        const used = await resolvePrinter(settings.printerName);
        notifyDevice({ kind: 'printer', action: 'added', name, used: used === name });
      }
      for (const name of knownPrinters.filter((n) => !list.includes(n))) notifyDevice({ kind: 'printer', action: 'removed', name });
    }
    knownPrinters = list;
  } catch {
    /* printer spooler sibuk — coba lagi nanti */
  }
}

function customerDisplayWanted() {
  const mode = settings.customerDisplay;
  return mode === 'on' || (mode === 'auto' && screen.getAllDisplays().length > 1);
}

function watchDisplays() {
  screen.on('display-added', (_e, d) => {
    if (settings.customerDisplay === 'off' || !mainWindow) return;
    notifyDevice({ kind: 'display', action: 'added', name: `${d.size.width}×${d.size.height}` });
    // tunggu Windows selesai menata ulang monitor
    setTimeout(() => {
      if (displayWindow) moveDisplayTo(d);
      else openCustomerDisplay();
    }, 1200);
  });
  screen.on('display-removed', (_e, d) => {
    notifyDevice({ kind: 'display', action: 'removed', name: `${d.size.width}×${d.size.height}` });
    if (displayWindow && settings.customerDisplay === 'auto' && screen.getAllDisplays().length < 2) displayWindow.close();
  });
}

function moveDisplayTo(d) {
  if (!displayWindow) return;
  displayWindow.setFullScreen(false);
  displayWindow.setBounds(d.bounds);
  displayWindow.setFullScreen(true);
}

/** Layar pelanggan di monitor kedua (layar penuh). Isi keranjang dikirim dari jendela kasir lewat BroadcastChannel. */
function openCustomerDisplay() {
  if (displayWindow) {
    displayWindow.focus();
    return { ok: true };
  }
  const displays = screen.getAllDisplays();
  const primary = screen.getPrimaryDisplay();
  const target = displays.find((d) => String(d.id) === settings.displayId) || displays.find((d) => d.id !== primary.id);
  const area = (target || primary).bounds;
  displayWindow = new BrowserWindow({
    x: area.x,
    y: area.y,
    width: target ? area.width : 1024,
    height: target ? area.height : 640,
    fullscreen: !!target,
    autoHideMenuBar: true,
    title: 'Layar pelanggan — Aisyah Mart',
    backgroundColor: bg(),
    webPreferences: { partition: PARTITION, contextIsolation: true, nodeIntegration: false, sandbox: true },
  });
  displayWindow.setMenu(null);
  displayWindow.webContents.on('will-navigate', (e, url) => !isServerUrl(url) && e.preventDefault());
  displayWindow.on('closed', () => (displayWindow = null));
  displayWindow.loadURL(`${settings.serverUrl}/pos/display`);
  return { ok: true, monitor: target ? 'kedua' : 'utama (tidak ada monitor kedua)' };
}

function openSetup(firstRun = false) {
  if (setupWindow) return setupWindow.focus();
  setupWindow = new BrowserWindow({
    width: 620,
    height: 760,
    resizable: true,
    parent: firstRun ? undefined : mainWindow || undefined,
    modal: !firstRun && !!mainWindow,
    title: 'Pengaturan perangkat — Aisyah Mart',
    autoHideMenuBar: true,
    backgroundColor: bg(),
    webPreferences: { preload: path.join(__dirname, 'setup-preload.js'), contextIsolation: true, nodeIntegration: false, sandbox: true },
  });
  setupWindow.setMenu(null);
  setupWindow.loadFile(path.join(__dirname, 'setup.html'), { query: { first: firstRun ? '1' : '0' } });
  setupWindow.on('closed', () => {
    setupWindow = null;
    if (firstRun && !mainWindow) {
      if (settings.serverUrl) createMainWindow();
      else app.quit();
    }
  });
}

function receiptUrl(url) {
  const u = new URL(url);
  u.searchParams.delete('autoprint');
  u.searchParams.set('paper', settings.paper);
  return u.toString();
}

// ── IPC: halaman kasir ──
ipcMain.handle('mart:info', async (e) => {
  if (!trustedSender(e)) return null;
  return { version: app.getVersion(), printer: (await resolvePrinter(settings.printerName)) || null, paper: settings.paper, drawerEnabled: settings.drawerEnabled, drawerOnCash: settings.drawerOnCash, serverUrl: settings.serverUrl };
});
ipcMain.handle('mart:print', async (e, url) => {
  if (!trustedSender(e)) return { ok: false, error: 'Akses ditolak.' };
  if (!isServerUrl(url)) return { ok: false, error: 'Alamat struk bukan dari server kasir.' };
  const printerName = await resolvePrinter(settings.printerName);
  if (!printerName) return { ok: false, error: 'Tidak ada printer terdeteksi. Colokkan/nyalakan printer struk.' };
  return devices.printReceipt(receiptUrl(url), { session: electronSession.fromPartition(PARTITION), printerName, silentPrint: settings.silentPrint, copies: settings.copies });
});
ipcMain.handle('mart:drawer', async (e, reason) => {
  if (!trustedSender(e)) return { ok: false, error: 'Akses ditolak.' };
  if (!settings.drawerEnabled) return { ok: false, error: 'Laci kas belum diaktifkan di Pengaturan perangkat.' };
  if (reason === 'cash' && !settings.drawerOnCash) return { ok: true, skipped: true };
  return devices.openDrawer(await resolvePrinter(settings.drawerPrinter || settings.printerName));
});
ipcMain.handle('mart:open-display', (e) => (trustedSender(e) ? openCustomerDisplay() : { ok: false, error: 'Akses ditolak.' }));
ipcMain.handle('mart:print-html', async (e, html) => {
  if (!trustedSender(e)) return { ok: false, error: 'Akses ditolak.' };
  // struk offline dibuat oleh halaman kasir; dicetak tanpa menjalankan skrip di dalamnya
  return devices.printReceipt(`data:text/html;charset=utf-8,${encodeURIComponent(String(html).slice(0, 200000))}`, {
    session: electronSession.defaultSession,
    printerName: await resolvePrinter(settings.printerName),
    silentPrint: settings.silentPrint,
    copies: settings.copies,
    javascript: false,
  });
});
ipcMain.handle('mart:scanner-config', (e) => (trustedSender(e) ? { serial: settings.scannerSerial, hid: settings.scannerHid, baudRate: settings.baudRate } : null));
ipcMain.handle('mart:set-theme', (e, mode) => {
  if (!trustedSender(e) || !['light', 'dark', 'system'].includes(mode)) return;
  settings = config.save({ ...settings, theme: mode });
  applyTheme();
});
ipcMain.handle('mart:open-settings', (e) => {
  if (trustedSender(e)) openSetup();
});
ipcMain.handle('mart:retry', (e) => {
  if (trustedSender(e) && mainWindow) mainWindow.loadURL(`${settings.serverUrl}/pos`);
});

// ── IPC: layar pengaturan (halaman lokal) ──
const setupOnly = (e) => (e.senderFrame?.url || '').startsWith('file://');
ipcMain.handle('setup:get', (e) => (setupOnly(e) ? { ...settings, version: app.getVersion() } : null));
ipcMain.handle('setup:printers', async (e) => {
  if (!setupOnly(e)) return [];
  const wc = (mainWindow || setupWindow).webContents;
  return (await wc.getPrintersAsync()).map((p) => ({ name: p.name, displayName: p.displayName || p.name, isDefault: !!p.isDefault }));
});
ipcMain.handle('setup:displays', (e) => {
  if (!setupOnly(e)) return [];
  const primary = screen.getPrimaryDisplay().id;
  return screen.getAllDisplays().map((d, i) => ({ id: String(d.id), label: `Monitor ${i + 1} — ${d.size.width}×${d.size.height}${d.id === primary ? ' (utama)' : ''}` }));
});
ipcMain.handle('setup:test-connection', async (e, url) => {
  if (!setupOnly(e)) return { ok: false };
  try {
    const clean = config.sanitize({ serverUrl: url }).serverUrl;
    if (!clean) return { ok: false, error: 'Isi alamat server.' };
    const res = await net.fetch(`${clean}/login`, { method: 'GET', redirect: 'follow', cache: 'no-store' });
    if (!res.ok) return { ok: false, error: `Server menjawab ${res.status}. Periksa alamatnya.` };
    const html = await res.text();
    if (!/Aisyah Mart|Mart BMS|csrf-token|data-page/i.test(html)) return { ok: false, error: 'Server terhubung, tetapi sepertinya bukan server Aisyah Mart.' };
    return { ok: true, url: clean };
  } catch (err) {
    return { ok: false, error: err.message.includes('Alamat') || err.message.includes('https') ? err.message : `Tidak bisa terhubung: ${err.message}` };
  }
});
ipcMain.handle('setup:test-print', async (e) => {
  if (!setupOnly(e)) return { ok: false };
  return devices.printReceipt(`file://${path.join(__dirname, 'test-receipt.html').replace(/\\/g, '/')}?paper=${settings.paper}`, {
    session: electronSession.defaultSession,
    printerName: await resolvePrinter(settings.printerName),
    silentPrint: settings.silentPrint,
    copies: 1,
  });
});
ipcMain.handle('setup:test-drawer', async (e) => {
  if (!setupOnly(e)) return { ok: false };
  return devices.openDrawer(await resolvePrinter(settings.drawerPrinter || settings.printerName));
});
ipcMain.handle('setup:save', (e, input) => {
  if (!setupOnly(e)) return { ok: false };
  try {
    const before = settings.serverUrl;
    settings = config.save(input);
    if (process.platform === 'win32' || process.platform === 'darwin') app.setLoginItemSettings({ openAtLogin: settings.startWithWindows });
    applyTheme();
    if (mainWindow) {
      mainWindow.setFullScreen(settings.fullscreen);
      mainWindow.webContents.setZoomFactor(settings.zoom);
      if (before !== settings.serverUrl) mainWindow.loadURL(`${settings.serverUrl}/pos`);
    }
    return { ok: true, settings };
  } catch (err) {
    return { ok: false, error: err.message };
  }
});
ipcMain.handle('setup:close', (e) => {
  if (setupOnly(e) && setupWindow) setupWindow.close();
});

app.on('second-instance', () => {
  const w = mainWindow || setupWindow;
  if (w) {
    if (w.isMinimized()) w.restore();
    w.focus();
  }
});

app.whenReady().then(() => {
  settings = config.load();
  applyTheme();
  // layar pengaturan (halaman lokal) boleh mendaftar port serial untuk dipilih; tidak membuka port
  electronSession.defaultSession.setPermissionCheckHandler((_wc, permission) => permission !== 'hid');
  electronSession.defaultSession.on('select-serial-port', (event, portList, wc, cb) => {
    event.preventDefault();
    wc.send('setup:ports', portList.map((p) => ({ name: p.portName, label: p.displayName ? `${p.portName} — ${p.displayName}` : p.portName })));
    cb('');
  });
  if (!settings.serverUrl) openSetup(true);
  else createMainWindow();
  watchDisplays();
  // printer dicolok/dicabut terdeteksi dalam beberapa detik
  setInterval(watchPrinters, 4000);
});

app.on('window-all-closed', () => app.quit());

// Sertifikat HTTPS yang tidak valid selalu ditolak (default Electron); tidak ada pengecualian.
