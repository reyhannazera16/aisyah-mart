# Aisyah Mart (kasir desktop) — aplikasi desktop

Aplikasi kasir Windows yang terhubung ke server **Aisyah Mart**. Layar kasirnya adalah halaman kasir yang sama dengan web (`/pos`), sehingga produk, harga, promo, stok, sesi kasir, dan laporan selalu sinkron dengan server. Aplikasi menambah kemampuan yang tidak bisa dilakukan browser:

| Fitur | Keterangan |
|---|---|
| Cetak struk langsung | Struk dari server dicetak ke printer thermal tanpa dialog (58/80 mm, jumlah salinan). |
| Laci kas | Laci terbuka otomatis saat ada pembayaran tunai, plus tombol buka laci manual (tercatat di Log Audit sebagai "Laci kas dibuka manual"). |
| Layar penuh | Mode kios untuk komputer kasir (F11). |
| Semi-offline | Saat internet putus di tengah shift, kasir tetap bisa scan & menerima pembayaran (tunai/non-tunai) memakai katalog yang tersimpan di perangkat; transaksi dikirim otomatis saat online (tidak dobel). Struk offline dicetak dari perangkat. |
| Layar pelanggan | Monitor kedua menampilkan daftar belanja, total, dan kembalian (otomatis atau tombol "Layar pelanggan"). |
| Semua jenis scanner | Mode keyboard (USB kabel, wireless 2.4 GHz, Bluetooth HID) terbaca otomatis walau kursor tidak di kolom scan; serial/COM (RS-232, USB virtual COM, Bluetooth SPP) & USB HID POS tersambung otomatis; kamera/webcam lewat tombol Kamera. Atur port & baud di Pengaturan perangkat → Scanner barcode. |
| Tema | Terang (bawaan), Gelap, atau Ikuti Windows — dari tombol tema di layar kasir atau Pengaturan perangkat. |
| Responsif | Tampilan kasir menyesuaikan monitor besar, laptop, tablet, hingga HP (keranjang jadi panel bawah di layar kecil). |
| Koneksi terputus saat membuka aplikasi | Layar "Tidak terhubung" dengan coba-ulang otomatis tiap 15 detik. |
| Aman | Hanya membuka server yang dikonfigurasi; link lain dibuka di browser. Server internet wajib `https://`. Halaman web tidak punya akses ke file komputer. |

## Pemasangan di komputer kasir

1. Jalankan `Aisyah Mart Setup 1.2.0.exe` (dari folder `desktop/dist`).
2. Saat pertama dibuka, isi **alamat server** (alamat yang sama dengan yang dibuka di browser, mis. `https://kasir.tokoanda.com`) → **Simpan**.
3. Login dengan akun kasir. Aplikasi langsung membuka layar kasir.
4. Buka **Pengaturan perangkat** (ikon ⚙ di layar kasir, atau `Ctrl+Shift+S`):
   - pilih printer struk & lebar kertas → **Simpan & cetak tes**;
   - bila laci kas tersambung ke printer (kabel RJ11), centang **Laci kas** → **Simpan & buka laci**;
   - opsional: layar penuh, buka otomatis saat Windows menyala, ukuran tampilan.

Pengaturan disimpan per komputer di `%APPDATA%\Aisyah Mart (kasir desktop)\settings.json`.

### Catatan printer & laci
- Gunakan driver printer thermal resmi (Xprinter, Epson TM, dll.) dan set ukuran kertas 58/80 mm di driver.
- Laci dibuka dengan perintah ESC/POS standar (`ESC p`) ke pin 2 dan pin 5. Bila laci tidak terbuka, cek kabel laci ke port "Cash Drawer" printer, atau aktifkan opsi "Open cash drawer" di pengaturan driver printer.

## Pintasan
`Ctrl+Shift+S` pengaturan perangkat · `F11` layar penuh · `F5` muat ulang.
Kasir: `F2` scan · `F4` pelanggan · `F6` tunda transaksi · `F7` antrian tertunda · `F8` riwayat & cetak ulang · `F9` bayar.

## Fitur kasir (setara Bee POS)
Terminal kasir per cabang · tunda/antrian transaksi · kas masuk/keluar shift · riwayat shift + cetak ulang + retur · poin member · barcode timbangan · nomor seri · harga grosir/level · promo · pembulatan · multi pembayaran · setoran buta · cetak struk · laci kas · layar pelanggan · semi-offline.

## Untuk pengembang

```bash
cd desktop
npm install
npm start            # jalankan dari sumber
npm run dist         # buat installer Windows → dist/Aisyah Mart Setup x.y.z.exe
```

- `src/main.js` — jendela utama, keamanan navigasi, IPC perangkat.
- `src/preload.js` — API `window.martDesktop` (info, printReceipt, openDrawer, openSettings) yang dipakai `resources/js/lib/desktop.ts` di web.
- `src/devices.js` — cetak tersembunyi & perintah laci (PowerShell + winspool, tanpa modul native).
- `src/setup.html` — layar pengaturan perangkat; `src/offline.html` — layar tidak terhubung.
- Halaman web mendeteksi aplikasi lewat `window.martDesktop`; di browser biasa semua tetap berjalan seperti sebelumnya.

## Installer 1.4.0

- `dist/Aisyah Mart Setup 1.4.0.exe` — installer biasa (per pengguna, bisa pilih folder).
- `dist/Aisyah Mart 1.4.0.msi` — untuk dipasang massal oleh IT (per komputer, `msiexec /i "Aisyah Mart 1.4.0.msi" /qn`).
- Bangun ulang: `npm run dist` (keduanya), `npm run dist:exe`, atau `npm run dist:msi`.

Baru di 1.4.0: printer struk dipilih otomatis (printer thermal yang terdeteksi, atau default Windows) dan kabar saat printer dicolok/dicabut; layar pelanggan **otomatis** muncul saat monitor kedua dicolok dan tertutup saat dicabut (Pengaturan perangkat › Tampilkan layar pelanggan: Otomatis/Selalu/Tidak).
