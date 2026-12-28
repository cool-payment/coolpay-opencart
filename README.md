# CoolPay untuk OpenCart

Ekstensi pembayaran resmi CoolPay untuk OpenCart 4.1, dari PT Hobicode Teknologi Indonesia. Pelanggan membayar pesanan dengan QRIS atau Virtual Account lewat popup CoolPay, tanpa meninggalkan toko Anda. Status pesanan diperbarui otomatis dari callback CoolPay, setelah tanda tangannya diperiksa.

## Kebutuhan

- OpenCart 4.1 (diuji di 4.1.0.4).
- PHP 8.0 atau lebih baru (kebutuhan OpenCart 4.1).
- Ekstensi PHP `json`.
- Ekstensi PHP `curl` (disarankan). Tanpa `curl`, ekstensi ini memakai stream PHP, yang butuh `openssl` dan `allow_url_fopen`.
- Mata uang Rupiah (IDR) aktif di toko.
- Akun CoolPay. Kunci API dan callback secret ada di Dashboard CoolPay, menu **Integrasi**.

## Pemasangan

1. Unduh `coolpay.ocmod.zip`. File ini sudah berisi library CoolPay PHP, jadi tidak perlu Composer. Nama file harus tetap `coolpay.ocmod.zip`.
2. Di admin, buka **Extensions > Installer**, tekan **Upload**, lalu pilih file zip itu. Setelah itu tekan tombol hijau **Install** di baris CoolPay.
3. Buka **Extensions > Extensions**, pilih jenis **Payments**, lalu tekan tombol hijau **Install** pada CoolPay. Setelah itu tekan **Edit** untuk mengisi pengaturan.

Ekstensi memasang file ke `extension/coolpay/`. Bahasa yang tersedia: Inggris (`en-gb`) dan Indonesia (`id-id`). Toko yang memakai bahasa Indonesia dengan kode `id-id` otomatis menampilkan teks CoolPay dalam bahasa Indonesia.

## Pengaturan

| Kolom | Keterangan |
|---|---|
| Status | Menampilkan CoolPay di checkout. Jika dimatikan, CoolPay disembunyikan di checkout, tetapi callback, halaman status, dan cron tetap berjalan untuk pesanan yang sudah menunggu pembayaran. |
| Mode | **Mode uji (sandbox)** atau **Live**. Toko hanya menerima pembayaran di mode yang dipilih. |
| Kunci rahasia sandbox, Rahasia callback sandbox | `cp_test_sk_...` dan `cp_test_whsec_...` dari Dashboard CoolPay, menu **Integrasi**. |
| Kunci rahasia live, Rahasia callback live | `cp_live_sk_...` dan `cp_live_whsec_...`. Boleh dikosongkan sampai akun Anda live. |
| Kode merchant | Hanya baca, misalnya `MRC-1234567`. Diisi dari callback sah yang pertama, dan dikosongkan lagi jika Anda menyimpan kunci baru. Jika callback berikutnya membawa kode lain, pembayaran tetap diproses dan halaman pengaturan menampilkan peringatan. Tanda tangan yang cocok sudah membuktikan callback itu milik toko ini. |
| Metode pembayaran | Terisi setelah Anda menekan **Tes koneksi**. Jika tidak ada yang dicentang, semua metode yang aktif di akun Anda ditawarkan. |
| Batas waktu pembayaran | Dalam detik. Bawaan 86400 (24 jam), paling sedikit 3600 (1 jam). |
| Awalan nomor pesanan | Bawaan `OC-`. Nomor pesanan di CoolPay adalah awalan + ID pesanan, misalnya `OC-12`. Panjangnya 1 sampai 20 karakter (huruf, angka, `-`, `_`). Tidak boleh diakhiri angka: `OC-1` + `23` akan sama dengan `OC-` + `123`. |
| Log debug | Mencatat setiap langkah di `coolpay.log`, di folder log OpenCart (bawaan `system/storage/logs/`). Kunci, secret, dan token sesi selalu disembunyikan. Log tidak berisi nama, email, atau nomor HP pelanggan. Error selalu dicatat, walau log debug mati. |
| Status pesanan | Status yang dipakai CoolPay: Menunggu pembayaran (status **Menunggu pembayaran CoolPay** yang dibuat saat pemasangan), Lunas (bawaan **Processing**), Dibatalkan (bawaan **Canceled**), Ditahan untuk diperiksa (bawaan **Failed**). |
| URL callback | Hanya baca. Salin ke **URL callback** di Dashboard CoolPay, menu **Integrasi**. |
| URL cek status (cron) | Hanya baca. **Wajib dipasang**, lihat bagian "Cron cek status". |

