# Sapa

Manajemen broadcast WhatsApp berbasis Laravel 11, PHP 8.4, MySQL, Breeze, Inertia, Vue 3, TypeScript, Tailwind dan Chart.js. Aplikasi memakai workspace terpisah dan antrean database. Baca [panduan SaaS](docs/saas.md) untuk migrasi, peran, kuota Free, dan sponsor. Admin mengatur akun, pengguna dan pengiriman. Operator berbagi direktori kontak dan hanya mengakses kampanye serta laporan miliknya.

**Gunakan mock hanya untuk pengujian otomatis.** Laravel 11 yang diminta memiliki advisori terbuka pada hasil composer audit. Tunda deployment publik sampai framework diperbarui, advisori ditinjau dan tes diulang.

## Instalasi baru

Siapkan PHP 8.4 dengan PDO MySQL, SQLite untuk tes, mbstring, XML, zip, fileinfo dan cURL. Gunakan Composer 2, Node 24 LTS, npm dan MySQL. Buat database kosong dan pengguna aplikasi dengan izin untuk database tersebut.

```sh
composer install
cp .env.example .env
php artisan key:generate
npm ci
npm run build
```

Atur DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD atau DB_SOCKET. Pertahankan APP_TIMEZONE=UTC, QUEUE_CONNECTION=database, CACHE_STORE=database. Di lingkungan local, ADMIN_NAME, ADMIN_EMAIL dan ADMIN_PASSWORD mengatur akun pengembangan. Jalankan `php artisan config:clear` lalu `php artisan db:seed --class=AdminSeeder` untuk memperbarui akun tersebut berdasarkan email. Seeder ini juga dijalankan oleh DatabaseSeeder lokal. Setiap eksekusi mengaktifkan akun, memverifikasi email dan menyelaraskan kata sandinya dengan konfigurasi. Gunakan kredensial contoh hanya pada mesin lokal.

Di luar local, AdminSeeder dilewati. Untuk instalasi baru di lingkungan tersebut, gunakan BOOTSTRAP_ADMIN_EMAIL dan BOOTSTRAP_ADMIN_PASSWORD terpisah. DatabaseSeeder hanya membuat akun bootstrap saat tabel users kosong. Jika password bootstrap kosong, seeder membuat sandi acak dan menampilkannya sekali. Ganti sandi awal melalui profil dan hapus sandi bootstrap dari environment. Atur MAIL_MAILER dan SMTP untuk pemulihan sandi melalui email. Driver log hanya cocok untuk pengembangan lokal.

```sh
php artisan migrate --seed
```

## Pengembangan lokal

