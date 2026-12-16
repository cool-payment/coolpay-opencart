<?php
// CoolPay for OpenCart: admin strings (Bahasa Indonesia).
// Heading
$_['heading_title']                 = 'CoolPay';

// Text
$_['text_extension']                = 'Ekstensi';
$_['text_edit']                     = 'Pengaturan CoolPay';
$_['text_coolpay']                  = '<a href="https://coolpay.id" target="_blank" rel="noopener"><img src="../extension/coolpay/catalog/view/image/coolpay.png" alt="CoolPay" title="CoolPay" style="height: 25px;"/></a>';
$_['text_success']                  = 'Pengaturan disimpan.';
$_['text_mode_sandbox']             = 'Mode uji (sandbox)';
$_['text_mode_live']                = 'Live';
$_['text_active_mode']              = 'Mode aktif: %s. Callback dari mode lain tetap dijawab, tetapi tidak pernah mengubah pesanan.';
$_['text_not_configured']           = 'Isi kunci rahasia dan rahasia callback untuk mode aktif (%s) dari Dashboard CoolPay, menu Integrasi, agar CoolPay muncul di checkout.';
$_['text_saved_key']                = 'Tersimpan: %s. Kosongkan untuk tetap memakai yang tersimpan.';
$_['text_connected']                = 'Terhubung ke CoolPay. Mode: %s. Metode pembayaran aktif: %d.';
$_['text_not_active']               = 'tidak aktif di akun Anda';
$_['text_awaiting_status']          = 'Menunggu pembayaran CoolPay';
$_['text_keys']                     = 'Kunci';
$_['text_payment']                  = 'Pembayaran';
$_['text_order_statuses']           = 'Status pesanan';
$_['text_urls']                     = 'Alamat untuk Dashboard CoolPay';
$_['text_order_panel']              = 'Pembayaran CoolPay';
$_['text_merchant_ref']             = 'Nomor pesanan di CoolPay';
$_['text_amount']                   = 'Nominal';
$_['text_paid_reference']           = 'Referensi pembayaran';
$_['text_held_payment']             = 'Pembayaran ditahan';
$_['text_session']                  = 'Sesi checkout';
$_['text_until']                    = 'berlaku sampai';
$_['text_events']                   = 'Riwayat pembayaran';
$_['text_none']                     = '-';

// Entry
$_['entry_status']                  = 'Status';
$_['entry_mode']                    = 'Mode';
$_['entry_test_secret_key']         = 'Kunci rahasia sandbox';
$_['entry_test_callback_secret']    = 'Rahasia callback sandbox';
$_['entry_live_secret_key']         = 'Kunci rahasia live';
$_['entry_live_callback_secret']    = 'Rahasia callback live';
$_['entry_merchant_code']           = 'Kode merchant';
$_['entry_methods']                 = 'Metode pembayaran';
$_['entry_session_ttl']             = 'Batas waktu pembayaran (detik)';
$_['entry_prefix']                  = 'Awalan nomor pesanan';
$_['entry_awaiting_status']         = 'Menunggu pembayaran';
$_['entry_paid_status']             = 'Lunas';
$_['entry_cancelled_status']        = 'Dibatalkan (pembayaran gagal atau kedaluwarsa)';
$_['entry_hold_status']             = 'Ditahan untuk diperiksa (nominal tidak sama)';
$_['entry_debug']                   = 'Log debug';
$_['entry_sort_order']              = 'Urutan';
$_['entry_callback_url']            = 'URL callback';
$_['entry_cron_url']                = 'URL cek status (cron)';
$_['entry_time']                    = 'Waktu';
$_['entry_reference']               = 'Referensi';
$_['entry_event_status']            = 'Status';
$_['entry_source']                  = 'Sumber';
$_['entry_result']                  = 'Hasil';