**Satu akun CoolPay untuk satu toko.** Toko kedua, atau salinan staging toko ini, perlu akun CoolPay sendiri, atau paling tidak awalan nomor pesanan sendiri. Jika tidak, kedua toko mengirim nomor pesanan yang sama (`OC-12`) ke satu akun, dan callback satu toko bisa sampai ke pesanan toko lain.

Halaman pengaturan menampilkan peringatan jika toko berjalan di alamat lain dari alamat saat sesi pembayaran pertamanya dibuat (misalnya salinan staging atau kloning). Menyimpan pengaturan tidak menghapus peringatan itu. Tekan **Tandai sudah diperiksa** di peringatan itu setelah:

- salinan itu memakai awalan nomor pesanan atau akun CoolPay sendiri, atau
- toko memang pindah ke alamat ini.

Hanya tombol itu yang mencatat alamat ini.

**Folder log.** Di pemasangan bawaan, folder `system/storage/` ada di dalam folder web. Akibatnya `coolpay.log` (seperti `error.log` milik OpenCart) bisa dibuka dari internet. Isinya tidak memuat secret. Tetap ikuti saran OpenCart di halaman admin untuk memindahkan folder storage ke luar folder web.

Kunci yang tersimpan tidak pernah ditampilkan utuh (hanya awalan dan 4 karakter terakhir). Kosongkan kolom untuk tetap memakai yang tersimpan. Mode tidak bisa dipindah ke Live sebelum pasangan kunci live diisi.

Kedua mode memakai **satu URL callback** yang sama di CoolPay, dan CoolPay mengirim callback secara berurutan. Karena itu ekstensi menyimpan kedua callback secret, supaya callback dari mode yang tidak aktif tetap bisa dibalas 200 dan antrean tidak tertahan (lihat "Callback").

Tombol **Tes koneksi** memanggil daftar metode pembayaran CoolPay dengan kunci rahasia mode yang dipilih (yang diisi, atau yang tersimpan). Hasilnya: mode dan jumlah metode aktif, atau pesan error yang jelas.

Alamat API dan alamat skrip popup hanya bisa diubah developer untuk pengujian, lewat konstanta atau variabel lingkungan `COOLPAY_API_BASE` dan `COOLPAY_JS_BASE` (bawaan `https://api.coolpay.id` dan `https://coolpay.id`).

- Alamat harus `https`. `http` hanya diterima untuk `localhost`, `127.0.0.1`, dan `[::1]`.
- Alamat yang tidak sesuai aturan itu diabaikan, dan ekstensi memakai alamat bawaan.

Contoh di `config.php` dan `admin/config.php`:

```php
define('COOLPAY_API_BASE', 'https://api-sandbox.contoh.id');
```

## Cara kerja

1. "Bayar dengan CoolPay" muncul di pilihan metode pembayaran jika mata uang keranjang IDR dan total (termasuk ongkos kirim, kupon, dan pajak) Rp 10.000 sampai Rp 100.000.000. Di langkah konfirmasi tampil keterangan "QRIS dan Virtual Account".
2. Saat pelanggan menekan **Konfirmasi pesanan**, pesanan mendapat status **Menunggu pembayaran CoolPay**, keranjang dikosongkan, dan pelanggan dibawa ke halaman pembayaran.
3. Halaman pembayaran membuat sesi checkout CoolPay. Sesi itu berisi:
   - nomor pesanan `OC-<ID>`,
   - nominal total pesanan dalam rupiah bulat,
   - ongkos kirim,
   - daftar barang (atau satu baris "Pesanan #<ID>" jika ada kupon, voucher, pajak ongkos kirim, atau biaya lain yang membuat baris tidak pas),
   - nama, email, dan nomor HP pelanggan.

   Sesi disimpan di pesanan.
   - Sesi dipakai lagi selama sisa waktunya paling sedikit 20 menit (QRIS butuh 15 menit). Jika kurang, ekstensi membuat sesi baru.
   - Setiap permintaan membawa `Idempotency-Key` `<nomor pesanan CoolPay>-<nominal>-<percobaan>`, misalnya `OC-12-60000-1`.
   - Klik ganda mendapat sesi yang sama. Sesi baru selalu memakai nomor percobaan berikutnya, karena untuk kunci yang sama CoolPay mengembalikan hasil yang sama selama 24 jam.
