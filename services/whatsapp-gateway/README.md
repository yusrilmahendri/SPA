# Sapa · Gateway Perangkat Tertaut

Gateway hanya untuk workspace internal. Laravel mengirim token loopback serta header `X-Sapa-Workspace` dan `X-Sapa-Owner`. Marker lama berupa ID pemilik tetap berlaku untuk workspace 1. Workspace lain memakai pasangan ID workspace dan pemilik. Endpoint internal `GET /api/resources` menyediakan RSS, waktu aktif, serta CPU proses Node untuk dashboard platform. Jalankan build dan restart gateway bersama pembaruan Laravel.

Service Node 24 ini menjalankan satu profil Chrome per UUID, menyajikan QR dari event WhatsApp Web, dan mengembalikan pratinjau kontak atas permintaan pemilik. Laravel Queue mengirim teks berizin ke POST /api/sessions/:id/messages. Proses ini menggunakan sendMessage dan sesi LocalAuth yang sama. Gateway menyimpan kunci unik per penerima dan konfirmasi, ID aktual serta ACK di SESSION_DIR/delivery-<uuid>. Simpan direktori privat ini bersama profil sesi.
    
Jalankan worker Laravel dan scheduler (schedule:work atau schedule:run setiap menit). Perintah whatsapp:receipts membaca riwayat message_ack lewat POST /api/sessions/:id/receipts. ACK 0 tetap pending, 1 sent, 2 delivered, 3 atau 4 read, dan -1 failed. Hasil tanpa kepastian dicatat unknown dan tidak dikirim ulang otomatis. Periksa ID dan riwayat di Log sebelum tindakan lanjutan.

## Instalasi

1. Siapkan Node 24 LTS, npm, Chrome stabil yang diperbarui rutin dan pengguna sistem non-root. Jalankan dari services/whatsapp-gateway. Gunakan Chrome dengan sandbox bawaan. Jangan menonaktifkan sandbox atau mengubah pengaturan deteksi otomatisasi. Jika sistem menolak sandbox, periksa konfigurasi distribusi dan izin pengguna.
2. Salin .env.example ke .env hanya untuk instalasi baru. Jalankan `openssl rand -hex 32` di terminal privat. Simpan nilai yang sama dalam WHATSAPP_GATEWAY_TOKEN di .env gateway dan .env Laravel. Jangan pakai variabel VITE. Atur CHROME_PATH ke executable absolut, misalnya `/Applications/Google Chrome.app/Contents/MacOS/Google Chrome` di macOS. Atur WHATSAPP_GATEWAY_URL di Laravel ke http://127.0.0.1:3001.
3. Dari root Laravel, jalankan `php artisan config:clear`, `php artisan migrate` dan `npm run build`. Muat ulang worker lama setelah deployment. Kolom provider dan disconnected_at sudah ada. Migration tambahan menambahkan owner_id, session_id, connection_status, connected_at dan last_activity_at. Akun Sandbox lama tetap tersimpan dan tersembunyi.
4. Dari direktori gateway, jalankan perintah berikut.

```sh
chmod 600 .env
PUPPETEER_SKIP_DOWNLOAD=true npm ci
npm run build
npm test
npm start
```

Jalankan `curl -fsS http://127.0.0.1:3001/health` di host yang sama untuk memeriksa proses. Health tidak menandakan bahwa akun telah siap. Gunakan `npm run smoke` untuk meminta QR asli pada sesi uji sementara. Tes ini memerlukan internet, menutup Chrome dan menghapus profil uji tanpa menampilkan QR.

Paket whatsapp-web.js memakai LocalAuth. Dependensi opsional RemoteAuth diabaikan lewat .npmrc. Override Puppeteer 26.3.0 menyatukan dependensi browser dengan versi yang diuji. Chrome diluncurkan langsung melalui Puppeteer dalam profil LocalAuth terpisah, lalu library menggunakan koneksi lokal ke Chrome. Setelah mengubah versi library, uji kembali penautan, kontak, pemulihan dan logout pada akun milik penguji.

## Penggunaan

