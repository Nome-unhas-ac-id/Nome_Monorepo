# Dokumentasi API Backend: Notulensi Rapat Otomatis

Panduan singkat untuk frontend. Contoh lengkap request/respons ada di file Postman collection (`Notulensi_API.postman_collection.json`).

**Base URL:** `http://localhost:8000` (sesuaikan dengan server). Semua endpoint berawalan `/api`.

## 1. Aturan umum

**Header yang dikirim di setiap request:**

| Header | Nilai | Keterangan |
|---|---|---|
| `Accept` | `application/json` | Disarankan selalu dikirim |
| `Content-Type` | `application/json` | Untuk request berbody JSON (bukan upload audio) |
| `Authorization` | `Bearer <token>` | Wajib untuk semua endpoint kecuali login |

**Format respons seragam:**

```json
{
  "success": true,
  "message": "Pesan untuk pengguna.",
  "data": { },
  "errors": null
}
```

Saat gagal: `success` = `false`, `data` = `null`, dan `errors` berisi detail validasi (objek `field -> daftar pesan`) bila ada.

**Kode status HTTP:**

| Kode | Arti | Tindakan frontend |
|---|---|---|
| 200 / 201 / 202 | Berhasil / dibuat / diterima (diproses di latar belakang) | Lanjut |
| 401 | Belum login, token salah, atau token kedaluwarsa | Arahkan ke halaman login |
| 403 | Fitur ditutup (mis. pendaftaran akun dimatikan oleh server) | Tampilkan `message` |
| 404 | Data tidak ditemukan (atau bukan milik pengguna) | Tampilkan pesan |
| 409 | Konflik status (mis. memo sedang diproses, atau belum `completed` saat export) | Tampilkan `message` |
| 422 | Validasi gagal | Tampilkan `errors` per field |
| 429 | Terlalu banyak percobaan (login, pendaftaran, atau ganti password) | Minta pengguna menunggu |
| 500 / 502 | Kesalahan server / layanan AI tidak terjangkau | Tampilkan `message`, boleh coba lagi |

**Nilai enum:**

- Status memo: `draft`, `pending`, `processing`, `completed`, `failed`
- Role pengguna: `admin`, `operator`, `verifier`
- Sumber peserta (`attendees[].source`): `manual`, `sigap_sync`

## 2. Alur penggunaan

```
Daftar atau Login -> simpan token
  -> Buat memo (status: draft)
  -> Upload audio (status: processing)
  -> Polling /status tiap 5-10 detik
       -> completed: ambil /preview, boleh edit ringkasan lewat PUT /memos/{id}
       -> failed   : tampilkan error_message, boleh upload ulang
  -> Export PDF / DOCX
```

## 3. Endpoint

### Auth

| Method | Endpoint | Login? | Fungsi |
|---|---|---|---|
| POST | `/api/auth/register` | Tidak | Daftar akun baru, langsung mengembalikan token |
| POST | `/api/auth/login` | Tidak | Login, mengembalikan token |
| GET | `/api/auth/me` | Ya | Data pengguna yang login |
| PUT | `/api/auth/profile` | Ya | Ubah nama pengguna |
| PUT | `/api/auth/password` | Ya | Ganti password |
| POST | `/api/auth/logout` | Ya | Cabut token |

**Register** body:

```json
{
  "name": "Siti Rahma",
  "email": "siti@test.com",
  "password": "rahasia123",
  "password_confirmation": "rahasia123",
  "registration_code": "KODE-DARI-ADMIN"
}
```

- Respons sukses **201**, bentuknya sama dengan login: `data.token`, `data.token_type`, `data.expires_at`, `data.user`. Token bisa langsung dipakai, jadi tidak perlu memanggil login lagi.
- Role akun baru selalu `operator`. Field `role` yang dikirim akan diabaikan.
- `name`, `email`, `password`, dan `password_confirmation` wajib. Email harus unik (huruf besar dan kecil dianggap sama). Password minimal 8 karakter, mengandung huruf dan angka, maksimal 72 karakter, dan harus sama dengan `password_confirmation`.
- `registration_code` **opsional di sisi aplikasi, tetapi wajib bila server mengaktifkan kode pendaftaran**. Tampilkan kolom ini di formulir sebagai kolom "Kode pendaftaran". Bila server tidak memakai kode, field ini diabaikan. Kode yang salah atau kosong (saat diwajibkan) menghasilkan 422 pada field `registration_code`.
- **403** berarti pendaftaran sedang ditutup oleh admin server. Tampilkan `message`-nya dan sembunyikan atau nonaktifkan formulir pendaftaran.
- **429** berarti sudah ada terlalu banyak pendaftaran dari alamat IP yang sama (maksimal 10 per jam).

**Login** body: `{ "email": "...", "password": "..." }`

Respons `data`: `token`, `token_type` ("Bearer"), `expires_at`, dan `user` (`id`, `name`, `email`, `role`). Token berlaku 7 hari. Login dibatasi 5 percobaan per menit.