Siapkan [konfigurasi gateway](services/whatsapp-gateway/README.md#instalasi) dan jalankan `npm --prefix services/whatsapp-gateway ci` sekali setelah instalasi baru. Gunakan Node.js 24+, Chrome/Chromium dan token privat yang sama (minimal 32 karakter) di kedua file `.env`. Sesuaikan `WHATSAPP_GATEWAY_URL=http://127.0.0.1:3001` dengan `PORT` gateway. Jika konfigurasi Laravel masih memakai nilai lama, jalankan `php artisan config:clear`.

Dari root proyek, jalankan satu perintah berikut.

```sh
composer run dev
```

Composer memeriksa konfigurasi dan port, menjalankan build gateway, lalu menjalankan Laravel, Vite dan gateway. Puppeteer menguji Chrome dengan profil sementara. Worker dan scheduler mulai setelah `GET /health` mengembalikan `{"ok":true}` dalam 30 detik. Status ini hanya menunjukkan kesiapan gateway. Periksa koneksi akun di Perangkat Tertaut.

Jika gateway keluar dengan kode gagal, `composer run dev` mencoba menjalankannya kembali hingga dua kali dengan jeda dua detik. Menjalankan `php artisan serve` dan Vite secara terpisah tidak menjalankan gateway.

Untuk menelusuri kegagalan perangkat, cocokkan `request_id` pada log `whatsapp.gateway` di Laravel dengan log JSON gateway. Nilai `http_status` kosong berarti Laravel belum menerima respons gateway. Misalnya, `gateway_offline` dengan `curl_errno=7` berarti koneksi gagal sebelum autentikasi. Jangan membagikan token, profil Chrome, atau isi respons QR.

Jika port gateway terpakai, startup berhenti tanpa mematikan proses lama. Jangan menjalankan gateway atau scheduler kedua. Gunakan Ctrl+C untuk menghentikan grup layanan. Log Laravel dapat diikuti terpisah dengan `php artisan pail`.

## WhatsApp Linked Devices

Baca [instalasi gateway dan deployment Linux](services/whatsapp-gateway/README.md). Buat token acak yang sama di environment Laravel dan gateway. Jalankan gateway di host yang sama pada loopback. Direktori sesi harus persisten, privat dan berada di luar web root.

Di **Akun WhatsApp → Perangkat tertaut**, pilih **Tambah Akun WhatsApp**, beri nama dan tekan **Hubungkan WhatsApp**. Pindai QR sendiri di ponsel. Buka **Pilih kontak**, setujui pratinjau dan simpan hanya kontak pilihan. Kontak baru memerlukan opt-in terpisah. Anda dapat membuat draft tanpa akun pengirim. Impor dan ekspor CSV/XLSX tetap tersedia.

Pemilik sesi QR dapat mengirim teks melalui **Linked Devices**. Pilih **Kontak → Catat izin**, isi sumber dan waktu persetujuan, lalu pilih izin satu uji atau broadcast sesuai persetujuan penerima. Izin satu uji habis saat masuk antrean, termasuk bila pengiriman gagal. Gunakan **Kirim Uji** untuk satu nomor atau **Pratinjau** lalu konfirmasi daftar penerima berizin. Jika WA_TEST_NUMBERS diisi, nomor uji harus termasuk daftar tersebut. Meta selalu memerlukan daftar nomor uji dan template APPROVED. Gateway QR tidak resmi dan sesi dapat terputus atau akun dibatasi. Lihat [aktivasi Embedded Signup, Coexistence dan webhook](docs/coexistence.md). Sebelum mengaktifkan pengiriman nyata pastikan kredensial dan batas akun Meta sudah dikonfigurasi.

## Mencoba alur manual

1. Masuk di /login. Buka Kontak, masukkan nama, nomor, izin, waktu UTC dan sumber persetujuan. Unsubscribe memblokir nomor meskipun kontak dihapus. Kontak yang dihapus tetap dicadangkan untuk mencegah duplikasi.
2. Impor CSV UTF-8 atau XLSX satu sheet hingga 2.000 baris dan 4 MB. Ikuti header unduhan. Simpan nomor sebagai teks. Nilai status adalah active, inactive atau unsubscribe. Isi consent dengan 1 atau 0 dan consent_at dalam format YYYY-MM-DD HH:mm:ss UTC. Perbaiki semua kesalahan sebelum konfirmasi.
3. Buat grup dan pilih kontak untuk menambahkan anggota. Buka Buat broadcast, pilih akun aktif, lalu pilih target. Daftar nomor menerima TXT atau CSV satu kolom tanpa header dan hanya mencocokkan kontak terdaftar.
4. Untuk Linked Devices tulis teks hingga 4.096 karakter, dengan {{nama}} bila diperlukan. Untuk Meta pilih template yang disetujui dan isi body.0.1 dengan name. Pilihan lain mencakup city, company, phone, email, nama kolom khusus atau =teks tetap. Header mendukung JPEG/PNG hingga 5 MB dan MP4/PDF hingga 15 MB. Atur batas PHP dan proxy agar cukup. Lampiran disimpan privat saat konfirmasi dan perlu dipilih ulang setelah membuka draft atau menduplikasi kampanye.
5. Pratinjau menampilkan sampai sepuluh contoh dan daftar pengecualian. Konfirmasi mengikat penerima, template dan berkas dengan digest dan UUID sekali pakai. Jadwal memakai WIB. Perkiraan durasi memakai batas akun dan belum memperhitungkan latensi, antrean lain atau retry.
6. Buka log untuk melihat progres dan mengunduh CSV. Grafik menggunakan tanggal WIB saat status terkirim pertama kali teramati. Delivery rate menghitung (delivered + read) dibagi (sent + delivered + read). Read rate menghitung read dibagi (delivered + read). Persentase kosong bernilai nol.

## Koneksi Meta manual

Gunakan lingkungan terpisah dengan HTTPS dan akun uji resmi. Pilih versi Graph yang aktif untuk aplikasi. Siapkan izin whatsapp_business_management dan whatsapp_business_messaging sesuai akses akun. Referensi [contoh pengiriman template media dari Meta](https://www.postman.com/meta/whatsapp-business-platform/request/2qbotrb/send-message-template-media).

1. Atur WA_TEST_NUMBERS berisi nomor E.164 dipisahkan koma tanpa spasi. Bersihkan cache konfigurasi dan restart worker. Mode meta melakukan pengiriman nyata, termasuk tombol uji. Nomor uji juga harus memiliki opt-in aktif.
2. Tambahkan nama, WABA ID, Phone Number ID, nomor bisnis, versi API, access token, app secret dan verify token acak di Akun WhatsApp. Kolom rahasia disimpan terenkripsi menggunakan APP_KEY. Atur pesan per detik secara konservatif sesuai kuota akun. Batas input 1–80 adalah batas aplikasi. Periksa juga batas penerima, kualitas dan kebijakan akun Meta secara terpisah.
3. Uji koneksi lalu sinkronkan template. Hanya template APPROVED dari akun terpilih dapat digunakan. Template dikelola di Meta. Dukungan mencakup header, body, footer, URL dinamis, nomor telepon dan quick reply standar. Komponen khusus seperti carousel dan OTP belum didukung.
4. Konfigurasikan callback HTTPS /hooks/{account} yang tercantum pada kartu akun dengan verify token yang sama. Aktifkan langganan messages untuk WABA. URL ini memisahkan akun per pengirim. Koneksi Embedded Signup memakai callback bersama /hooks/meta. Hindari merekam query string token verifikasi dan isi request di log proxy.
5. Uji challenge, signature, status dan balasan STOP di lingkungan uji sebelum membuka akses operator. STOP, BERHENTI dan UNSUBSCRIBE diproses melalui worker. Jeda dan pembatalan tidak dapat menarik pesan yang sudah masuk ke API.

## Operasi

Scheduler memeriksa jadwal setiap menit dan menyinkronkan template per jam. Perintah manual tersedia melalui php artisan broadcasts:dispatch dan php artisan whatsapp:sync. Worker mengunci kampanye dan penerima saat klaim serta memeriksa izin kembali. Penolakan rate limit yang dikenali dan kegagalan upload tertentu dijadwalkan ulang setelah 5, 10 dan 20 detik. Timeout atau hasil ambigu menjadi unknown. Rekonsiliasi secara manual sebelum mempertimbangkan kirim ulang. Cek php artisan queue:failed dan webhook_events yang belum processed_at. Periksa peristiwa tanpa pasangan setelah enam percobaan. Jangan mengulang antrean secara massal tanpa meninjau status.

Untuk deployment setelah pembaruan framework, arahkan web root ke public, gunakan TLS, APP_ENV=production, APP_DEBUG=false, SESSION_SECURE_COOKIE=true, SMTP, akun database khusus dan pengelola rahasia. Lindungi cadangan APP_KEY, data kontak, snapshot dan storage privat. Tentukan retensi data. Jalankan composer install --no-dev --optimize-autoloader, npm ci, npm run build, php artisan migrate --force, php artisan optimize dan php artisan queue:restart. Kelola worker dengan supervisor dan jalankan php artisan schedule:run setiap menit melalui cron. Gunakan retry_after lebih besar dari timeout worker, misalnya 90 detik. Bagikan penyimpanan privat dan cache untuk banyak worker.

## Pengujian dan batas

```sh
php artisan test
npm run typecheck
npm run build
composer audit
npm audit
```

Tes default memakai SQLite in-memory dan mock. Untuk MySQL gunakan database khusus tes kosong dan pastikan DB_DATABASE serta DB_CONNECTION menunjuk ke sana saat menjalankan vendor/bin/phpunit. RefreshDatabase membangun ulang tabel. Jangan arahkan tes ke database kerja.

Uji beban diperlukan sebelum kampanye besar. Pemilihan kontak memuat seluruh direktori dan pratinjau menyusun snapshot dalam memori. Upload media Meta masih dilakukan per penerima. Riwayat menampilkan status terakhir, sedangkan transisi disimpan di message_logs. Verifikasi visual browser dan uji end-to-end terhadap akun Meta masih diperlukan.

Lihat [diagram dan endpoint](docs/arsitektur.md).
# SPA
