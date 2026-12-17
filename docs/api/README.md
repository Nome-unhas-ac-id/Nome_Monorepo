# Kontrak API

`openapi.yaml` di folder ini adalah satu-satunya acuan untuk API layanan AI. Backend dan frontend mengikuti kontrak ini, bukan kode AI secara langsung.

## Aturan

- Ubah `openapi.yaml` di PR yang sama dengan perubahan kode yang memengaruhinya (request, response, webhook, nama field, kode status).
- Perubahan yang memutus klien lama (mengganti atau menghapus field) butuh persetujuan pemilik `ai/` dan `backend/`.
- Lihat versi yang tampil di aplikasi: FastAPI menyajikan Swagger di `http://localhost:8001/docs`. Bila berbeda dengan file ini, yang benar adalah file ini dan kodenya perlu disesuaikan.

## Melihat kontrak

Buka `openapi.yaml` di https://editor.swagger.io (File > Import file), atau pasang ekstensi OpenAPI di VS Code.

## Isi folder

| File | Isi |
|---|---|
| `openapi.yaml` | Kontrak layanan AI (endpoint, skema hasil, webhook) |
| `backend.md` | Endpoint API backend yang dipakai frontend (pindahkan dari `backend/docs/API_Backend_Notulensi.md` bila tim setuju) |
