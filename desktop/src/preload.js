// Jembatan aman antara halaman kasir (web) dan perangkat. Halaman hanya mendapat fungsi-fungsi ini,
// tanpa akses Node.js/berkas. Proses utama memeriksa lagi bahwa pemanggil adalah server kasir yang dikonfigurasi.
const { contextBridge, ipcRenderer } = require('electron');

contextBridge.exposeInMainWorld('martDesktop', {
  isDesktop: true,
  info: () => ipcRenderer.invoke('mart:info'),
  printReceipt: (url) => ipcRenderer.invoke('mart:print', String(url)),
  openDrawer: (reason) => ipcRenderer.invoke('mart:drawer', reason === 'cash' ? 'cash' : 'manual'),
  openSettings: () => ipcRenderer.invoke('mart:open-settings'),
  openCustomerDisplay: () => ipcRenderer.invoke('mart:open-display'),
  printHtml: (html) => ipcRenderer.invoke('mart:print-html', String(html)),
  scannerConfig: () => ipcRenderer.invoke('mart:scanner-config'),
  setTheme: (mode) => ipcRenderer.invoke('mart:set-theme', String(mode)),
  retry: () => ipcRenderer.invoke('mart:retry'),
  // kabar perangkat: printer/monitor dicolok atau dicabut
  onDevice: (cb) => {
    const fn = (_e, d) => cb(d);
    ipcRenderer.on('mart:device', fn);
    return () => ipcRenderer.removeListener('mart:device', fn);
  },
});
