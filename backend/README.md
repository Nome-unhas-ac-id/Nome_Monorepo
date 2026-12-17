# Backend Sistem Notulensi Rapat Otomatis

Backend (REST API) berbasis **Laravel** untuk sistem notulensi rapat otomatis. Pengguna mengunggah rekaman rapat, layanan AI (**Nome**) mengubahnya menjadi transkrip dan ringkasan, lalu hasilnya dapat ditinjau, diedit, dan diekspor sebagai **PDF** atau **DOCX**.

Proyek ini dikembangkan untuk mitra Pemerintah Kota Makassar (Brida) sebagai bagian dari mata kuliah Rekayasa Perangkat Lunak.

## Daftar Isi

1. [Gambaran Umum](#1-gambaran-umum)
2. [Prasyarat](#2-prasyarat)
3. [Instalasi](#3-instalasi)
4. [Konfigurasi (.env)](#4-konfigurasi-env)
5. [Menjalankan Aplikasi](#5-menjalankan-aplikasi)
6. [Akun Awal (Seeder)](#6-akun-awal-seeder)
7. [API](#7-api)
8. [Integrasi dengan Nome](#8-integrasi-dengan-nome)
9. [Perintah Artisan Khusus](#9-perintah-artisan-khusus)
10. [Pengujian](#10-pengujian)
11. [Struktur Kode](#11-struktur-kode)
12. [Keamanan](#12-keamanan)
13. [Pemecahan Masalah](#13-pemecahan-masalah)
14. [Keterbatasan yang Diketahui](#14-keterbatasan-yang-diketahui)
15. [Tim](#15-tim)

---

## 1. Gambaran Umum

**Fitur utama**

- Autentikasi berbasis token (Laravel Sanctum): pendaftaran, login, logout, ubah nama, dan ganti password.
- Pengelolaan memo (notulen): buat, lihat, ubah, hapus, dengan pencarian, filter tanggal dan status, serta pagination. Setiap memo memiliki jam mulai dan selesai, agenda, dan dapat memiliki surat pengantar dan daftar hadir.
- Unggah audio rapat dan pengiriman ke layanan AI (Nome).
- Penerimaan hasil AI melalui webhook yang diamankan, dengan pengecekan terjadwal sebagai cadangan bila webhook tidak sampai.
- Pembersihan otomatis berkas audio setelah proses selesai atau gagal.
- Preview data untuk editor frontend dan ekspor ke PDF, DOCX, Markdown, dan teks biasa.

**Arsitektur**

```
Frontend --REST/JSON + token--> Backend Laravel --audio + webhook_url--> Nome (layanan AI)
                                     ^                                        |
                                     +----------- webhook hasil (JSON) -------+

Backend juga menjalankan:  Queue worker (hapus audio)  dan  Scheduler (cek job yang hilang)
```

**Alur pemrosesan**

1. Pengguna membuat memo (status `draft`).
2. Pengguna mengunggah audio. Backend menyimpan sementara dan mengirimnya ke Nome beserta alamat webhook (status `processing`).
3. Nome memproses, lalu memanggil webhook backend dengan transkrip dan ringkasan.
4. Backend memverifikasi webhook, menyimpan ringkasan (status `completed`), dan menghapus berkas audio.
5. Pengguna meninjau atau mengedit ringkasan, lalu mengekspor ke PDF atau DOCX.

**Status memo:** `draft`, `pending`, `processing`, `completed`, `failed`. Memo `failed` atau `completed` dapat diunggah ulang.

## 2. Prasyarat

- **PHP 8.2 atau lebih baru** dengan ekstensi: `mbstring`, `xml`, `dom`, `zip`, `fileinfo`, `curl`, `openssl`, dan driver database (`pdo_mysql` atau `pdo_pgsql`). Untuk menjalankan tes, aktifkan juga `pdo_sqlite`.
- **Composer**
- **Database relasional** (MySQL/MariaDB atau PostgreSQL)
- **Akses ke layanan Nome** (alamat disediakan anggota tim yang memegang bagian AI)
- **ngrok** (opsional), bila backend dijalankan dari laptop dan perlu dapat dijangkau dari internet

## 3. Instalasi

```bash
# 1. Ambil kode
git clone <url-repo-ini> notulensi-backend
cd notulensi-backend

# 2. Pasang dependensi
composer install

# 3. Buat berkas konfigurasi
cp .env.example .env          # Windows cmd: copy .env.example .env
php artisan key:generate
```

Buka `.env`, isi koneksi database dan variabel lain (lihat [bagian 4](#4-konfigurasi-env)), lalu:

```bash
# 4. Buat tabel
php artisan migrate

# 5. Buat template DOCX untuk ekspor
php artisan export:make-docx-template

# 6. (Opsional) Isi akun awal dan data contoh
php artisan db:seed
```

Tabel antrean (`jobs`) sudah termasuk dalam migrasi bawaan Laravel 11/12. Bila memakai versi yang lebih lama dan tabelnya belum ada, jalankan `php artisan queue:table` lalu `php artisan migrate`.

Paket utama yang dipakai: `laravel/sanctum` (autentikasi token), `barryvdh/laravel-dompdf` (PDF), `phpoffice/phpword` (DOCX).

## 4. Konfigurasi (.env)

Setelah mengubah `.env`, jalankan `php artisan config:clear`.

| Variabel | Contoh | Keterangan |
|---|---|---|
| `APP_ENV` | `local` / `production` | Lingkungan. Memengaruhi perilaku seeder |
| `APP_DEBUG` | `false` | **Wajib `false` bila dapat diakses publik**, karena `true` menampilkan detail konfigurasi pada halaman error |
| `APP_URL` | `https://domain.ngrok-free.dev` | Alamat publik backend |
| `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | | Koneksi database |
| `QUEUE_CONNECTION` | `database` | Antrean untuk pembersihan audio. Queue worker harus berjalan |
| `NOME_API_URL` | `https://nome.ngrok-free.dev` | Alamat layanan Nome, tanpa garis miring di akhir |
| `NOME_WEBHOOK_BASE_URL` | `https://domain.ngrok-free.dev` | Alamat backend **yang dapat dijangkau Nome**. Dipakai membentuk `webhook_url` |
| `NOME_WEBHOOK_TOKEN` | (string acak panjang) | Token rahasia pada alamat webhook. Dipakai bila Nome belum mengirim signature |
| `NOME_WEBHOOK_SECRET` | (string acak panjang) | Secret HMAC bersama. Aktif bila Nome mengirim header `X-Webhook-Signature` |
| `NOME_TIMEOUT` | `300` | Batas waktu (detik) koneksi ke Nome |
| `CORS_ALLOWED_ORIGINS` | `http://localhost:8080` | Origin frontend atau website instansi yang boleh memanggil `/api/*` dari browser, dipisah koma. Kosong = hanya same-origin |
| `REGISTRATION_ENABLED` | `true` | `false` menutup pendaftaran akun (dijawab 403) |
| `REGISTRATION_CODE` | (kosong atau string acak) | Bila diisi, pendaftar wajib memasukkan kode ini |
| `SEED_PASSWORD` | (password kuat) | Password akun hasil seeder. Wajib diisi di luar `local` dan `testing` |

Membuat string acak:

```bash
php artisan tinker --execute="echo bin2hex(random_bytes(32));"
```

**Setting PHP untuk unggah audio (maksimal 100 MB)** pada `php.ini` (cari lokasinya dengan `php --ini`), lalu restart server PHP:

```ini
upload_max_filesize = 100M
post_max_size = 110M
max_execution_time = 300
```

## 5. Menjalankan Aplikasi

Aplikasi memerlukan **tiga proses** (empat bila memakai ngrok). Masing-masing di terminal terpisah.

```bash
php artisan serve                 # server API (http://127.0.0.1:8000)
php artisan queue:work            # queue worker: menghapus berkas audio
php artisan schedule:work         # scheduler: cek job yang webhook-nya hilang (tiap 5 menit)
```

**Lewat ngrok (demo dari laptop)**

Webhook dari Nome memerlukan alamat backend yang dapat dijangkau dari internet. Jalankan tunnel dan isi `NOME_WEBHOOK_BASE_URL` serta `APP_URL` dengan alamat ngrok-nya.

```bash
ngrok http --url=<domain-ngrok>.ngrok-free.dev 8000
```

Bila `--url` tidak dikenali pada versi ngrok-mu, coba `--domain` atau lihat `ngrok http --help`. Domain statis membuat alamat tidak berubah tiap tunnel dijalankan ulang. Untuk Windows, berkas `start-demo.bat` berikut menyalakan keempat proses sekaligus:

```bat
@echo off
cd /d %~dp0
start "Laravel" cmd /k php artisan serve --host=127.0.0.1 --port=8000
start "Queue" cmd /k php artisan queue:work
start "Scheduler" cmd /k php artisan schedule:work
start "ngrok" cmd /k ngrok http --url=<domain-ngrok>.ngrok-free.dev 8000
```

Catatan untuk penggunaan di balik ngrok:

- `bootstrap/app.php` memuat `trustProxies(at: '*')` agar alamat IP pengguna terbaca benar. Tanpa itu, semua request terlihat berasal dari `127.0.0.1` dan pembatas per IP berlaku untuk semua orang sekaligus. Pengaturan ini aman selama server hanya dapat dijangkau lewat ngrok (jalankan `artisan serve` dengan `--host=127.0.0.1`). Pada deployment lain, batasi ke alamat proxy yang sebenarnya.
- Kirim header `ngrok-skip-browser-warning: 69420` pada request ke alamat ngrok versi gratis agar tidak disisipi halaman peringatan.
- `php artisan serve` memproses satu request pada satu waktu. Bila terasa lambat saat unggah audio besar, pakai Laragon atau XAMPP.

**Bila salah satu proses mati**

| Proses | Akibatnya |
|---|---|
| Queue worker | Berkas audio tidak terhapus otomatis |
| Scheduler | Webhook yang hilang tidak ditindaklanjuti; memo dapat tertahan di `processing` |
| ngrok | Nome tidak dapat mengirim webhook; frontend tidak dapat menjangkau API |

## 6. Akun Awal (Seeder)

`php artisan db:seed` membuat tiga akun (aman dijalankan berulang):

| Email | Role |
|---|---|
| `admin@brida.test` | admin |
| `operator@brida.test` | operator |
| `verifier@brida.test` | verifier |

- Password semua akun adalah nilai `SEED_PASSWORD`. Pada `local` dan `testing`, bila kosong, otomatis `password123`. Di lingkungan lain seeder menolak berjalan tanpa `SEED_PASSWORD`, dan hanya akun admin yang dibuat.
- Menjalankan seeder ulang **mengatur ulang password** ketiga akun ke nilai `SEED_PASSWORD`.
- Empat memo contoh (draf, selesai, gagal, milik admin) hanya dibuat pada `local` dan `testing`. Untuk server demo, jalankan manual: `php artisan db:seed --class=DemoMemoSeeder`.
- `php artisan migrate:fresh --seed` **menghapus seluruh data** lalu mengisi ulang.
- Pengguna baru dapat mendaftar sendiri lewat endpoint registrasi (role selalu `operator`). Pengguna dapat mengubah nama dan passwordnya sendiri.

## 7. API

Semua endpoint berawalan `/api`, memakai JSON, dan (kecuali daftar, login, dan webhook) memerlukan header `Authorization: Bearer <token>`.

**Format respons seragam:**

```json
{ "success": true, "message": "...", "data": {}, "errors": null }
```

Saat gagal, `success` bernilai `false`, `data` bernilai `null`, dan `errors` berisi detail validasi per field.

| Method | Endpoint | Login | Fungsi |
|---|---|---|---|
| POST | `/api/auth/register` | Tidak | Daftar akun baru, langsung mengembalikan token |
| POST | `/api/auth/login` | Tidak | Login |
| GET | `/api/auth/me` | Ya | Data pengguna yang login |
| PUT | `/api/auth/profile` | Ya | Ubah nama |
| PUT | `/api/auth/password` | Ya | Ganti password (token di perangkat lain dicabut) |
| POST | `/api/auth/logout` | Ya | Cabut token |
| GET | `/api/memos` | Ya | Daftar memo (`search`, `date_from`, `date_to`, `status`, `per_page`, `page`); tiap item memuat `letter_number`, `attendees_count`, dan `summary_excerpt` |
| POST | `/api/memos` | Ya | Buat memo (jam mulai dan selesai, agenda, surat, dan peserta; semuanya opsional kecuali judul dan tanggal) |
| GET | `/api/memos/{id}` | Ya | Detail memo |
| PUT | `/api/memos/{id}` | Ya | Ubah memo atau ringkasan |
| DELETE | `/api/memos/{id}` | Ya | Hapus memo |
| POST | `/api/memos/{id}/upload-audio` | Ya | Unggah audio (field `audio`; mp3, wav, m4a, ogg; maks 100 MB) |
| GET | `/api/memos/{id}/status` | Ya | Status pemrosesan (untuk polling) |
| GET | `/api/memos/{id}/preview` | Ya | Data lengkap untuk editor |
| GET | `/api/memos/{id}/export/pdf` | Ya | Unduh PDF (hanya memo `completed`) |
| GET | `/api/memos/{id}/export/docx` | Ya | Unduh DOCX (hanya memo `completed`) |
| GET | `/api/memos/{id}/export/md` | Ya | Unduh Markdown (hanya memo `completed`) |
| GET | `/api/memos/{id}/export/txt` | Ya | Unduh teks biasa (hanya memo `completed`) |
| POST | `/api/webhooks/nome-callback` | Token/signature | Menerima hasil dari Nome (hanya dipanggil Nome) |

Hak akses: admin dapat mengakses semua memo; pengguna lain hanya memo miliknya (memo orang lain dijawab 404). Kode status yang dipakai: 200, 201, 202, 401, 403, 404, 409, 422, 429, 500, 502. Jam selesai harus setelah jam mulai (422); rapat yang melewati tengah malam belum didukung.

**Dokumentasi lengkap** (contoh request dan respons) tersedia di:

- `docs/Notulensi_API.postman_collection.json`: impor ke Postman (variabel `token` dan `memo_id` terisi otomatis).
- `docs/API_Backend_Notulensi.md`: ringkasan untuk frontend, termasuk contoh kode unduh berkas dengan token.

## 8. Integrasi dengan Nome

Backend memanggil Nome (dokumentasi lengkap ada di README Nome):

| Panggilan | Kegunaan |
|---|---|
| `POST /api/v1/transcriptions` | Kirim audio (`audio`, `webhook_url`); Nome menjawab 202 dengan `job_id` |
| `GET /api/v1/transcriptions/{job_id}` | Ambil status dan hasil job (dipakai pengecekan terjadwal) |
| `GET /api/v1/health/providers` | Cek apakah Nome dan provider-nya siap |

**Payload webhook** yang dikirim Nome ke `POST /api/webhooks/nome-callback`:

```json
{
  "job_id": "...",
  "status": "completed",
  "transcript": "...",
  "structured_minutes": "## Ringkasan\n- ..."
}
```

- `status` bernilai `pending`, `processing`, `completed`, atau `failed`.
- `structured_minutes` diperlakukan sebagai Markdown, diubah menjadi HTML yang aman, dan disimpan sebagai `summary_text`. Payload mentah (termasuk transkrip) disimpan di `memos.ai_raw_json`.
- Field `error` bersifat opsional. Bila tidak ada, `error_message` memakai pesan umum.

**Keamanan webhook.** Request diterima bila (a) header `X-Webhook-Signature` ada dan cocok dengan HMAC SHA-256 dari isi request memakai `NOME_WEBHOOK_SECRET`, atau (b) bila tidak ada signature, parameter `?token=` cocok dengan `NOME_WEBHOOK_TOKEN`. Request yang ditolak dijawab 401 dan dicatat di tabel `webhook_logs`. Nome tidak mengulang pengiriman webhook, sehingga scheduler bertugas menyelesaikan job yang hasilnya tidak sampai.

## 9. Perintah Artisan Khusus

```bash
php artisan nome:sync-stuck-jobs [--min-age=10] [--timeout-hours=6] [--orphan-minutes=30]
```

Menyelesaikan job yang tertahan. Dijalankan scheduler tiap 5 menit. Untuk job `pending` atau `processing` yang berumur lebih dari `--min-age` menit:

- Bila Nome melaporkan `completed` atau `failed`, hasilnya diterapkan seperti webhook.
- Bila masih diproses lebih dari `--timeout-hours` jam, ditandai `failed`.
- Bila tidak pernah terkirim ke Nome lebih dari `--orphan-minutes` menit, ditandai `failed`.
- Bila Nome tidak terjangkau, job dilewati dan dicoba lagi pada putaran berikutnya.

Untuk memaksa pengecekan saat ini juga: `php artisan nome:sync-stuck-jobs --min-age=0`.

```bash
php artisan export:make-docx-template [--force]
```

Membuat `storage/app/templates/notulen_template.docx`. Template ini dapat diganti dengan template resmi selama placeholder-nya sama: `${title}`, `${meeting_date}`, `${meeting_time}`, `${location}`, `${leader_name}`, `${notetaker_name}`, `${agenda}`, `${summary}` (harus sendirian dalam satu paragraf), `${letter_number}`, `${letter_subject}`, `${letter_date}`, `${letter_recipient}`, `${letter_opening}`, `${letter_signer_name}`, `${letter_signer_position}`, `${letter_signer_rank}`, dan pada satu baris tabel `${attendee_no}`, `${attendee_name}`, `${attendee_agency}`. Template buatan versi lama belum memiliki `${agenda}`; agar agenda tampil, buat ulang dengan `--force` (**menimpa** template yang ada, jadi jangan dipakai bila kamu sudah memakai template resmi; tambahkan `${agenda}` secara manual di Word). Saat mengetik placeholder di Word, ketik sekali jalan tanpa mengubah format di tengahnya, karena Word dapat memecahnya sehingga tidak terbaca.

## 10. Pengujian

```bash
php artisan test                       # semua tes
php artisan test --filter=WebhookTest  # satu kelas
php artisan test --stop-on-failure
```

> **Peringatan:** tes memakai `RefreshDatabase` yang **menghapus semua tabel** pada database yang sedang dipakai. Pastikan `phpunit.xml` memuat pengaturan berikut (tidak dalam komentar) agar tes memakai SQLite di memori dan tidak menyentuh database aslimu:
>
> ```xml
> <env name="DB_CONNECTION" value="sqlite" force="true"/>
> <env name="DB_DATABASE" value=":memory:" force="true"/>
> <env name="QUEUE_CONNECTION" value="sync"/>
> <env name="CACHE_STORE" value="array"/>
> ```

Cakupan: autentikasi dan registrasi, CRUD memo, unggah audio, webhook (token dan signature), ekspor PDF, DOCX, Markdown, dan teks, jam selesai dan agenda, daftar memo, ubah nama dan ganti password, sinkronisasi job, service Nome, pembersihan audio, seeder, dan satu tes alur lengkap dari login sampai PDF. Permintaan HTTP ke Nome disimulasikan (`Http::fake`), sehingga tes tetap berjalan walau Nome mati.

Tes tidak menggantikan uji coba nyata dengan Nome. Setelah perubahan yang menyentuh integrasi, jalankan satu alur lengkap dengan audio pendek.

## 11. Struktur Kode

```
app/
  Console/Commands/      SyncStuckNomeJobs, GenerateDocxTemplate
  Enums/                 MemoStatus, AudioJobStatus, AttendeeSource, WebhookLogStatus, UserRole
  Exceptions/            NomeServiceException
  Http/
    Controllers/         AuthController, MemoController, AudioProcessingController,
                         WebhookController, ExportController
      Concerns/          ApiHelpers (format respons seragam, pembatasan akses memo)
    Middleware/          VerifyWebhookSignature, EnsureRegistrationOpen
    Requests/            ApiFormRequest (dasar), LoginRequest, RegisterRequest,
                         UpdateProfileRequest, ChangePasswordRequest,
                         StoreMemoRequest, UpdateMemoRequest, UploadAudioRequest
  Jobs/                  CleanupAudioJob
  Models/                User, Memo, MemoLetter, MemoAttendee, AudioJob, WebhookLog
  Services/              NomeAiService (klien HTTP ke Nome),
                         NomeResultProcessor (menerapkan hasil AI ke memo),
                         MemoExportService (menyusun data preview dan ekspor PDF, DOCX, Markdown, teks)
database/
  migrations/            skema tabel
  seeders/               UserSeeder, DemoMemoSeeder, DatabaseSeeder
resources/views/exports/ memo-pdf.blade.php (tampilan PDF)
routes/
  api.php                seluruh endpoint
  console.php            jadwal sinkronisasi
storage/app/templates/   notulen_template.docx (dibuat oleh perintah artisan)
tests/
  Concerns/              MakesFixtures
  Feature/               seluruh tes fitur
docs/                    koleksi Postman dan ringkasan API
```

**Pola kode:** controller dibuat tipis; validasi di Form Request; logika integrasi dan pemrosesan hasil di Service; nilai status memakai Enum; semua respons melalui format seragam. `NomeResultProcessor` adalah satu-satunya tempat yang mengubah memo menjadi `completed` atau `failed`, dipakai bersama oleh webhook dan sinkronisasi terjadwal, dengan penguncian baris agar keduanya tidak saling menimpa.

**Skema data (ringkas):** `users` 1-N `memos`; `memos` 1-1 `memo_letters`, 1-N `memo_attendees`, 1-N `audio_jobs`; `webhook_logs` berdiri sendiri sebagai catatan audit. Seluruh relasi memakai `ON DELETE CASCADE`, dan `memos` memakai UUID sebagai primary key.

## 12. Keamanan

Yang sudah diterapkan:

- Token Bearer (Sanctum) berlaku 7 hari dan dicabut saat logout.
- Login dibatasi 5 percobaan per menit per kombinasi email dan IP (20 per menit per IP). Pendaftaran dibatasi 10 per jam per IP. Ganti password dibatasi 5 percobaan per menit per pengguna, dan token di perangkat lain dicabut setelah password diganti.
- Role akun hasil pendaftaran selalu `operator`; `role`, `status`, dan `user_id` tidak dapat dipalsukan lewat request.
- Pendaftaran dapat ditutup (`REGISTRATION_ENABLED=false`) atau diwajibkan memakai kode (`REGISTRATION_CODE`).
- Webhook diamankan dengan signature HMAC atau token (lihat bagian 8).
- Berkas audio divalidasi (jenis dan ukuran), disimpan pada disk lokal yang tidak publik (`storage/app/private/audio` pada Laravel 11/12), dan dihapus otomatis.
- HTML ringkasan dibersihkan (hanya tag tertentu, semua atribut dibuang) saat ditampilkan dan diekspor.

**Daftar periksa sebelum alamat backend dibuka ke orang lain:**

- [ ] `APP_DEBUG=false`
- [ ] `SEED_PASSWORD` kuat (bila menjalankan seeder), dan akun contoh tidak memakai `password123`
- [ ] `REGISTRATION_CODE` terisi, atau pendaftaran ditutup
- [ ] `NOME_WEBHOOK_TOKEN` dan `NOME_WEBHOOK_SECRET` berupa string acak panjang
- [ ] Queue worker dan scheduler berjalan
- [ ] `.env` tidak ikut ter-commit ke Git

**Perlu diketahui:** Nome menyimpan salinan audio pada servernya sendiri, dan audio atau transkrip dapat diteruskan ke provider AI eksternal sesuai konfigurasi Nome. Isi rapat pemerintahan bisa bersifat sensitif, jadi kebijakan penyimpanan di sisi Nome perlu disepakati dengan mitra sebelum dipakai untuk rapat sungguhan.

## 13. Pemecahan Masalah

Log aplikasi ada di `storage/logs/laravel.log`, dan catatan setiap webhook yang masuk ada di tabel `webhook_logs`. Bila memakai ngrok, `http://127.0.0.1:4040` menampilkan setiap request yang masuk lengkap dengan responsnya.

| Gejala | Kemungkinan penyebab | Yang dicek atau dilakukan |
|---|---|---|
| Memo tertahan di `processing` | Webhook tidak sampai, atau scheduler mati | Lihat `webhook_logs` dan log Nome. Pastikan `schedule:work` berjalan, lalu `php artisan nome:sync-stuck-jobs --min-age=0` |
| `webhook_logs` penuh `invalid_signature` | Token atau secret berbeda, konfigurasi belum dimuat ulang, atau Nome memakai alamat webhook lama | Samakan `NOME_WEBHOOK_TOKEN` atau `NOME_WEBHOOK_SECRET`, jalankan `php artisan config:clear`, lalu unggah ulang audio |
| Upload 502 "Tidak dapat terhubung ke layanan AI" | `NOME_API_URL` salah, Nome mati, atau alamat ngrok Nome berubah | Buka `<NOME_API_URL>/docs` di browser. Tanyakan alamat terbaru ke pemegang bagian AI |
| Upload 422 padahal berkas benar | Batas ukuran di `php.ini` terlalu kecil | Periksa `upload_max_filesize` dan `post_max_size`, lalu restart server |
| Berkas `.m4a` ditolak | Jenis MIME terdeteksi `audio/x-m4a` | Ganti aturan `mimes` pada `UploadAudioRequest` dengan `mimetypes` yang mencakup `audio/x-m4a` dan `audio/mp4` |
| Unggah audio besar gagal di tengah jalan | Batas ukuran atau waktu pada tunnel atau server | Coba audio lebih kecil; periksa batas pada ngrok dan server |
| Respons berupa halaman HTML, bukan JSON | Halaman peringatan ngrok | Kirim header `ngrok-skip-browser-warning: 69420` |
| Semua pengguna terkena batas login atau pendaftaran, atau IP di log selalu `127.0.0.1` | `trustProxies` belum aktif saat memakai proxy | Pastikan `$middleware->trustProxies(at: '*')` ada di `bootstrap/app.php` |
| 401 pada semua endpoint | Token kedaluwarsa (7 hari) atau header `Authorization` hilang | Login ulang |
| Ekspor DOCX 500 "Template DOCX belum tersedia" | Template belum dibuat | `php artisan export:make-docx-template` |
| Agenda tidak muncul di DOCX | Template lama belum punya `${agenda}` | Buat ulang dengan `php artisan export:make-docx-template --force` (menimpa template), atau tambahkan `${agenda}` manual |
| Error kolom tidak ditemukan (`meeting_end_time`, `agenda`) setelah memperbarui kode | Migrasi belum dijalankan | `php artisan migrate` |
| 429 saat ganti password | Lebih dari 5 percobaan dalam semenit | Tunggu sekitar satu menit |
| Ringkasan kosong pada PDF atau DOCX | Nome mengirim `structured_minutes` kosong | Periksa `memos.ai_raw_json` |
| Berkas audio tidak terhapus | Queue worker tidak berjalan | Jalankan `php artisan queue:work` |
| Perubahan `.env` tidak berefek | Konfigurasi ter-cache | `php artisan config:clear` |
| Tes menghapus data database asli | `phpunit.xml` belum memakai SQLite di memori | Lihat bagian 10 |

## 14. Keterbatasan yang Diketahui

- Nome saat ini tidak mewajibkan autentikasi dari klien; akses hanya dibatasi oleh kerahasiaan alamatnya. Disarankan menambahkan API key pada Nome.
- Signature HMAC baru berlaku bila Nome mengirim header `X-Webhook-Signature`. Selama belum, perlindungan webhook bertumpu pada token di alamat.
- Payload kegagalan dari Nome tidak selalu memuat penyebab, sehingga `error_message` sering berupa pesan umum.
- Format `structured_minutes` tidak dijamin Markdown. Backend memperlakukannya sebagai Markdown.
- Role `verifier` belum memiliki hak khusus, dan belum ada status `review` (hasil AI langsung `completed`).
- Rekaman langsung dari browser (format `webm`) belum didukung; unggahan hanya menerima mp3, wav, m4a, dan ogg.
- Ekspor Markdown dan teks tidak memuat surat pengantar, dan format tebal atau miring serta tabel pada ringkasan diratakan menjadi teks biasa.
- Pengguna dapat mengubah nama dan password sendiri, tetapi belum ada endpoint untuk mengubah email, lupa password lewat email, atau pengelolaan akun oleh admin (daftar pengguna, ubah role, nonaktifkan akun). Akun admin dibuat lewat seeder atau `tinker`.
- Email pendaftar tidak diverifikasi kepemilikannya.
- Kolom `audio_jobs.duration` belum diisi oleh sistem.
- Sinkronisasi daftar hadir dari sistem Sigap (`source = sigap_sync`) belum memiliki endpoint tersendiri; peserta saat ini dikirim melalui API memo.
- Transkrip tidak memiliki kolom sendiri dan tersimpan di dalam `ai_raw_json`.

## 15. Tim

| Peran | Nama |
|---|---|
| Backend | [isi nama] |
| Frontend | [isi nama] |
| AI | [isi nama] |

Mitra: Pemerintah Kota Makassar (Brida). Mata kuliah: Rekayasa Perangkat Lunak, [isi semester dan tahun akademik].