4. Popup CoolPay terbuka otomatis. Tombol **Bayar sekarang** membuka popup lagi jika pelanggan menutupnya.
5. Halaman konfirmasi menunggu status dari server, yaitu dari callback CoolPay atau dari cek status sesi ke CoolPay. `onSuccess` di browser tidak pernah dianggap bukti bayar.

Alamat halaman pembayaran dan konfirmasi memuat kunci acak per pesanan, jadi hanya pemilik link-nya yang bisa membukanya.

### Callback

URL callback menerima `POST` dari CoolPay:

- Tanda tangan `X-CoolPay-Signature` diperiksa pada body mentah, dengan setiap callback secret yang diisi (sandbox dan live). Secret yang cocok menentukan mode callback. Tidak ada yang cocok: balasan 401. Body bukan callback: 400.
- Callback dari mode yang tidak aktif dibalas 200 "ignored", dicatat di log, dan tidak mengubah pesanan. Hal yang sama berlaku jika tanda `sandbox` tidak sesuai dengan secret yang cocok. Pesanan hanya dilunasi oleh callback dari mode aktif.
- Pembayaran live yang sah tetapi tidak diproses diberi satu catatan di riwayat pesanan, apa pun alasannya: toko dalam mode sandbox, pesanan tidak pernah punya sesi live, atau pembayaran berasal dari link pembayaran atau kode bayar terbuka. Catatan itu berisi referensi dan nominal (sekali per referensi) supaya staf melihatnya. Status pesanan tidak berubah dan pesanan tidak pernah dibatalkan otomatis. Callback sandbox yang tidak diproses hanya dicatat di log.
- Callback dari link pembayaran atau kode bayar terbuka di akun yang sama (ada `payment_link_id`, atau `payment_type` bernilai `open`) dibalas 200 "not_checkout". Callback ini tidak pernah melunasi pesanan, apa pun `merchant_ref`-nya. Callback juga hanya diproses untuk pesanan yang pernah punya sesi checkout di mode callback itu.
- Pesanan dicari dari `merchant_ref`, persis sama termasuk huruf besar-kecil. Pesanan tidak dikenal atau sudah dihapus di admin: balas 200 dan catat di log.
- `merchant_code` tidak pernah membuat pembayaran diabaikan. Jika kodenya berbeda dari yang tercatat, ekstensi hanya mencatatnya di log dan menampilkan peringatan di halaman pengaturan.
- Balasan 5xx hanya untuk gangguan sementara yang bisa pulih (pesanan masih dikunci proses lain lebih dari 3 detik, error database), supaya CoolPay mengirim ulang. Error database tidak pernah dibalas 200, juga saat pesanan dicari atau pembayaran dicatat. Callback dibalas dari data yang tersimpan, tanpa memanggil API CoolPay.
- Pesanan harus dalam rupiah dan nominalnya harus sama dengan total pesanan. Jika tidak, pesanan dipindah ke status **Ditahan untuk diperiksa** (bawaan **Failed**) dan diberi catatan.
- Setiap pasangan (`reference`, `status`) hanya diproses sekali per pesanan. Callback yang dikirim ulang diabaikan.
- `payment.succeeded`: pesanan pindah ke status Lunas, dan referensi CoolPay menjadi ID transaksi pesanan. Stok dan kupon diproses OpenCart seperti metode pembayaran lain. Jika pembayaran baru masuk setelah pesanan dibatalkan, pesanan tetap dicatat lunas.
- `PAID` kedua dengan referensi lain untuk pesanan yang sudah lunas: riwayat pesanan diberi catatan **Pembayaran ganda**, dan statusnya tidak berubah. Kembalikan dana kelebihan secara manual.
- `payment.failed` dan `payment.expired` hanya berlaku untuk satu tagihan, bukan untuk seluruh pesanan. Pelanggan masih bisa memilih metode lain di sesi yang sama. Pesanan hanya diberi catatan, dan statusnya tidak berubah.
- Hanya cek status (lihat "Cron cek status") yang membatalkan pesanan, bukan callback. Pesanan dibatalkan jika:
  - semua sesi checkout-nya sudah berakhir tanpa pembayaran, atau
  - pesanan tidak pernah punya sesi sama sekali dan sudah berumur 48 jam.
