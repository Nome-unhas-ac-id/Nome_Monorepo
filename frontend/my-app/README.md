# Nome Frontend

Antarmuka web (Blade + Alpine.js + Tailwind) untuk sistem notulensi rapat otomatis Nome.
Aplikasi ini **hanya UI**: semua data (akun, memo, unggah audio, status AI, ekspor) diambil
dari backend Laravel di repo [`Nome_Back_End`](https://github.com/Nome-unhas-ac-id/Nome_Back_End).
Frontend tidak menyimpan data rapat dan tidak berbicara langsung dengan layanan AI.

```
Browser (frontend ini) --REST/JSON + Bearer token--> Nome_Back_End --audio + webhook--> Nome (layanan AI)
```

## Menjalankan secara lokal

1. Jalankan backend lebih dulu (lihat README `Nome_Back_End`), misalnya di `http://localhost:8000`.
   Di `.env` backend, izinkan origin frontend:

   ```dotenv
   CORS_ALLOWED_ORIGINS=http://localhost:8080
   ```

2. Dari folder `my-app/`:

   ```sh
   composer install
   npm ci
   cp .env.example .env
   php artisan key:generate
   php artisan migrate      # hanya tabel bawaan Laravel (session, cache)
   npm run build
   composer dev             # server di http://localhost:8080 + Vite
   ```

3. Atur alamat backend di `.env`:

   ```dotenv
   NOME_BACKEND_URL=http://localhost:8000
   ```

   Nilai ini dicetak ke `<meta name="nome-api-base">` di setiap halaman, lalu dipakai
   `public/js/api-client.js`. Bila dikosongkan, klien memanggil `/api/` di origin yang sama
   (berguna bila backend dan frontend disajikan di balik satu reverse proxy).
   Bila backend dibuka lewat ngrok gratis, klien otomatis mengirim header
   `ngrok-skip-browser-warning`.

Akun dibuat di backend (pendaftaran atau seeder backend). Token Bearer disimpan di
`sessionStorage` tab yang aktif dan dicabut saat logout.

## Endpoint backend yang dipakai

| Halaman | Endpoint (`NOME_BACKEND_URL/api/...`) |
| --- | --- |
| Login, sesi | `POST auth/login`, `GET auth/me`, `POST auth/logout` |
| Riwayat | `GET memos?page&per_page&search&status&date_from&date_to` |
| Tambah memo | `POST memos`, `PUT memos/{id}`, `POST memos/{id}/upload-audio` |
| Preview dan editor | `GET memos/{id}/preview`, `GET memos/{id}/status`, `PUT memos/{id}`, `DELETE memos/{id}` |
| Ekspor | `GET memos/{id}/export/pdf`, `GET memos/{id}/export/docx` |

Dokumentasi lengkap ada di `docs/API_Backend_Notulensi.md` milik repo backend.

## Tes

```sh
php artisan test --compact
vendor/bin/pint --test
npm run build
```

## Deploy

`vercel.json` dan `api/index.php` menyajikan halaman ini di Vercel. Karena frontend tidak
lagi menyimpan data, cukup atur `APP_KEY` dan `NOME_BACKEND_URL` di host, lalu tambahkan
origin Vercel ke `CORS_ALLOWED_ORIGINS` di backend.
