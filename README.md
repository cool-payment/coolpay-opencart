# CoolPay untuk OpenCart

Ekstensi pembayaran resmi CoolPay untuk OpenCart 4.1 dari PT Hobicode Teknologi Indonesia. Pelanggan membayar pesanan dengan QRIS atau Virtual Account lewat jendela pembayaran (popup) CoolPay, tanpa meninggalkan toko Anda. Status pesanan diperbarui otomatis dari callback CoolPay yang tanda tangannya sudah diperiksa.

## Kebutuhan

- OpenCart 4.1 (sudah diuji di 4.1.0.4).
- PHP 8.0 atau lebih baru (kebutuhan OpenCart 4.1).
- Ekstensi PHP `json`. Ekstensi `curl` disarankan; tanpa `curl`, ekstensi memakai stream PHP (butuh `openssl` dan `allow_url_fopen`).
- Mata uang Rupiah (IDR) aktif di toko.
- Akun CoolPay. Kunci API dan rahasia callback ada di Dashboard CoolPay, menu Integrasi.

## Pemasangan

1. Unduh `coolpay.ocmod.zip` (sudah berisi library CoolPay PHP, tidak perlu Composer). Nama file harus tetap `coolpay.ocmod.zip`.
2. Di admin buka **Extensions > Installer**, tekan **Upload**, lalu pilih file zip itu. Tekan tombol hijau **Install** pada baris CoolPay.
3. Buka **Extensions > Extensions**, pilih jenis **Payments**, lalu tekan tombol hijau **Install** pada CoolPay dan tombol **Edit** untuk mengisi pengaturan.

Ekstensi memasang file ke `extension/coolpay/`. Bahasa yang disertakan: Inggris (`en-gb`) dan Indonesia (`id-id`). Toko yang memakai bahasa Indonesia dengan kode `id-id` otomatis menampilkan teks CoolPay dalam bahasa Indonesia.

## Pengaturan

| Kolom | Keterangan |
|---|---|
| Status | Menampilkan CoolPay di checkout. |
| Mode | **Mode uji (sandbox)** atau **Live**. Toko hanya menerima pembayaran di mode ini. |
| Kunci rahasia sandbox, Rahasia callback sandbox | `cp_test_sk_...` dan `cp_test_whsec_...` dari Dashboard CoolPay, menu Integrasi. |
| Kunci rahasia live, Rahasia callback live | `cp_live_sk_...` dan `cp_live_whsec_...`. Boleh dikosongkan sampai akun Anda live. |
| Kode merchant | Opsional, misalnya `MRC-1234567`. Callback dengan kode merchant lain diabaikan. Bila kosong, terisi otomatis dari callback sah yang pertama. |
| Metode pembayaran | Terisi setelah Anda menekan **Tes koneksi**. Tanpa centang, semua metode yang aktif di akun Anda ditawarkan. |
| Batas waktu pembayaran | Detik, bawaan 86400 (24 jam), paling sedikit 3600 (1 jam). |
| Awalan nomor pesanan | Bawaan `OC-`. Nomor pesanan di CoolPay menjadi awalan + ID pesanan, misalnya `OC-12`. Pakai awalan berbeda bila beberapa toko memakai satu akun CoolPay. |
| Log debug | Mencatat setiap langkah di `system/storage/logs/coolpay.log`. Kunci dan rahasia selalu disembunyikan. Galat selalu dicatat walau log debug mati. |
| Status pesanan | Menunggu pembayaran (status **Menunggu pembayaran CoolPay** yang dibuat saat pemasangan), Lunas (bawaan **Processing**), Dibatalkan (bawaan **Canceled**), Ditahan untuk diperiksa (bawaan **Failed**). |
| URL callback | Hanya dibaca. Salin ke Dashboard CoolPay, menu Integrasi, **URL callback**. |
| URL cek status (cron) | Hanya dibaca. Lihat bagian "Bila callback tidak sampai". |

Kunci yang tersimpan tidak pernah ditampilkan utuh (hanya awalan dan 4 karakter terakhir); kosongkan kolom untuk tetap memakai yang tersimpan. Mode tidak bisa dipindah ke Live sebelum pasangan kunci live diisi.