- Aturan sesi berakhir:
  - Sesi berakhir jika CoolPay menyatakannya kedaluwarsa atau belum dibayar, dan waktu berakhir sesi itu (ditambah 2 menit) sudah lewat.
  - Jika CoolPay membalas "kedaluwarsa" sebelum waktu itu, sesi dibaca lagi pada cek berikutnya, karena pembayaran yang masuk terlambat masih bisa melunasi sesi.
  - Selama toko dalam mode sandbox, sesi live tidak pernah dianggap berakhir. Kunci sandbox tidak bisa membacanya, dan sesi itu bisa berisi uang sungguhan. Pesanannya tidak dibatalkan, dan diselesaikan setelah toko kembali ke mode live.
  - Sesi sandbox dari toko yang sudah live dianggap berakhir setelah waktunya lewat.
  - Sesi ditandai selesai hanya setelah pembayarannya tercatat. Jika sesi terbaca lunas tetapi pembayarannya gagal dicatat, sesi dibaca lagi pada cek berikutnya, dan pesanan tidak dibatalkan selama ada sesi seperti itu.
- Pesanan tanpa sesi (pelanggan pergi sebelum halaman pembayaran terbuka, atau sesi gagal dibuat, misalnya saat CoolPay tidak bisa dihubungi):
  - Pesanan itu dibatalkan tanpa membaca CoolPay, karena tanpa sesi tidak ada pembayaran yang bisa terjadi: token pembayaran baru diberikan setelah sesinya tersimpan.
  - Pesanan itu tidak dibatalkan dengan aturan ini jika halaman pembayaran sudah lebih dulu menyimpan sesi, jika ada sesi di mode apa pun, atau jika referensi pembayarannya sudah tercatat.
- Pembayaran dianggap tercatat hanya jika pesanan benar-benar berstatus lunas. Jika referensinya sudah tercatat tetapi perubahan status gagal (error database, atau ekstensi lain gagal di langkah itu), callback dibalas 5xx. Callback ulang atau cek status berikutnya menyelesaikannya, dengan satu catatan pembayaran dan tanpa pembayaran kedua. Pesanan seperti itu tetap diperiksa cron dan tidak pernah dibatalkan otomatis.
- Dua callback yang datang bersamaan untuk satu pesanan diproses bergiliran (kunci database per pesanan), dan referensi pembayaran dicatat secara atomik. Jadi satu pesanan tidak pernah dilunasi dua kali.
- Callback, cek status, dan cron tidak mengirim email. Perubahan status ditulis ke riwayat tanpa memberi tahu pelanggan. Email pesanan OpenCart (`mail/order`, `mail/order.alert`) hanya terkirim untuk pesanan baru atau jika pelanggan diberi tahu. Email pesanan baru terkirim sekali, saat pelanggan menekan tombol pesan.

Catatan CoolPay masuk ke riwayat pesanan tanpa memberi tahu pelanggan (hanya terlihat di admin). Tab **CoolPay** di halaman pesanan admin menampilkan sesi, referensi pembayaran, dan riwayat callback.

Saat **mode pemeliharaan** OpenCart aktif, toko membalas 503. Namun URL callback dan URL cek status (cron) CoolPay tetap berjalan.

- Saat dipasang, ekstensi mendaftarkan startup `coolpay` (**Extensions > Startup** di OpenCart 4.1, tabel `startup`). Startup ini mematikan mode pemeliharaan hanya untuk kedua alamat itu.
- Callback tetap diperiksa tanda tangannya dan cron tetap butuh token, jadi bagian toko yang lain tetap tertutup.
- Startup ini dihapus saat ekstensi dicopot. Jangan menonaktifkannya.

