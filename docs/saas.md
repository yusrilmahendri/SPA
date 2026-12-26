# Sapa untuk banyak workspace

## Akses

Pengunjung dapat mendaftar di `/register`. Pendaftaran, pembuatan workspace, penetapan Owner, pengaturan awal, dan alokasi Free berlangsung dalam satu transaksi. Email verifikasi dikirim setelah commit. Atur SMTP untuk pengiriman nyata. Gunakan `SAPA_CONTACT_EMAIL` untuk kontak publik. Nilai cadangannya adalah `MAIL_FROM_ADDRESS`.

| Akses | Kemampuan |
| --- | --- |
| Operator | Mengelola kontak dan grup, menggunakan template, serta mengelola kampanye dan laporan sendiri |
| Workspace Admin | Mengelola akun dan pengaturan, mengakses seluruh kampanye workspace, dan mengelola operator |
| Workspace Owner | Seluruh kemampuan Admin, mengatur peran admin dan membuat workspace sesuai kuota |
| Super Admin | Melihat agregat platform di `/platform`, mengelola penangguhan, batas Free, sponsor dan catatan transaksi |

Hak Super Admin diatur terpisah dari keanggotaan workspace. Setelah pemilik platform menunjuk akun secara eksplisit, administrator server dapat menjalankan `php artisan sapa:super-admin email-terverifikasi`. Registrasi dan migrasi tidak memberikan akses itu. Penangguhan oleh platform tetap berlaku jika admin workspace mengaktifkan anggota.

Pengaturan workspace dan menu samping menyediakan pembuatan serta perpindahan workspace. Setiap permintaan memeriksa keanggotaan dan status sebelum route model binding. Pengguna yang tidak memiliki workspace aktif tetap dapat keluar atau mengubah profil.

## Penyimpanan dan antrean

- `workspace_users` menentukan peran aktif. Tabel role lama dipertahankan untuk riwayat dan bootstrap.
- Model bisnis menggunakan `InWorkspace`. Tanpa konteks, query tenant ditolak. Query mentah, validasi tabel, operasi massal, dan ekspor harus selalu diperiksa terpisah. Pivot grup mengacu pada ID kontak dan grup yang divalidasi dalam workspace yang sama. Tautan sinkronisasi diidentifikasi melalui akun yang sudah terisolasi.
- Nomor kontak, nama grup, dan nomor suppression unik per workspace. ID nomor Meta serta UUID sesi tetap unik secara global. Webhook memeriksa tanda tangan dan mencocokkan akun dengan identitas Meta. Worker menerima ID workspace saat dispatch dan memulihkan konteks sebelumnya setelah eksekusi. Scheduler mengunjungi workspace aktif satu per satu.
- Paket Free dimulai dengan satu workspace per pemilik, lima akun WhatsApp, 1.000 kontak, dan 1.000 pesan per workspace per bulan UTC. Akun dan kontak yang diarsipkan melalui soft delete tidak dihitung. Kuota pesan dihitung saat klaim pengiriman pertama setelah validasi izin. Percobaan ulang otomatis berbagi hitungan tersebut. Data historis bulan berjalan diinisialisasi dari waktu kirim yang tersedia.
- Batas baru berlaku pada operasi selanjutnya. Pengiriman yang kehabisan kuota di worker dijeda. Setelah ada kuota, lanjutkan dari daftar broadcast. Tidak ada penagihan.

## Sponsor dan pengukuran

Iklan bawaan nonaktif. Super Admin dapat menambahkan sponsor, menyimpan banner lokal, menentukan URL HTTPS serta rentang hari UTC, lalu mengaktifkan banner dan flag global secara terpisah. Hanya pengunjung yang belum masuk di beranda yang menerima slot artikel dan FAQ. Banner aktif terbaru mendapat prioritas per slot. Tidak ada skrip atau piksel pihak ketiga. `ADSENSE_PUBLISHER_ID` hanya disediakan untuk konfigurasi mendatang. Integrasi jaringan memerlukan peninjauan dan persetujuan terpisah.