Kedua mode memakai **satu URL callback** yang sama di CoolPay, dan CoolPay mengirim callback secara berurutan. Karena itu ekstensi menyimpan kedua rahasia callback: callback dari mode yang tidak aktif tetap dijawab (200) supaya antrean callback tidak tertahan, tetapi tidak pernah mengubah pesanan.

Tombol **Tes koneksi** memanggil daftar metode pembayaran CoolPay dengan kunci rahasia mode yang dipilih (yang diisi, atau yang tersimpan), lalu menampilkan mode dan jumlah metode aktif, atau pesan galat yang jelas.

Alamat API dan alamat skrip popup hanya bisa diubah oleh developer untuk pengujian, lewat konstanta atau variabel lingkungan `COOLPAY_API_BASE` dan `COOLPAY_JS_BASE` (bawaan `https://api.coolpay.id` dan `https://coolpay.id`). Alamat harus `https`; `http` hanya diterima untuk `localhost`, `127.0.0.1`, dan `[::1]`. Alamat lain diabaikan dan ekstensi memakai alamat bawaan. Contoh di `config.php` dan `admin/config.php`:

```php
define('COOLPAY_API_BASE', 'https://api-sandbox.contoh.id');
```

## Cara kerja

1. "Bayar dengan CoolPay" muncul di pilihan metode pembayaran bila mata uang keranjang IDR dan total (termasuk ongkos kirim, kupon, dan pajak) Rp 10.000 sampai Rp 100.000.000. Di langkah konfirmasi tampil keterangan "QRIS dan Virtual Account".
2. Saat pelanggan menekan **Konfirmasi pesanan**, pesanan mendapat status **Menunggu pembayaran CoolPay**, keranjang dikosongkan, dan pelanggan dibawa ke halaman pembayaran.
3. Halaman pembayaran membuat sesi checkout CoolPay: nomor pesanan `OC-<ID>`, nominal total pesanan dalam rupiah bulat, ongkos kirim, daftar barang (atau satu baris "Pesanan #<ID>" bila ada kupon, voucher, pajak ongkos kirim, atau biaya lain yang membuat baris tidak pas), dan nama, email, serta nomor HP pelanggan. Sesi disimpan di pesanan dan dipakai lagi selama sisa waktunya paling sedikit 20 menit (QRIS butuh 15 menit). Bila kurang, ekstensi membuat sesi baru. Setiap permintaan membawa `Idempotency-Key` `<nomor pesanan CoolPay>-<nominal>-<percobaan>`, misalnya `OC-12-60000-1`: klik ganda mendapat sesi yang sama, dan sesi baru selalu memakai nomor percobaan berikutnya, karena CoolPay mengulang jawaban lama untuk kunci yang sama selama 24 jam.
4. Popup CoolPay terbuka otomatis. Tombol **Bayar sekarang** membuka popup lagi bila pelanggan menutupnya.
5. Halaman konfirmasi menunggu status dari server: callback CoolPay atau cek status sesi ke CoolPay. Kejadian `onSuccess` di browser tidak pernah dianggap bukti bayar.

Alamat halaman pembayaran dan konfirmasi memakai kunci acak per pesanan, jadi hanya pemilik tautan yang bisa membukanya.

### Callback

URL callback menerima `POST` dari CoolPay:

- Tanda tangan `X-CoolPay-Signature` diperiksa pada body mentah dengan setiap rahasia callback yang diisi (sandbox dan live). Rahasia yang cocok menentukan mode callback. Tidak ada yang cocok: jawaban 401. Body bukan callback: 400.
- Callback dari mode yang tidak aktif, atau yang tanda `sandbox`-nya tidak sama dengan rahasia yang cocok, dijawab 200 "ignored", dicatat di log, dan tidak mengubah pesanan. Pesanan hanya dilunasi oleh callback dari mode aktif.
- Pesanan dicari dari `merchant_ref`. Pesanan tidak dikenal: jawaban 200 dan dicatat di log.
- `merchant_code` (bila diisi) harus cocok; bila tidak, jawaban 200, dicatat di log, pesanan tidak berubah.
- Jawaban 5xx hanya untuk gangguan sementara di server toko, supaya CoolPay mengirim ulang.
- Nominal harus sama dengan total pesanan. Bila berbeda, pesanan dipindah ke status **Ditahan untuk diperiksa** (bawaan **Failed**) dan diberi catatan.
- Setiap pasangan (`reference`, `status`) hanya diproses sekali per pesanan. Callback yang dikirim ulang diabaikan.
- `payment.succeeded`: pesanan pindah ke status Lunas; referensi CoolPay menjadi ID transaksi pesanan. Stok dan kupon diproses OpenCart seperti metode pembayaran lain. Pembayaran yang terlambat untuk pesanan yang sudah dibatalkan tetap dicatat lunas.
- `PAID` kedua dengan referensi lain untuk pesanan yang sudah lunas: catatan **Pembayaran ganda** di riwayat pesanan, status tidak berubah. Kembalikan dana kelebihan secara manual.
- `payment.failed` dan `payment.expired` hanya membatalkan pesanan yang masih menunggu pembayaran, tidak pernah pesanan yang sudah lunas.
- Dua callback yang datang bersamaan untuk satu pesanan diproses bergiliran (kunci database per pesanan) dan referensi pembayaran dicatat secara atomik, jadi satu pesanan tidak pernah dilunasi dua kali.