### Sesi checkout

Satu pesanan bisa punya beberapa sesi. Ekstensi menyimpan semuanya.

- Sesi baru dibuat jika sisa waktu sesi lama kurang dari 20 menit, tetapi tagihan di sesi lama tetap bisa dibayar sampai sesi itu berakhir.
- Sesi baru dibuat di CoolPay tanpa memegang kunci pesanan. Setelah itu sesi disimpan sambil memegang kunci pesanan, dan status pesanan dibaca ulang saat itu.
- Jika pesanan sudah tidak menunggu pembayaran (misalnya baru saja dibatalkan cron), sesi tetap disimpan tetapi tidak dibuka untuk pelanggan. Pelanggan melihat status pesanan yang sebenarnya.
- Sebelum mengganti sesi, ekstensi membaca sesi yang masih terbuka. Jika ternyata sudah dibayar, pembayaran itu dicatat dan pelanggan diarahkan ke halaman konfirmasi.

Ekstensi pindah ke nomor percobaan berikutnya jika:

- `Idempotency-Key` ditolak karena sudah dipakai untuk permintaan lain, atau
- CoolPay mengembalikan hasil lama berupa sesi yang sudah (hampir) berakhir.

Batasnya 5 kunci per permintaan. Nomor percobaan tersimpan di pesanan dan tidak pernah mulai dari awal lagi.

### Cron cek status

**Pasang cron ini.** Panggil **URL cek status (cron)** tiap 5 menit, misalnya:

```
*/5 * * * * curl -fsS 'https://toko-anda.id/index.php?route=extension/coolpay/payment/coolpay.cron&token=<token>' > /dev/null
```

URL ini memeriksa pesanan yang masih menunggu pembayaran lewat `GET /v1/checkout/sessions/{id}`:

- Pesanan diperiksa sampai 48 jam setelah sesi pembayaran terakhirnya berakhir. Hitungannya dari sesi, bukan dari hari pesanan dibuat, karena pelanggan bisa kembali ke halaman pembayaran kapan saja dan mendapat sesi baru.
- Yang diperiksa adalah setiap sesi pesanan yang belum diketahui akhirnya, paling sering sekali tiap 10 detik per pesanan.
- Pembayaran yang callback-nya tidak sampai (misalnya karena firewall) dicatat.
- Pesanan yang semua sesinya sudah berakhir tanpa pembayaran dibatalkan (aturannya di atas).
- Setelah itu, pesanan tanpa sesi sama sekali yang sudah berumur 48 jam dibatalkan tanpa membaca CoolPay, paling banyak 20 pesanan per jalan.
- Pesanan yang referensi pembayarannya sudah tercatat tetapi belum berstatus lunas tetap diperiksa sampai lunas, berapa pun umurnya.

Tanpa cron, pesanan yang tidak dibayar tidak pernah dibatalkan. Halaman pengaturan menampilkan peringatan jika cron belum pernah berjalan atau terakhir berjalan lebih dari satu jam lalu. Token acak dibuat saat ekstensi dipasang.

Halaman pembayaran dan konfirmasi juga memeriksa status selama pelanggan menunggu, tanpa percobaan ulang dan dengan timeout pendek. Halaman pembayaran memeriksa tiap 10 detik selama 15 menit pertama, lalu tiap menit, dan berhenti setelah 2 jam.

## Yang belum ada di versi 1.0

- **Refund belum didukung.** CoolPay belum punya API refund. Kembalikan dana secara manual dan ubah status pesanan sendiri.
- Mode live sudah didukung ekstensi, tetapi CoolPay masih menolak kunci live (403) sampai mode live dibuka untuk akun Anda.

## Menghapus ekstensi

Untuk sekadar menyembunyikan CoolPay di checkout, matikan **Status**. Copot ekstensi hanya jika tidak ada lagi pesanan yang menunggu pembayaran CoolPay. Mencopot ekstensi menghapus kunci, jadi callback pesanan itu ditolak.

Cara mencopot:

1. Copot CoolPay di **Extensions > Extensions > Payments**. OpenCart menghapus pengaturan dan kunci, dan ekstensi menghapus startup `coolpay`.
2. Jika perlu, hapus juga di **Extensions > Installer**.