**Ubah nama** (`PUT /api/auth/profile`) body: `{ "name": "Siti Rahma" }`

- Hanya `name` yang bisa diubah (wajib, maksimal 255 karakter). Email dan role tidak bisa diubah; field lain pada request diabaikan.
- Respons 200: `data` berisi `id`, `name`, `email`, `role` yang terbaru, jadi tampilan nama di navbar bisa langsung diperbarui.

**Ganti password** (`PUT /api/auth/password`) body:

```json
{
  "current_password": "rahasia123",
  "password": "passbaru456",
  "password_confirmation": "passbaru456"
}
```

- Semua field wajib. Password baru minimal 8 karakter, berisi huruf dan angka, maksimal 72 karakter, **harus berbeda** dari password saat ini, dan harus sama dengan `password_confirmation`.
- Password saat ini yang salah dijawab **422** pada field `current_password`.
- Setelah berhasil, **token di perangkat lain dicabut** (perangkat itu menerima 401 pada request berikutnya). Token yang sedang dipakai tetap berlaku, jadi pengguna tidak perlu login ulang di perangkat ini.
- Dibatasi **5 percobaan per menit** per pengguna (429).

### Memo

| Method | Endpoint | Fungsi |
|---|---|---|
| GET | `/api/memos` | Daftar memo (cari, filter, pagination) |
| POST | `/api/memos` | Buat memo baru (status `draft`) |
| GET | `/api/memos/{id}` | Detail memo (+ surat, peserta, audio job terakhir) |
| PUT | `/api/memos/{id}` | Ubah memo (boleh sebagian) |
| DELETE | `/api/memos/{id}` | Hapus memo |

`{id}` berupa UUID. Admin melihat semua memo, pengguna lain hanya memo miliknya.

**Query daftar memo (semua opsional):** `search`, `date_from`, `date_to` (format `YYYY-MM-DD`), `status`, `per_page` (1-50, default 15), `page`.

Respons daftar: `data.items[]` dan `data.meta` (`current_page`, `per_page`, `total`, `last_page`). Setiap item memuat data memo ditambah tiga field ringkas:

- `letter_number`: nomor surat, `null` bila memo tidak punya surat.
- `attendees_count`: jumlah peserta.
- `summary_excerpt`: cuplikan ringkasan berupa teks polos (tanpa tag HTML, maksimal sekitar 160 karakter, diakhiri `...` bila dipotong), `null` bila belum ada ringkasan.

Di daftar, `summary_text`, `ai_raw_json`, dan objek `letter` tidak disertakan. Untuk isi lengkap gunakan `GET /api/memos/{id}`.

**Body buat/ubah memo:**

```json
{
  "title": "Rapat Koordinasi Inovasi Daerah",
  "meeting_date": "2026-11-10",
  "meeting_time": "09:30",
  "meeting_end_time": "11:00",
  "location": "Ruang Rapat Brida",
  "leader_name": "Dr. Andi Pratama",
  "notetaker_name": "Siti Rahma",
  "agenda": "1. Pembukaan\n2. Pembahasan\n3. Penutup",
  "summary_text": "<p>(hanya saat ubah) hasil edit ringkasan, HTML</p>",
  "letter": {
    "letter_number": "005/123/Brida/XI/2026",
    "subject": "Undangan Rapat",
    "letter_date": "2026-11-05",
    "recipient": "Kepala Dinas Terkait",
    "opening_paragraph": "Dengan hormat, ...",
    "signer_name": "Dr. Andi Pratama",
    "signer_position": "Kepala Brida",
    "signer_rank": "Pembina Utama Muda"
  },
  "attendees": [
    { "name": "Budi Santoso", "agency_or_position": "Dinas Kominfo", "source": "manual" }
  ]
}
```

- Wajib saat membuat: `title`, `meeting_date`. Lainnya opsional.
- `meeting_time` (jam mulai) dan `meeting_end_time` (jam selesai) berformat `HH:MM` (24 jam). Bila keduanya ada, **jam selesai harus setelah jam mulai**, jika tidak dijawab 422 pada field `meeting_end_time`. Rapat yang melewati tengah malam belum didukung.
- `agenda`: teks bebas, maksimal 5000 karakter. Baris baru (`\n`) dipertahankan pada tampilan dan ekspor.
- Saat **ubah**, hanya field yang dikirim yang berubah. `attendees` yang dikirim **menggantikan seluruh** daftar lama. `letter: null` menghapus surat.
- `summary_text` hanya bisa diubah lewat endpoint ubah.
- Pada ubah memo, jam selesai dibandingkan dengan jam mulai yang berlaku setelah perubahan (yang dikirim, atau yang sudah tersimpan). `agenda: null` atau `meeting_end_time: null` mengosongkan isinya.
- **Format jam pada respons:** respons *buat memo* mengembalikan jam seperti yang dikirim (`09:30`), sedangkan *detail* dan *ubah memo* mengembalikan `HH:MM:SS` (`09:30:00`). Endpoint *preview* selalu `HH:MM`. Sebaiknya FE hanya memakai 5 karakter pertama.

