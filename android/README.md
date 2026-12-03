# Aisyah Mart â€” Aplikasi Kasir Android

Aplikasi kasir untuk HP/tablet Android yang membuka layar kasir dari server Aisyah Mart.
Fiturnya sama dengan aplikasi kasir desktop. Semua data tetap tersimpan di server.

- **File siap pasang:** `android/dist/AisyahMart-Kasir-1.2.0.apk` (Â± 280 KB, Android 7.0 ke atas). Update cukup dipasang di atas versi lama, pengaturan & login tetap.
- **Nama paket:** `id.aisyahmart.kasir`

## Cara pasang di HP/tablet kasir

1. Salin file APK ke HP, lewat kabel USB, WhatsApp, Google Drive, atau flashdisk OTG.
2. Buka file APK tersebut. Jika muncul peringatan, izinkan **Instal aplikasi tidak dikenal** untuk aplikasi pembuka file itu (misalnya File Manager).
3. Buka **Aisyah Mart**. Isi **Alamat server** dengan alamat yang sama seperti yang dibuka di browser komputer toko, misalnya `http://192.168.1.10:8000`.
4. Tekan **Tes koneksi** untuk memastikan HP bisa menghubungi server.
5. Tekan **Simpan & buka kasir**, lalu login dengan akun kasir.

HP harus tersambung ke **Wi-Fi yang sama** dengan server toko. Jika server diakses lewat internet, pakai alamat `https://`.

## Printer struk

Pilih di **Pengaturan perangkat**. Untuk membukanya, tekan ikon pengaturan di keranjang kasir.

| Mode | Cocok untuk | Cara kerja |
|---|---|---|
| **Printer thermal Bluetooth** | Printer struk 58 mm / 80 mm (ESC/POS) | Struk langsung tercetak tanpa dialog. Struk digambar persis seperti struk di web. |
| **Dialog cetak Android** | Printer Wi-Fi, atau printer yang memakai aplikasi layanan cetak | Muncul dialog cetak Android, lalu pilih printernya. |

Langkah memakai printer Bluetooth:

1. Pasangkan (pair) printer di Pengaturan â†’ Bluetooth Android.
2. Di aplikasi, pilih **Printer thermal Bluetooth** â†’ **Pilih printer**.
3. Pilih lebar kertas, lalu tekan **Tes cetak**.

Jika laci kas tersambung ke port RJ11 printer, centang **Laci kas tersambung ke printer**. Laci akan terbuka otomatis saat pembayaran tunai, dan bisa juga dibuka dari tombol laci di kasir.

## Fitur

- **Layar kasir lengkap:** scan barcode, keranjang, promo, poin member, tahan transaksi, kas masuk/keluar, riwayat & cetak ulang, dan tutup kasir.
- **Scanner:** scanner Bluetooth/USB-OTG yang bekerja seperti keyboard langsung bisa dipakai.
- **Scan kamera HP (bawaan aplikasi):** tekan tombol kamera di kasir. Pemindai terus terbuka; setiap barcode yang terbaca langsung masuk keranjang (bunyi bip + getar), ada tombol lampu kilat. Jalan juga di server `http://` (tidak butuh https). Format: EAN-13/8, UPC, Code 128/39/93, ITF, Codabar, QR, Data Matrix.
- **Semi-offline:** jika Wi-Fi putus sebentar, transaksi disimpan dulu di HP lalu dikirim otomatis saat tersambung lagi.
- **Layar pelanggan:** tampil di layar kedua pada mesin kasir Android dua layar.
- **Unduhan:** ekspor laporan (Excel/PDF) tersimpan ke folder Download.
- **Tampilan:** layar tetap menyala; ada pilihan layar penuh; tema terang/gelap mengikuti pengaturan di web.

## Membangun ulang APK (untuk pengembang)

Kebutuhan: Android Studio (JDK bawaannya) dan Android SDK 36. Satu-satunya library adalah ZXing core 3.5.3 (pembaca barcode).

```powershell
$env:JAVA_HOME = "C:\Program Files\Android\Android Studio\jbr"
cd android
.\gradlew.bat assembleRelease
# hasil: app\build\outputs\apk\release\AisyahMart-Kasir-<versi>-release.apk
```

Saat merilis versi baru, naikkan `versionCode` dan `versionName` di `app/build.gradle`.

> **Kunci tanda tangan:** file `android/aisyah-mart-kasir.jks` dan `android/keystore.properties` wajib **dicadangkan dan dirahasiakan**.
> Update APK berikutnya harus ditandatangani dengan kunci yang sama. Tanpa kunci ini, aplikasi lama harus dihapus dulu, dan data di HP (antrian offline, pengaturan printer) ikut hilang.
> Kedua file ini tidak ikut ke git (lihat `.gitignore`).

Jika Gradle gagal dengan pesan *Unable to establish loopback connection*, folder TEMP terlalu panjang. Pakai folder pendek, misalnya `$env:TEMP="C:\gtmp"; $env:TMP="C:\gtmp"`.