Komponen mengirim sinyal tayangan setelah minimal separuh gambar terlihat selama satu detik dan sinyal klik ketika tombol diklik. Token acak terikat ke sesi selama 30 menit, event dideduplikasi per token dan jenis. Tabel event hanya memuat ID banner, jenis, dan waktu selain kunci baris. Angka ini adalah pengukuran internal dan belum divalidasi pihak ketiga. Pendapatan serta biaya berasal dari transaksi yang dimasukkan dengan referensi bukti unik. Tanpa catatan, laporan menampilkan nilai belum tersedia.

Filter harian, mingguan, bulanan, dan kustom memakai UTC. Pengguna aktif dihitung dari pengguna unik yang mengakses aplikasi sejak pelacakan dimulai. Pertumbuhan mengikuti tanggal registrasi. Status pengiriman menggunakan status terbaru penerima yang dibuat selama periode. Total pengguna, workspace, akun terhubung, antrean database, dan sumber daya proses Node adalah snapshot. RAM dan CPU browser Chromium eksternal tidak termasuk dalam metrik proses Node.

## Penerapan dan pemulihan

1. Periksa status migration, pastikan admin lama yang akan menjadi Owner benar, hentikan penulisan sementara, dan selesaikan antrean versi lama. Simpan cadangan MySQL serta penyimpanan privat termasuk APP_KEY secara aman. Uji pemulihan di database terpisah.
2. Jalankan `composer install` dengan scripts aktif untuk kompatibilitas PHP. Gunakan `php artisan migrate` untuk database yang sudah berisi data. Admin lama dengan ID terkecil menjadi Owner. Periksa jumlah baris dan relasi. Migration ini bersifat satu arah karena batas unik tiap tenant tidak dapat dikembalikan secara aman setelah data baru masuk. Pulihkan cadangan dan versi aplikasi yang sesuai jika perlu.
3. Jalankan `npm ci && npm run build` di root dan direktori gateway. Restart worker dan gateway saat peluncuran terkoordinasi. Pertahankan storage sesi yang ada. Gateway hanya untuk workspace internal. Gunakan Meta Cloud API untuk workspace publik dengan izin bisnis yang sesuai dan persetujuan penerima.
4. Wajibkan HTTPS, host yang sesuai APP_URL, APP_DEBUG=false, cookie aman, dan batasi akses ke log serta cadangan. Jika TLS berhenti di proxy, pastikan aplikasi menerima informasi HTTPS yang benar hanya dari proxy tepercaya. Periksa kembali kebijakan privasi, syarat, identitas kontak, dan retensi sebelum publikasi.
5. Jalankan `composer audit --locked`, `npm audit` di kedua proyek, `vendor/bin/phpunit` dengan SQLite memori, `node --test tests/Frontend/*.mjs` dan `npm test` di gateway. Tunda peluncuran publik selama advisori framework belum ditangani.

## Hasil verifikasi lokal 26 Desember 2026

Migration diuji pada MySQL sementara berisi data contoh, lalu diterapkan ke database pengembangan setelah pencadangan. Semua baris di 14 tabel bertanda workspace dipetakan ke workspace pertama. Pengujian otomatis memakai database terpisah, transport tiruan, serta data sponsor contoh. Tidak ada pengiriman WhatsApp, aktivasi iklan nyata, atau perubahan peran platform untuk akun lokal.

OpenSpout diperbarui ke 4.33.1. Audit ulang Composer melaporkan 35 advisori pada Laravel Framework 11.57.2, dengan 3 tingkat tinggi, 28 sedang, dan 4 rendah. Audit npm aplikasi dan gateway masing-masing melaporkan nol kerentanan. [Jadwal dukungan resmi Laravel](https://laravel.com/docs/11.x/releases#support-policy) mencantumkan 12 Maret 2026 sebagai akhir pemeliharaan keamanan Laravel 11.
