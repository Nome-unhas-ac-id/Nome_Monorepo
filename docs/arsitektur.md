# Arsitektur

## Pembagian peran

| Bagian | Peran | Tidak boleh |
|---|---|---|
| `ai/` | Layanan inti: audio masuk, notulen keluar. Satu-satunya yang memanggil STT dan LLM | Menyimpan data pengguna atau memo |
| `backend/` | Contoh integrasi untuk website instansi + API untuk UI. Menyimpan akun, memo, dan hasil AI | Memanggil STT/LLM langsung |
| `frontend/` | UI. Semua data lewat API backend | Punya database, migrasi, atau pemanggil AI sendiri |

## Alur unggah audio

1. Frontend mengunggah audio ke backend.
2. Backend mengirim `POST /api/v1/transcriptions` ke AI dengan `webhook_url`, lalu menyimpan `job_id` yang dikembalikan AI.
3. Worker AI memotong audio, mentranskripsi, dan merangkum.
4. AI mengirim hasil ke `webhook_url` dengan header `X-Webhook-Signature` (HMAC SHA-256).
5. Backend memverifikasi signature, menyimpan hasil, dan frontend menampilkannya.
6. Bila webhook tidak sampai, scheduler backend menanyakan status ke `GET /api/v1/transcriptions/{job_id}`.

## Port pengembangan

| Layanan | Port host |
|---|---|
| Backend | 8000 |
| AI | 8001 |
| Frontend | 8080 |
| Ollama (opsional) | 11434 |