Catatan CoolPay masuk ke riwayat pesanan tanpa memberi tahu pelanggan (hanya terlihat di admin). Tab **CoolPay** di halaman pesanan admin menampilkan sesi, referensi pembayaran, dan riwayat callback.

Saat **mode pemeliharaan** OpenCart aktif, OpenCart menjawab semua halaman toko, termasuk URL callback, dengan 503. CoolPay lalu mengirim ulang callback selama sekitar satu jam. Matikan mode pemeliharaan secepatnya agar callback berikutnya tidak tertahan.

### Bila callback tidak sampai

Bila firewall server memblokir callback, panggil **URL cek status (cron)** tiap 5 menit, misalnya:

```
*/5 * * * * curl -fsS 'https://toko-anda.id/index.php?route=extension/coolpay/payment/coolpay.cron&token=<token>' > /dev/null
```

URL ini memeriksa pesanan 48 jam terakhir yang masih menunggu pembayaran lewat `GET /v1/checkout/sessions/{id}`, paling sering sekali tiap 10 detik per pesanan. Token acak dibuat saat ekstensi dipasang.

## Yang belum ada di versi 1.0

- **Refund belum didukung.** CoolPay belum punya API refund. Kembalikan dana secara manual dan ubah status pesanan sendiri.
- Mode live sudah didukung ekstensi, tetapi CoolPay masih menolak kunci live (403) sampai mode live dibuka untuk akun Anda.

## Menghapus ekstensi

Copot CoolPay di **Extensions > Extensions > Payments** (OpenCart menghapus pengaturan dan kunci), lalu bila perlu hapus di **Extensions > Installer**. Status **Menunggu pembayaran CoolPay** dan tabel `coolpay_order` serta `coolpay_event` sengaja tidak dihapus agar pesanan lama tetap menampilkan riwayatnya dan callback pesanan lama tetap cocok bila ekstensi dipasang lagi; hapus manual bila tidak diperlukan.

## Pengembangan

```bash
composer install                 # library CoolPay dari ../coolpay-php dan alat uji
composer test                    # PHPUnit: pembuatan sesi, idempotency, alur callback
composer compat                  # PHP_CodeSniffer: PSR-12 dan kompatibilitas PHP 8.0+
COMPOSER_BIN=/path/composer.phar bin/build-zip.sh   # dist/coolpay.ocmod.zip
```

Uji ujung ke ujung (Playwright) ada di folder `e2e/`. Uji ini butuh toko OpenCart 4.1 yang berjalan (bawaan `http://localhost:8083`), stack dev CoolPay lokal, dan merchant sandbox; berkas rahasia dibaca dari folder lab (`COOLPAY_LAB_DIR`). Jalankan berurutan:

```bash
cd e2e && npm ci && npx playwright test
```

Urutan uji: `00` memasang zip lewat admin dan mengisi pengaturan, `01` membayar dengan BCA Virtual Account, `02` kupon dan ongkos kirim dibayar dengan QRIS, `03` tagihan gagal membatalkan pesanan, `04` callback palsu, ulang, dan tidak dikenal, `05` sesi diperbarui saat sisa waktunya kurang dari 20 menit.

## Lisensi

MIT. Hak cipta PT Hobicode Teknologi Indonesia. Lihat [LICENSE](LICENSE).