// Help
$_['help_mode']                     = 'Toko hanya menerima pembayaran di mode ini. Kedua mode memakai URL callback yang sama, dan callback dari mode lain dijawab lalu diabaikan.';
$_['help_test_secret_key']          = 'Kunci API sandbox dari Dashboard CoolPay, menu Integrasi. Jangan dibagikan.';
$_['help_live_secret_key']          = 'Kunci API live dari Dashboard CoolPay, menu Integrasi. Boleh dikosongkan sampai akun Anda live.';
$_['help_callback_secret']          = 'Dipakai untuk memastikan callback pembayaran benar dari CoolPay.';
$_['help_merchant_code']            = 'Opsional, misalnya MRC-1234567. Callback untuk kode merchant lain diabaikan. Terisi otomatis dari callback sah yang pertama.';
$_['help_methods_empty']            = 'Tekan Tes koneksi untuk memuat metode di akun Anda. Tanpa pilihan, semua metode yang aktif ditawarkan.';
$_['help_methods']                  = 'Biarkan semua tidak dicentang untuk menawarkan semua metode yang aktif di akun Anda.';
$_['help_session_ttl']              = 'Lama waktu pelanggan untuk membayar. Bawaan %d (24 jam), paling sedikit %d (1 jam).';
$_['help_prefix']                   = 'Dikirim ke CoolPay di depan ID pesanan, misalnya OC-12. Pakai awalan berbeda untuk tiap toko yang memakai akun CoolPay yang sama.';
$_['help_statuses']                 = 'CoolPay memindahkan pesanan ke status ini. Status menunggu pembayaran dibuat saat ekstensi dipasang.';
$_['help_debug']                    = 'Mencatat setiap langkah CoolPay di system/storage/logs/coolpay.log. Kunci dan rahasia selalu disembunyikan. Galat selalu dicatat.';
$_['help_callback_url']             = 'Isi URL ini di Dashboard CoolPay, menu Integrasi, URL callback. CoolPay mengirim hasil pembayaran ke sana.';
$_['help_cron_url']                 = 'Opsional. Bila firewall server memblokir callback, panggil URL ini tiap 5 menit dari cron. URL ini memeriksa pesanan 48 jam terakhir yang masih menunggu pembayaran.';

// Button
$_['button_test']                   = 'Tes koneksi';

// Error
$_['error_permission']              = 'Peringatan: Anda tidak punya izin untuk mengubah CoolPay.';
$_['error_warning']                 = 'Periksa isian yang ditandai.';
$_['error_test_secret_key']         = 'Kunci rahasia sandbox harus diawali cp_test_sk_.';
$_['error_test_callback_secret']    = 'Rahasia callback sandbox harus diawali cp_test_whsec_.';
$_['error_live_secret_key']         = 'Kunci rahasia live harus diawali cp_live_sk_.';
$_['error_live_callback_secret']    = 'Rahasia callback live harus diawali cp_live_whsec_.';
$_['error_secret_in_key_field']     = 'Rahasia callback (cp_..._whsec_) diisi di kolom kunci rahasia. Isi di kolom rahasia callback.';
$_['error_key_in_secret_field']     = 'Kunci rahasia (cp_..._sk_) diisi di kolom rahasia callback. Isi di kolom kunci rahasia.';
$_['error_mode_keys']               = 'Isi kunci rahasia dan rahasia callback untuk %s sebelum memilih mode itu.';
$_['error_merchant_code']           = 'Kode merchant tampaknya salah. Salin dari Dashboard CoolPay, misalnya MRC-1234567.';
$_['error_session_ttl']             = 'Batas waktu pembayaran harus %d sampai %d detik.';
$_['error_prefix']                  = 'Awalan nomor pesanan hanya boleh berisi huruf, angka, tanda - dan _, paling banyak 20 karakter.';
$_['error_status_id']               = 'Pilih status pesanan.';
$_['error_test_key']                = 'Isi kunci rahasia yang benar untuk %s dulu.';
$_['error_authentication']          = 'CoolPay menolak kunci rahasia. Periksa kunci di Dashboard CoolPay, menu Integrasi.';
$_['error_live_unavailable']        = 'Mode live belum dibuka untuk akun Anda. Untuk sementara gunakan kunci sandbox (cp_test_sk_).';
$_['error_permission_api']          = 'CoolPay menolak permintaan. Bila Anda memakai daftar IP yang diizinkan, tambahkan IP server ini di Dashboard CoolPay, pengaturan Keamanan.';
$_['error_rate_limit']              = 'Terlalu banyak permintaan ke CoolPay. Tunggu sebentar lalu coba lagi.';
$_['error_network']                 = 'Server ini tidak bisa menghubungi CoolPay. Periksa koneksi internet atau firewall server.';
$_['error_api']                     = 'CoolPay menjawab dengan galat (%s). Coba lagi, atau hubungi dukungan CoolPay dengan ID permintaan %s.';
$_['error_unexpected']              = 'Jawaban CoolPay tidak terduga. Coba lagi sebentar lagi.';
$_['error_library']                 = 'Library CoolPay tidak ada di folder ekstensi. Pasang ekstensi dari file coolpay.ocmod.zip resmi.';