- Masuk sebagai admin. Buka Akun WhatsApp → Perangkat tertaut → Tambah Akun WhatsApp. Isi nama dan pilih Hubungkan WhatsApp. Di ponsel, buka WhatsApp → Perangkat Tertaut → Tautkan Perangkat. Pindai hanya dari halaman Sapa tepercaya milik Anda. QR berfungsi sebagai kredensial sementara. Jangan membagikan, merekam, atau memuatnya melalui CDN.
- Status authenticated berarti otentikasi diterima. Hanya event ready menghasilkan connected. Bila QR habis, tunggu event QR baru. Setelah batas percobaan, gunakan Hubungkan Ulang.
- Pilih kontak dan setujui akses untuk menjalankan getContacts. Sapa hanya menampilkan kontak pengguna WhatsApp yang tersimpan, memiliki nomor yang dapat dinormalisasi dan tidak diblokir. Grup, nomor sendiri dan identitas tanpa nomor yang tersedia dikecualikan. Hasil dapat berbeda dari buku alamat ponsel.
- Cari, centang, tinjau dan simpan hingga 1.000 kontak sekaligus. Pilihan terenkripsi berlaku selama sepuluh menit untuk sesi itu. Kontak tersimpan dibagikan kepada pengguna direktori sesuai RBAC. Rekaman baru tidak memiliki opt-in. Persetujuan sebelumnya dan suppression dipertahankan. Buat Broadcast menyimpan draft. Pengiriman membutuhkan akun aktif, persetujuan dan konfirmasi. Template Meta hanya wajib untuk akun Meta.
- Hanya admin pemilik dapat melihat dan mengelola sesi. Lakukan Putuskan Koneksi sebelum menonaktifkan pemilik. Logout mencoba melepas perangkat di WhatsApp dan membersihkan profil lokal. Periksa perangkat tertaut di ponsel bila WhatsApp tidak mengonfirmasi logout. Menutup modal tidak menghapus akun.
- Untuk verifikasi pemulihan nyata, tautkan akun penguji, tunggu ready lalu restart gateway dengan volume yang sama. Pastikan status kembali terhubung tanpa QR jika sesi masih valid. Uji putuskan koneksi dan periksa perangkat di ponsel. Tidak perlu mengirim pesan.

## Endpoint lokal

Semua endpoint sesi memerlukan Bearer token internal dan X-Sapa-Owner dari sesi Laravel. Browser hanya berbicara dengan Laravel melalui rute /linked-devices yang dilindungi RBAC dan CSRF. Log gateway berisi waktu, pola rute, metode dan kode HTTP. Hindari logging header, profil, QR, payload kontak atau body respons di proxy dan alat observabilitas.

| Metode | Rute | Keterangan |
|---|---|---|
| GET | /health | Ketersediaan proses |
| POST | /api/sessions | Buat atau dapatkan sesi UUID v4 yang sama |
| GET | /api/sessions/:id/status | Status dan nomor jika tersedia |
| GET | /api/sessions/:id/qr | PNG dalam data URL, masa berlaku dalam milidetik |
| POST | /api/sessions/:id/reconnect | Inisialisasi ulang sesi terhenti |
| DELETE | /api/sessions/:id | Logout dan hapus profil |
| POST | /api/sessions/:id/contacts | Hanya saat ready dengan approved bernilai true |

## Linux dengan systemd

Gunakan satu proses gateway untuk satu volume pada host Laravel. Jangan membuka port 3001 ke internet atau memetakannya ke reverse proxy. Contoh unit tersedia di [deploy/sapa-whatsapp.service](deploy/sapa-whatsapp.service). Instal Node 24 di /usr/bin/node, Chrome stabil dan dependensi OS. Tempatkan proyek di /opt/sapa, lakukan npm ci dan build seperti di atas. Buat pengguna sistem sapa-gateway tanpa shell login. Simpan token dan CHROME_PATH pada /etc/sapa/whatsapp-gateway.env milik root dengan mode 0600. Mount volume persisten terenkripsi di /var/lib/sapa-gateway dan pastikan hanya sapa-gateway dapat membacanya. Jangan letakkan profil di public, folder statis, Git atau backup tanpa enkripsi. Profil Chrome dapat berisi data privat termasuk riwayat sesi.

```sh
sudo install -m 0644 deploy/sapa-whatsapp.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now sapa-whatsapp
curl -fsS http://127.0.0.1:3001/health
```

Gateway membaca penanda pemilik saat startup dan memulihkan profil persisten. Gunakan shutdown normal sebelum memindah volume. Sediakan RAM untuk setiap Chrome. Koneksi dapat terputus karena perubahan WhatsApp Web atau pencabutan perangkat. Library ini tidak resmi dan akun dapat dibatasi. Lihat [peringatan pengelola](https://github.com/pedroslopez/whatsapp-web.js), [LocalAuth](https://wwebjs.dev/guide/creating-your-bot/authentication.html) dan [API client](https://docs.wwebjs.dev/Client.html).
