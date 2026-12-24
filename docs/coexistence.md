# Menghubungkan WhatsApp Business ke Sapa

## Memilih koneksi

Halaman akun membuka [Perangkat tertaut](../services/whatsapp-gateway/README.md) secara default untuk pratinjau dan pemilihan kontak. Coexistence tersedia melalui tab Meta Cloud API untuk nomor bisnis yang memenuhi syarat. Perangkat tertaut mengirim teks berizin melalui sesi QR. Meta menggunakan template yang disetujui. Provider simulasi dibatasi untuk tes otomatis.

Cari nama atau nomor, centang beberapa baris atau pilih seluruh hasil pencarian. Tekan **Buat Broadcast** untuk menyimpan pilihan sebagai draft. Pilih template yang disetujui, periksa pemetaan kolom dan lampiran, lalu tekan **Pratinjau**. Kolom name menggunakan nama kontak. Daftar pengecualian menjelaskan alasan setiap penerima yang tidak memenuhi syarat. Pengiriman hanya tersedia jika setidaknya satu kontak memenuhi syarat. Pilih waktu WIB atau kirim sekarang dan tinjau konfirmasi.

Kontak baru memerlukan opt-in terpisah. Catat bukti persetujuan melalui **Edit** dengan sumber dan waktu UTC hanya jika izin memang diberikan. Jangan memakai status sinkronisasi sebagai bukti. Operator dapat memilih kontak dan membuat kampanye, sedangkan pengelolaan koneksi dan permintaan sinkronisasi awal memerlukan izin admin.

## Aktivasi Meta

Ikuti [panduan resmi Coexistence](https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/onboarding-business-app-users/) dan [onboarding Tech Provider](https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/onboarding-customers-as-a-tech-provider/). Alur ini ditujukan untuk Coexistence dengan nomor WhatsApp Business yang sudah aktif. Konfigurasi manual Cloud API tetap tersedia.

1. Siapkan akses Tech Provider atau Solution Partner, aplikasi Meta beserta izin dan persetujuan yang diperlukan, domain HTTPS, konfigurasi [Embedded Signup](https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/implementation/) untuk WhatsApp, serta akun WhatsApp Business yang memenuhi syarat. Konfirmasikan persyaratan pembayaran dan ketersediaan produk langsung di Meta.
2. Isi META_APP_ID, META_CONFIG_ID, META_APP_SECRET, META_WEBHOOK_VERIFY_TOKEN dan META_GRAPH_VERSION di server. Gunakan secret acak untuk verifikasi callback. Jangan menggunakan variabel VITE untuk rahasia. Gunakan APP_DEBUG=false, kelola APP_KEY dengan aman dan hindari logging query string maupun isi permintaan OAuth.
3. Gunakan lingkungan uji HTTPS terpisah. Muat ulang konfigurasi dan worker. Gunakan URL publik /hooks/meta sebagai callback beserta verify token yang sama. Langgani messages, smb_app_state_sync dan account_update. Tinjau persyaratan history dan smb_message_echoes pada panduan Meta sebelum peluncuran. Sapa hanya mengimplementasikan sinkronisasi kontak dan status pesan. Sapa tidak meminta arsip percakapan atau menyediakan inbox untuk echo. Kebutuhan integrasi riwayat Meta yang lebih luas harus diselesaikan sebelum peluncuran yang membutuhkannya.
4. Klik **Akun WhatsApp → Hubungkan WhatsApp**. Selesaikan instruksi di jendela resmi Meta dan aplikasi WhatsApp Business. Sapa menerima kode otorisasi dan event FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING. Server menukar kode, memeriksa nomor di WABA, memverifikasi is_on_biz_app dan platform_type CLOUD_API, lalu mendaftarkan langganan webhook. Jika event tidak membawa ID nomor, Sapa memerlukan satu nomor Coexistence yang dapat diidentifikasi secara unik pada daftar WABA. Pencarian saat ini membaca hingga 100 nomor. Kredensial akun disimpan dengan cast encrypted dan dikecualikan dari serialisasi.
5. Sapa meminta sinkronisasi kontak melalui job segera setelah onboarding. Meta hanya mengizinkan satu permintaan awal dalam 24 jam. Tombol manual tersedia jika permintaan awal belum dibuat. Jangan mengulang otomatis saat hasil tidak diketahui. Periksa sync_request_id, status koneksi, langganan webhook dan queue:failed sebelum menangani kegagalan. Jika jendela berakhir, ikuti panduan onboarding ulang dari Meta.
6. Label **Data diterima** menunjukkan setidaknya satu batch diterima. Meta mengirim pembaruan lanjutan melalui webhook. Waktu terakhir menunjukkan kapan Sapa memproses batch. Batas pengiriman lokal untuk Coexistence maksimal 20 pesan per detik, dengan nilai awal 5. Batas bisnis dan kualitas dari Meta tetap berlaku.
7. **Putuskan akses Sapa** mengosongkan token dan rahasia lokal serta menghentikan penggunaan koneksi di Sapa. Untuk melepaskan integrasi Cloud API sepenuhnya, pemilik nomor harus memakai menu Settings → Account → Business Platform → Disconnect Account di WhatsApp Business. Sapa juga menangani event PARTNER_REMOVED. Kontak dan laporan historis tetap tersimpan.

## Kontrak dan penyimpanan

| Metode | Rute | Fungsi |
|---|---|---|
| POST | /accounts/signup | Kode sekali pakai, waba_id dan phone_number_id jika tersedia |
| POST | /accounts/{account}/contacts | Permintaan sinkronisasi awal atau simulasi |
| POST | /accounts/{account}/disconnect | Putuskan akses lokal |
| GET, POST | /hooks/meta | Challenge, signature HMAC SHA-256 atas body mentah, routing WABA dan nomor |
| GET | /contacts?synced=1 | Daftar kontak yang pernah disinkronkan |
| GET | /contacts?selection=1 | ID seluruh hasil sesuai filter |
| POST | /contacts/compose | ids dan sender untuk membuat draft kontak individual |

Tabel whatsapp_contact_links menjaga satu pasangan akun dan nomor E.164. event_time mencegah webhook lama menimpa perubahan yang lebih baru. Perubahan add memperbarui nama kontak WhatsApp. remove menonaktifkan kontak hasil sinkronisasi dari daftar dan kelayakan kirim ketika tautan terakhir dihapus. Kontak lokal, opt-in, suppression dan soft delete dipertahankan. Kontak tanpa nomor yang dapat dinormalisasi dilewati dan dilaporkan. Kolom contacts.origin dan synced_at terpisah dari source dan consent_at. Webhook disimpan terenkripsi dan diolah dalam batch maksimal 100 entri.

Jalankan `php artisan test --filter=CoexistenceTest` untuk tes terisolasi SQLite dalam memori. Transport HTTP Meta diganti dengan respons tiruan dan permintaan HTTP yang tidak diharapkan diblokir.
