const { contextBridge, ipcRenderer } = require('electron');

contextBridge.exposeInMainWorld('setup', {
  get: () => ipcRenderer.invoke('setup:get'),
  printers: () => ipcRenderer.invoke('setup:printers'),
  displays: () => ipcRenderer.invoke('setup:displays'),
  testConnection: (url) => ipcRenderer.invoke('setup:test-connection', String(url)),
  testPrint: () => ipcRenderer.invoke('setup:test-print'),
  testDrawer: () => ipcRenderer.invoke('setup:test-drawer'),
  save: (data) => ipcRenderer.invoke('setup:save', data),
  close: () => ipcRenderer.invoke('setup:close'),
  onPorts: (cb) => ipcRenderer.on('setup:ports', (_e, list) => cb(list)),
});