### Audio & proses AI

| Method | Endpoint | Fungsi |
|---|---|---|
| POST | `/api/memos/{id}/upload-audio` | Unggah rekaman, mulai proses AI |
| GET | `/api/memos/{id}/status` | Status pemrosesan (untuk polling) |

**Upload:** `multipart/form-data` dengan field `audio` (mp3, wav, m4a, ogg; maksimal 100 MB). Jangan set `Content-Type` secara manual, biarkan browser mengisinya.

Respons 202: `data.memo_id`, `data.job_id`, `data.status` ("processing"). Memo yang sedang `pending`/`processing` menolak upload baru (409).

**Status** `data`: `memo_id`, `status`, `error_message`, `has_summary`, dan `audio_job` (`job_id`, `status`, `file_size`, `updated_at`). Lakukan polling sampai `status` = `completed` atau `failed`. Proses audio panjang bisa memakan waktu beberapa menit.

### Preview & export

| Method | Endpoint | Fungsi |
|---|---|---|
| GET | `/api/memos/{id}/preview` | Data lengkap untuk editor (status apa pun) |
| GET | `/api/memos/{id}/export/pdf` | Unduh PDF (hanya `completed`) |
| GET | `/api/memos/{id}/export/docx` | Unduh DOCX (hanya `completed`) |
| GET | `/api/memos/{id}/export/md` | Unduh Markdown (hanya `completed`) |
| GET | `/api/memos/{id}/export/txt` | Unduh teks biasa (hanya `completed`) |

**Preview** `data`: `memo` (dengan label tanggal/waktu siap tampil), `letter`, `attendees[]` (dengan nomor urut), `summary_html` (aman untuk ditampilkan), `transcript`, dan `can_export`.

**Isi tiap format:** PDF memuat surat pengantar (bila ada), notulen (informasi rapat, agenda, ringkasan), lalu daftar hadir. DOCX sama dengan PDF namun format ringkasan lebih sederhana. **Markdown dan teks** memuat informasi rapat, agenda, ringkasan, dan daftar hadir, **tanpa surat pengantar**. Pada Markdown dan teks, huruf tebal atau miring dan tabel pada ringkasan menjadi teks biasa; judul dan daftar dipertahankan.

**Export mengembalikan berkas biner (atau teks)**, bukan JSON. Karena butuh header `Authorization`, tombol unduh tidak bisa berupa `<a href>` biasa. Contoh:

```js
async function downloadFile(memoId, type, token) {
  const res = await fetch(`${BASE_URL}/api/memos/${memoId}/export/${type}`, {
    headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
  });

  if (!res.ok) {
    const err = await res.json(); // format respons error standar
    throw new Error(err.message);
  }

  const blob = await res.blob();
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = `notulen.${type}`; // type: 'pdf' | 'docx' | 'md' | 'txt'
  a.click();
  URL.revokeObjectURL(url);
}
```

## 4. Catatan untuk frontend

- **Daftar dan login:** keduanya mengembalikan `token` dengan bentuk respons yang sama, jadi satu fungsi penyimpan token cukup. Simpan `token`, kirim di setiap request. Jika menerima 401, hapus token dan arahkan ke login.
- **Formulir pendaftaran:** tampilkan error per field dari `errors` (email sudah terdaftar, password lemah, konfirmasi tidak cocok, kode salah). Pesan dalam bahasa Indonesia sudah siap tampil.
- **Ringkasan** disimpan sebagai HTML. Tampilkan `summary_html` dari endpoint preview (sudah dibersihkan). Saat menyimpan hasil edit, kirim HTML lewat `PUT /memos/{id}` field `summary_text`. Tag yang dipertahankan saat export: heading, paragraf, daftar, tebal/miring, tabel sederhana. Atribut (style, dll.) dibuang.
- **Memo `failed`:** `error_message` berisi pesan siap tampil. Pengguna boleh mengunggah audio lagi.
- **Webhook** (`/api/webhooks/nome-callback`) hanya dipakai oleh layanan AI, **jangan dipanggil dari frontend**.
- **Waktu rapat** ditampilkan dengan akhiran WITA pada label di endpoint preview. Label berupa rentang bila jam selesai ada ("09:30 - 11:00 WITA").
- **Halaman pengaturan:** nama diubah lewat `PUT /api/auth/profile`, password lewat `PUT /api/auth/password`. Email, foto, dan profesi belum bisa diubah dari backend, dan lupa password lewat email belum tersedia.
- **Halaman riwayat:** nomor surat, jumlah peserta, dan cuplikan ringkasan sudah tersedia langsung dari `GET /api/memos` (`letter_number`, `attendees_count`, `summary_excerpt`).
