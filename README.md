# Nome — Notulensi Rapat Otomatis

Nome mengubah rekaman rapat menjadi notulen: audio ditranskripsi (STT), dirangkum oleh LLM, lalu hasilnya dikirim ke aplikasi lewat webhook. Repo ini menggabungkan seluruh bagian proyek dalam satu tempat.

| Folder | Isi | Stack |
|---|---|---|
| [`ai/`](ai/) | Layanan inti: terima audio, transkripsi, rangkum, kirim webhook | Python 3.11, FastAPI, Celery, Redis, MySQL, FFmpeg |
| [`backend/`](backend/) | Contoh integrasi + API untuk UI: akun, memo, unggah audio, ekspor PDF/DOCX | Laravel 13, PHP 8.4, Sanctum |
| [`frontend/`](frontend/) | Antarmuka pengguna (aplikasi di `frontend/my-app/`) | Laravel Blade, Alpine.js, Tailwind 4, Vite |
| [`docs/`](docs/) | Kontrak API dan dokumentasi bersama | OpenAPI, Markdown |

```
Pengguna ──► frontend ──► backend ──POST audio──► ai ──► STT + LLM
                             ▲                     │
                             └──── webhook (HMAC) ─┘
```

## Menjalankan semua layanan

Butuh Docker Desktop (atau Docker Engine + Compose v2).

```bash
cp ai/.env.example ai/.env        # isi API key STT/LLM
cp .env.example .env              # port dan rahasia webhook AI -> backend
docker compose up -d --build
```

| Layanan | URL |
|---|---|
| Frontend | http://localhost:8080 |
| Backend | http://localhost:8000 |
| AI (Swagger) | http://localhost:8001/docs |

Tambahkan `--profile local` untuk menjalankan Ollama (LLM lokal tanpa API key). Backend dan frontend menyiapkan dirinya sendiri saat pertama kali jalan (`composer install`, `.env`, `key:generate`, `migrate`).

Akun pertama dibuat lewat backend (`POST /api/auth/register` atau seeder backend); halaman daftar di frontend hanya berisi petunjuk. Compose sudah mengisi `CORS_ALLOWED_ORIGINS` backend dengan alamat frontend dan menyamakan rahasia webhook di AI dan backend dari `NOME_WEBHOOK_SECRET`. Butuh PHP 8.4 bila menjalankan backend atau frontend tanpa Docker.

## Menjalankan satu bagian saja

Setiap folder tetap bisa berdiri sendiri, jadi instansi yang hanya butuh layanan AI cukup mengambil folder `ai/`:

- **AI:** `cd ai && cp .env.example .env && docker compose up -d` (lihat [ai/README.md](ai/README.md))
- **Backend:** `cd backend && composer setup && composer dev` (lihat [backend/README.md](backend/README.md))
- **Frontend:** `cd frontend/my-app && composer install && npm ci && composer dev`

## Kontrak API

Acuan bersama untuk ketiga bagian ada di [`docs/api/`](docs/api/). Perubahan pada request, response, atau webhook layanan AI harus mengubah kontrak ini di PR yang sama dengan kodenya.

## Cara berkontribusi

Lihat [docs/kontribusi.md](docs/kontribusi.md) untuk aturan branch, format commit, dan PR.

## Riwayat

Repo ini dibentuk dari tiga repo terpisah dengan `git subtree`, sehingga riwayat commit tiap anggota tetap ada:

- `ai/` dari `Lukman1085/Nome`
- `backend/` dari `Nome-unhas-ac-id/Nome_Back_End`
- `frontend/` dari `Nome-unhas-ac-id/Nome_Front_end`

Repo lama diarsipkan (read-only). Untuk melihat riwayat file sebelum penggabungan, pakai `git log --follow -- <path>` atau buka repo lamanya.
