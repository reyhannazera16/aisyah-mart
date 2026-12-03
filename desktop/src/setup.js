const $ = (id) => document.getElementById(id);
const first = new URLSearchParams(location.search).get('first') === '1';
const fields = ['serverUrl', 'printerName', 'paper', 'copies', 'silentPrint', 'drawerEnabled', 'drawerPrinter', 'drawerOnCash', 'fullscreen', 'startWithWindows', 'zoom', 'customerDisplay', 'displayId', 'theme', 'scannerSerial', 'serialPort', 'baudRate', 'scannerHid'];

function msg(id, ok, text) {
  const el = $(id);
  el.className = `msg ${ok ? 'ok' : 'err'}`;
  el.textContent = text;
}

function collect() {
  const out = {};
  for (const f of fields) {
    const el = $(f);
    out[f] = el.type === 'checkbox' ? el.checked : el.value;
  }
  return out;
}

function fillPrinters(select, printers, value, emptyLabel) {
  select.innerHTML = '';
  const opt = (v, label) => {
    const o = document.createElement('option');
    o.value = v;
    o.textContent = label;
    select.appendChild(o);
  };
  opt('', emptyLabel);
  for (const p of printers) opt(p.name, `${p.displayName}${p.isDefault ? ' (default)' : ''}`);
  if (value && !printers.some((p) => p.name === value)) opt(value, `${value} (tidak terdeteksi)`);
  select.value = value || '';
}

async function save() {
  const res = await window.setup.save(collect());
  if (!res.ok) msg('saveMsg', false, res.error);
  return res;
}

async function init() {
  const s = await window.setup.get();
  const printers = await window.setup.printers();
  fillPrinters($('printerName'), printers, s.printerName, 'Otomatis (deteksi printer struk)');
  fillPrinters($('drawerPrinter'), printers, s.drawerPrinter, 'Sama dengan printer struk');
  const displays = await window.setup.displays();
  const sel = $('displayId');
  sel.innerHTML = '';
  for (const [v, label] of [['', 'Otomatis (monitor kedua)'], ...displays.map((d) => [d.id, d.label])]) {
    const o = document.createElement('option');
    o.value = v;
    o.textContent = label;
    sel.appendChild(o);
  }
  if (s.serialPort) addPort(s.serialPort, `${s.serialPort} (tersimpan)`);
  for (const f of fields) {
    const el = $(f);
    if (el.type === 'checkbox') el.checked = !!s[f];
    else el.value = String(s[f] ?? '');
  }
  $('version').textContent = s.version;
  if (first) {
    $('title').textContent = 'Selamat datang di Aisyah Mart';
    $('intro').textContent = 'Isi alamat server Aisyah Mart toko Anda, lalu tekan Simpan. Setelah itu login dengan akun kasir.';
    $('cancel').textContent = 'Keluar';
    $('serverUrl').focus();
  }
}

$('testConn').addEventListener('click', async () => {
  $('testConn').disabled = true;
  msg('connMsg', true, 'Menghubungi server…');
  const r = await window.setup.testConnection($('serverUrl').value);
  $('testConn').disabled = false;
  if (r.ok) $('serverUrl').value = r.url;
  msg('connMsg', r.ok, r.ok ? 'Terhubung ke server Aisyah Mart.' : r.error);
});

$('testPrint').addEventListener('click', async () => {
  $('testPrint').disabled = true;
  const saved = await save();
  if (saved.ok) {
    msg('printMsg', true, 'Mengirim ke printer…');
    const r = await window.setup.testPrint();
    msg('printMsg', r.ok, r.ok ? 'Struk tes terkirim ke printer.' : r.error);
  }
  $('testPrint').disabled = false;
});

$('testDrawer').addEventListener('click', async () => {
  $('testDrawer').disabled = true;
  const saved = await save();
  if (saved.ok) {
    const r = await window.setup.testDrawer();
    msg('drawerMsg', r.ok, r.ok ? 'Perintah buka laci terkirim.' : r.error);
  }
  $('testDrawer').disabled = false;
});

$('save').addEventListener('click', async () => {
  if (!$('serverUrl').value.trim()) return msg('saveMsg', false, 'Isi alamat server dulu.');
  $('save').disabled = true;
  const conn = await window.setup.testConnection($('serverUrl').value);
  if (!conn.ok) {
    $('save').disabled = false;
    return msg('saveMsg', false, conn.error);
  }
  $('serverUrl').value = conn.url;
  const r = await save();
  $('save').disabled = false;
  if (r.ok) {
    msg('saveMsg', true, 'Tersimpan.');
    setTimeout(() => window.setup.close(), 400);
  }
});

$('cancel').addEventListener('click', () => window.setup.close());

function addPort(name, label) {
  const sel = $('serialPort');
  if ([...sel.options].some((o) => o.value === name)) return;
  const o = document.createElement('option');
  o.value = name;
  o.textContent = label;
  sel.appendChild(o);
}
window.setup.onPorts((list) => {
  list.forEach((p) => addPort(p.name, p.label));
  $('findPorts').textContent = list.length ? `${list.length} port` : 'Tidak ada';
});
$('findPorts').addEventListener('click', () => {
  // daftar port diambil oleh aplikasi (tidak membuka port); hasil dikirim lewat setup:ports
  navigator.serial?.requestPort().catch(() => undefined);
});

init();