Status **Menunggu pembayaran CoolPay** dan tabel `coolpay_order`, `coolpay_session`, serta `coolpay_event` sengaja tidak dihapus. Dengan begitu pesanan lama tetap menampilkan riwayatnya, dan callback pesanan lama tetap cocok jika ekstensi dipasang lagi. Hapus manual jika tidak diperlukan.

## Pakai AI?

Ekstensi ini dipasang tanpa coding. Kalau Anda mengubah toko dengan bantuan asisten AI coding seperti Claude Code, Codex, atau Cursor, pasang skill CoolPay di folder proyek Anda. Dengan skill ini, AI tahu cara kerja CoolPay dan tidak menulis ulang yang sudah dikerjakan ekstensi ini.

```bash
npx skills add cool-payment/skills
```

Panduan lengkap: [coolpay.id/docs/ai-coding](https://coolpay.id/docs/ai-coding).

## Pengembangan

```bash
composer install                 # memasang library CoolPay dari ../coolpay-php dan alat uji
composer test                    # PHPUnit: pembuatan sesi, idempotency, alur callback
composer compat                  # PHP_CodeSniffer: PSR-12 dan kompatibilitas PHP 8.0+
COMPOSER_BIN=/path/composer.phar bin/build-zip.sh   # menghasilkan dist/coolpay.ocmod.zip
```

Zip membawa library CoolPay PHP persis dari commit yang tercatat di `coolpay-php.commit`.

- Library diambil dengan `git archive`, bukan dari working tree. Jadi build ulang tidak pernah membawa kode library yang berbeda tanpa sengaja.
- Seluruh isi paket dibandingkan. Build berhenti jika ada file yang bertambah, hilang, atau berubah. Build juga berhenti jika `vendor/` berisi hal lain selain paket itu dan autoloader Composer.
- `../coolpay-php` boleh berada di commit yang lebih baru, tetapi harus memuat commit itu. Jika tidak, build berhenti.

Uji ujung ke ujung (Playwright) ada di folder `e2e/`. Uji ini butuh:

- toko OpenCart 4.1 yang berjalan (bawaan `http://localhost:8083`),
- stack dev CoolPay lokal,
- merchant sandbox.

File rahasia dibaca dari folder lab (`COOLPAY_LAB_DIR`). Jalankan berurutan:

```bash
cd e2e && npm ci && npx playwright test
```

Urutan uji:

- `00`: memasang zip lewat admin dan mengisi pengaturan.
- `01`: membayar dengan BCA Virtual Account.
- `02`: kupon dan ongkos kirim, dibayar dengan QRIS.
- `03`:
  - tagihan gagal hanya diberi catatan,
  - cron mengikuti pesanan menurut sesinya: pesanan berumur 49 jam dengan sesi yang masih berjalan tetap diperiksa, pesanan yang sesi terakhirnya berakhir lebih dari 48 jam lalu tidak,
  - pesanan dibatalkan setelah semua sesi berakhir.
- `04`: callback palsu, callback yang dikirim ulang, pesanan tidak dikenal, kode merchant lain, pesanan terhapus, pembayaran live di mode sandbox, link pembayaran, error database, salinan toko, perubahan status lunas yang gagal setelah pembayaran tercatat, mode pemeliharaan, dan pengaturan.
- `05`:
  - sesi dipakai lagi, diganti, dan semuanya dihitung, juga saat callback terblokir,
  - pembayaran pada pesanan berumur 49 jam ditemukan cron,
  - pembayaran yang referensinya sudah tercatat tetapi gagal ditandai lunas diselesaikan cron, walau sesinya berakhir lebih dari 48 jam lalu.
- `06`:
  - pesanan yang pembayarannya tidak pernah dimulai dibatalkan cron setelah berumur 48 jam, tanpa membaca CoolPay (juga saat CoolPay menolak permintaan toko),
  - tidak dibatalkan sebelum itu, jika ada sesi di mode apa pun atau referensi pembayaran yang tercatat, atau jika halaman pembayaran menyimpan sesi saat cron menunggu kunci pesanan.

## Lisensi

MIT. Hak cipta PT Hobicode Teknologi Indonesia. Lihat [LICENSE](LICENSE).
