# Arsitektur Sapa

## ERD

```mermaid
erDiagram
 users ||--o{ workspace_users : anggota
 workspaces ||--o{ workspace_users : akses
 workspaces ||--|| workspace_subscriptions : paket
 plans ||--o{ workspace_subscriptions : batas
 workspaces ||--o{ usage_records : penggunaan
 workspaces ||--o{ whatsapp_accounts : mengelola
 workspaces ||--o{ contacts : memiliki
 workspaces ||--o{ contact_groups : memiliki
 workspaces ||--o{ broadcasts : mengirim
 workspaces ||--o| settings : konfigurasi
 users ||--o{ user_days : aktivitas
 advertisers ||--o{ advertisements : sponsor
 ad_placements ||--o{ advertisements : slot
 advertisements ||--o{ ad_events : interaksi
 advertisements o|--o{ platform_entries : penerimaan
 users ||--o{ role_user : memiliki
 roles ||--o{ role_user : diberikan
 roles ||--o{ permission_role : memiliki
 permissions ||--o{ permission_role : mengatur
 users o|--o{ whatsapp_accounts : pemilik_perangkat
 users ||--o{ broadcasts : membuat
 users ||..o{ activity_logs : mencatat
 contacts ||--o{ contact_group_members : bergabung
 contact_groups ||--o{ contact_group_members : memuat
 contacts ||--o{ contact_custom_fields : atribut
 contacts ||--o{ contact_consents : riwayat
 contacts o|..o| suppressions : nomor
 whatsapp_accounts ||--o{ message_templates : sinkron
 whatsapp_accounts ||--o{ webhook_events : menerima
 whatsapp_accounts o|--o{ broadcasts : mengirim
 message_templates o|--o{ broadcasts : memilih
 broadcasts ||--o{ message_attachments : lampiran
 broadcasts ||--o{ broadcast_recipients : snapshot
 contacts ||--o{ broadcast_recipients : tujuan
 broadcast_recipients ||--o{ message_logs : transisi
 broadcasts ||..o{ jobs : antre
 jobs o|..o| failed_jobs : kegagalan
 settings { bigint id PK boolean enabled string workspace }
 broadcast_recipients { bigint id PK bigint broadcast_id FK bigint contact_id FK string external_id UK json payload string status }
 broadcasts { bigint id PK string confirmation UK datetime scheduled_at string status }
```

Relasi putus-putus bersifat logis. Pasangan broadcast_id dan contact_id unik. Nomor dinormalisasi dan unik termasuk kontak terhapus. Status kampanye menandai proses penyerahan ke provider. Status pesan mengikuti respons provider dan webhook.

## Pengiriman

```mermaid
flowchart TD
 A[Kontak dan grup] --> B[Draft dan pemetaan]
 B --> C{Opt-in aktif dan parameter lengkap}
 C -->|Tidak| D[Pengecualian atau koreksi]
 C -->|Ya| E[Pratinjau dan konfirmasi]
 E --> F[Transaksi snapshot]
 F --> G[Jadwal UTC]
 G --> H[Scheduler]
 H --> I[Antrean]
 F --> I
 I --> J[ProcessBroadcastJob]
 J --> K[SendWhatsAppMessageJob]
 K --> L{Status dan izin terkini}
 L -->|Jeda atau batal| M[Hentikan]
 L -->|Tidak valid| N[Skipped]
 L -->|Aktif| O[Provider]
 O --> P[Accepted]
 O --> Q[Unknown atau failed]
 O --> R[Webhook terverifikasi]
 R --> S[ProcessWhatsAppWebhookJob]
 S --> T[Status atau unsubscribe]
 T --> U[Log dan laporan]
 P --> U
 Q --> U
```

## Endpoint web

Gunakan sesi Breeze dan CSRF untuk perubahan data. Hanya webhook dikecualikan dari CSRF. Form Inertia mengikuti redirect dan validasi sesi. Pratinjau impor dan composer menggunakan JSON dengan validasi 422. Gunakan php artisan route:list --except-vendor untuk daftar lengkap.

| Metode | Path | Keterangan |
|---|---|---|
| GET, POST | /login, /forgot-password | Autentikasi dan pemulihan |
| GET, POST | /reset-password/{token} untuk GET, /reset-password untuk POST | Atur ulang password |
| POST | /logout | Tutup sesi |
| GET, PATCH, DELETE | /profile | Profil sendiri |
| GET | /dashboard, /analytics | Metrik sesuai hak akses |
| GET | /contacts, /groups | Filter q, status, group, page. download=csv atau template |
| POST | /contacts/{contact?} | Simpan data, custom dan groups |
| POST | /contacts/import | Multipart file, commit=1 untuk menyimpan |
| POST | /contacts/bulk | ids, action delete atau add, group |
| POST, DELETE | /groups/{group?} | Simpan nama grup atau hapus berdasarkan ID |
| GET | /templates | Template dari provider aktif |
| GET | /broadcasts, /scheduled, /history | Daftar dengan q dan page |
| GET | /compose/{broadcast?} | Buat, buka draft atau copy=1 |
| POST | /broadcasts | action draft, preview, schedule, send atau test |
| POST | /broadcasts/{broadcast}/{action} | pause, resume, cancel atau retry |
| GET | /logs/{broadcast?} | status, page, download=1 |
| GET | /accounts, /users, /settings | Admin |
| POST | /accounts/{account?}, /users/{user?}, /settings | Konfigurasi admin |
| POST | /accounts/{account}/test, /accounts/{account}/sync | Uji dan sinkronisasi |
| GET, POST | /hooks/{account} | Challenge dan X-Hub-Signature-256 HMAC atas body mentah |

Contoh permintaan pratinjau untuk ID dari seeder baru

```json
{"title":"Kabar","action":"preview","whatsapp_account_id":1,"message_template_id":1,"mode":"contacts","contacts":[1],"mapping":{"body.0.1":"name"}}
```

Untuk konfirmasi, sertakan digest dan confirmation dari respons preview dengan data yang sama. Gunakan action send atau schedule dengan schedule berformat YYYY-MM-DDTHH:mm WIB. Untuk lampiran kirim multipart dengan field media. Untuk uji gunakan action test dengan test berisi nomor yang diizinkan. Respons simpan mengandung id kampanye.



## API perangkat tertaut

Semua rute Laravel berikut memerlukan admin aktif. Akses dibatasi pada pemilik perangkat. Gunakan sesi login dan CSRF. ID pada rute Laravel adalah ID akun lokal. Session UUID dan token internal tetap di server.

| Metode | Rute | Fungsi |
|---|---|---|
| POST | /linked-devices | Simpan nama perangkat milik admin |
| GET | /linked-devices/{id}/status atau /qr | Status live atau QR sementara tanpa cache |
| POST | /linked-devices/{id}/connect, /reconnect, /disconnect | Manajemen sesi |
| POST | /linked-devices/{id}/contacts/preview | Persetujuan eksplisit approved=true untuk pratinjau |
| POST | /linked-devices/{id}/contacts/save | Simpan selections terenkripsi dari pratinjau |
| GET | /contacts?download=xlsx | Ekspor Excel berdasarkan filter |

Lihat [API internal gateway](../services/whatsapp-gateway/README.md). QR tidak ditaruh dalam props Inertia, penyimpanan lokal browser atau database.
