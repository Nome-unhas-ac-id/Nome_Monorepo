# 🎙️ AI Meeting Minutes Generator

> Microservice asinkron berbasis FastAPI untuk mentranskripsi dan merangkum audio rapat secara otomatis, didukung arsitektur multi-provider yang fleksibel.

[![Python](https://img.shields.io/badge/Python-3.11-blue?logo=python)](https://python.org)
[![FastAPI](https://img.shields.io/badge/FastAPI-0.100+-green?logo=fastapi)](https://fastapi.tiangolo.com)
[![Celery](https://img.shields.io/badge/Celery-5.x-brightgreen?logo=celery)](https://docs.celeryq.dev)
[![MySQL](https://img.shields.io/badge/MySQL-8.0-orange?logo=mysql)](https://mysql.com)
[![Redis](https://img.shields.io/badge/Redis-alpine-red?logo=redis)](https://redis.io)
[![Docker](https://img.shields.io/badge/Docker-Compose-blue?logo=docker)](https://docker.com)

---

## Daftar Isi

- [🚀 Project Overview](#-project-overview)
- [🏗️ Architecture & Tech Stack](#️-architecture--tech-stack)
- [✨ Key Features](#-key-features)
- [⚙️ Environment Variables](#️-environment-variables)
- [🚀 Getting Started (Deployment Guide)](#-getting-started-deployment-guide)
- [📡 API Documentation](#-api-documentation)
- [🛠️ Troubleshooting & Known Issues](#️-troubleshooting--known-issues)

---

## 🚀 Project Overview

**AI Meeting Minutes Generator** adalah sebuah microservice yang dirancang untuk mengotomatisasi proses transkripsi audio rapat dan pembuatan notulen terstruktur. Sistem ini dibangun dengan pola **asinkron** menggunakan FastAPI sebagai *gateway* HTTP dan Celery sebagai *task queue* yang terisolasi.

Keunggulan utama sistem ini terletak pada **Pola Factory Multi-Provider**, yang memungkinkan layanan untuk beralih antara penyedia API cloud (seperti **Groq**, **Google Gemini**, dan **OpenAI**) maupun model yang berjalan secara lokal (via **Ollama** dan **faster-whisper**) — baik sebagai pilihan utama (*primary*) maupun sebagai cadangan otomatis (*fallback*) tanpa perlu mengubah kode.

**Alur Kerja Singkat:**
1. Klien mengunggah file audio rapat.
2. FastAPI segera merespons dengan `job_id` (non-blocking, **202 Accepted**).
3. Celery Worker memproses audio di latar belakang: memotong (*chunking*) → mentranskripsikan → merangkum dengan LLM.
4. Hasil disimpan di MySQL dan dapat diambil kapan saja via `job_id`.

---

## 🏗️ Architecture & Tech Stack

### Tech Stack

| Komponen | Teknologi | Versi | Peran |
|---|---|---|---|
| **API Gateway** | FastAPI + Uvicorn | Latest | Menerima request HTTP, mengelola job record |
| **Task Queue** | Celery | 5.x | Orkestrasi pemrosesan audio secara asinkron |
| **Message Broker** | Redis | alpine | Antrian pesan antara FastAPI dan Celery |
| **Database** | MySQL | 8.0 | Penyimpanan persisten job record & hasil |
| **Reverse Proxy** | Nginx | alpine | Proxy, batas ukuran file (500 MB), timeout |
| **STT Cloud** | Groq Whisper, OpenAI Whisper | - | Transkripsi audio via API cloud |
| **STT Lokal** | faster-whisper | - | Transkripsi audio via model lokal (CPU) |
| **LLM Gateway** | LiteLLM | Latest | Abstraksi universal untuk semua provider LLM |
| **LLM Lokal** | Ollama | Latest | Menjalankan model LLM secara lokal |
| **Audio Processing** | FFmpeg | System | Downsampling & chunking file audio |
| **Container** | Docker + Docker Compose | - | Orkestrasi seluruh layanan |

### Diagram Alur Sistem

```mermaid
sequenceDiagram
    participant Client as 🖥️ Client (Frontend)
    participant Nginx as 🔀 Nginx (Port 8000)
    participant FastAPI as ⚡ FastAPI App
    participant Redis as 📨 Redis (Broker)
    participant Worker as ⚙️ Celery Worker
    participant STT as 🎤 STT Provider
    participant LLM as 🧠 LLM Provider
    participant MySQL as 🗄️ MySQL

    Client->>Nginx: POST /api/v1/transcriptions (audio file, max 500MB)
    Nginx->>FastAPI: Proxy request (timeout 300s)
    FastAPI->>MySQL: INSERT job_record (status=pending)
    FastAPI->>Redis: Enqueue task process_audio_job(job_id)
    FastAPI-->>Client: 202 Accepted {job_id, status: "pending"}

    Note over Redis,Worker: Pemrosesan Asinkron (Non-Blocking)

    Redis->>Worker: Dequeue task
    Worker->>MySQL: UPDATE status=processing
    Worker->>Worker: FFmpeg: Downsample & Chunk Audio (10 mnt/chunk)
    Worker->>STT: Transkripsi chunk[] (Primary → Fallback)
    STT-->>Worker: Teks transkrip
    Worker->>LLM: Generate notulen dari transkrip (Primary → Fallback)
    LLM-->>Worker: Notulen terstruktur
    Worker->>MySQL: UPDATE transcript, structured_minutes, status=completed
    Worker-->>Client: (Opsional) POST ke webhook_url

    Client->>Nginx: GET /api/v1/transcriptions/{job_id}
    Nginx->>FastAPI: Proxy request
    FastAPI->>MySQL: SELECT job_record
    FastAPI-->>Client: 200 OK {transcript, structured_minutes, status}
```

### Struktur Direktori

```
.
├── app/
│   ├── api/v1/
│   │   ├── health.py            # Health check endpoint
│   │   └── transcriptions.py    # Endpoint utama (POST & GET)
│   ├── core/
│   │   └── config.py            # Konfigurasi via environment variables
│   ├── database/
│   │   └── session.py           # SQLAlchemy session factory
│   ├── models/
│   │   └── job_record.py        # ORM model: tabel job_records
│   ├── schemas/
│   │   └── transcription.py     # Pydantic schemas (request/response)
│   ├── services/
│   │   ├── audio_processor.py   # FFmpeg: downsampling & chunking
│   │   ├── stt_factory.py       # Factory Pattern: Groq/OpenAI/LocalWhisper + skor keyakinan
│   │   ├── llm_factory.py       # Factory Pattern: LiteLLM (semua provider LLM)
│   │   ├── lexicon.py           # Kamus dialek -> prompt STT, glosarium opsional
│   │   └── transcript_cleaner.py # Tahap kedua: transkrip baku + entitas (uncertain)
│   ├── resources/
│   │   └── kamus_makassar.json  # Kamus bawaan Makassar/Sulsel (boleh ditambah)
│   ├── worker/
│   │   └── tasks.py             # Celery task: orkestrasi pemrosesan
│   └── main.py                  # Titik masuk aplikasi FastAPI
├── docker/
│   ├── nginx/
│   │   └── default.conf         # Konfigurasi Nginx (timeout, ukuran body)
│   └── python/
│       └── Dockerfile           # Image Python 3.11 + FFmpeg
├── scripts/
│   └── setup_local_models.sh    # Skrip otomatis pull model Ollama
├── docker-compose.yml
├── requirements.txt
└── .env.example
```

---

## ✨ Key Features

- **🔄 Arsitektur Asinkron Penuh** — Klien mendapat respons instan (`202 Accepted`) dengan `job_id`. Pemrosesan berjalan sepenuhnya di Celery Worker secara terisolasi, sehingga API tidak pernah *blocking*.

- **🏭 Pola Factory Multi-Provider (STT & LLM)** — Strategi *Primary + Fallback* otomatis. Jika provider utama gagal (misal: API Key habis kuota, *timeout*), sistem secara transparan beralih ke provider cadangan tanpa intervensi manual.

- **🎤 Dukungan STT Multi-Provider**
  - `groq` — Groq API (default `whisper-large-v3-turbo`, sangat cepat)
  - `openai` — OpenAI API (default `gpt-transcribe`)
  - `local` — faster-whisper pada CPU lokal (default `small`, tanpa biaya API)

- **🧠 Dukungan LLM Universal via LiteLLM** — Satu antarmuka untuk semua provider: Google Gemini, Groq (Llama), OpenAI (GPT), Anthropic (Claude), OpenRouter, dan Ollama (model lokal).

- **🗣️ Dialek Makassar/Sulsel Otomatis** — Pengguna cukup mengunggah audio, tanpa mengisi istilah apa pun:
  1. Kamus bawaan (`app/resources/kamus_makassar.json`: partikel *ji, mi, ki, pale, di'*, sapaan, nama tempat Sulsel) dikirim sebagai prompt ke semua provider STT, dengan bahasa `id`.
  2. Bila provider memberi skor keyakinan (Groq/OpenAI `whisper-*` per segmen, `gpt-*-transcribe` per token, faster-whisper per kata), bagian yang skornya rendah ditandai.
  3. LLM merapikan transkrip ke bahasa Indonesia baku (`clean_transcript`) dan mengekstrak nama orang, tempat, organisasi, dan istilah (`entities`). LLM dilarang menebak: entitas ragu diberi `uncertain: true`, yang tak terbaca ditulis `[tidak jelas]`. Entitas dari bagian yang skor STT-nya rendah selalu dipaksa `uncertain: true` oleh kode.
  4. Notulen dibuat dari transkrip yang sudah rapi; nama yang ragu ditulis dengan `(?)`.

  Field `glossary` (opsional) menambah ejaan resmi milik pengguna. JSON rusak dari LLM tidak menggagalkan job; bagian itu memakai teks mentah.

- **🎧 Penanganan File Audio Besar (hingga 500 MB)** — Nginx dikonfigurasi dengan `client_max_body_size 500M` dan timeout 300 detik. Audio secara otomatis di-*downsample* (16 kHz mono) dan dipotong menjadi segmen 10 menit sebelum diproses.

- **🔔 Webhook Notification** — Setelah job selesai (berhasil maupun gagal), sistem dapat mengirimkan notifikasi POST ke URL webhook yang disediakan klien, memungkinkan integrasi *real-time* tanpa perlu *polling*.

- **🏠 Mode Lokal Sepenuhnya (Offline)** — Dengan mengaktifkan profil `local` pada Docker Compose, Ollama akan berjalan sebagai container terpisah. Semua inferensi STT dan LLM dapat dilakukan tanpa koneksi internet atau biaya API.

- **🧹 Pembersihan Storage Otomatis** — Direktori chunk audio sementara secara otomatis dihapus setelah pemrosesan selesai untuk menghemat ruang disk.

---

## ⚙️ Environment Variables

Salin file `.env.example` ke `.env` dan isi nilainya sesuai lingkungan.

```bash
cp .env.example .env
```

> [!CAUTION]
> **Jangan pernah** meng-*commit* file `.env` ke version control. File ini sudah terdaftar di `.gitignore`.

### Tabel Variabel Lingkungan

#### 🗄️ Database & Broker

| Variabel | Contoh Nilai | Wajib | Deskripsi |
|---|---|:---:|---|
| `DB_USERNAME` | `srs_user` | ✅ | Username database MySQL |
| `DB_PASSWORD` | `secret` | ✅ | Password database MySQL |
| `DB_DATABASE` | `srs_db` | ✅ | Nama database MySQL |
| `DATABASE_URL` | `mysql+pymysql://srs_user:secret@db:3306/srs_db` | ✅ | Connection string SQLAlchemy (host `db` = nama service Docker) |
| `CELERY_BROKER_URL` | `redis://redis:6379/0` | ✅ | URL broker Redis untuk Celery (host `redis` = nama service Docker) |

#### 🔄 Provider & Model

Setiap provider punya **model default** sendiri. Pengguna boleh memilih provider dan/atau
model lain per unggahan (field `stt_provider`, `stt_model`, `llm_provider`, `llm_model`;
daftarnya di `GET /api/v1/providers` atau `POST /api/v1/providers/catalog`). Yang tidak
dipilih memakai pengaturan di bawah.

**Hanya provider yang siap yang bisa dipakai:** provider cloud siap bila punya API key
(milik pengguna lewat field `api_keys`, atau dari `.env`) yang tidak ditolak provider;
provider lokal siap bila modelnya sudah diunduh. Bila `PRIMARY_*` belum siap, dipakai
provider pertama yang siap. Bila tidak ada sama sekali, unggahan ditolak `422` dengan
pesan agar pengguna memasukkan minimal 1 API key atau mengunduh model lokal.

**Daftar model mengikuti API key:** `POST /api/v1/providers/catalog` mengambil daftar model
langsung dari API provider (OpenAI, Gemini, Anthropic, Groq, OpenRouter) dengan key yang
dipakai, lalu menyimpannya di memori selama `MODEL_CATALOG_TTL` detik (bawaan 600). Default
provider dipakai bila disediakan key tersebut; bila tidak, saran berikutnya atau model
pertama. Bila provider tidak terjangkau, daftar saran bawaan yang ditampilkan.

| Variabel | Nilai yang Valid | Default | Deskripsi |
|---|---|---|---|
| `PRIMARY_STT` | `groq` \| `openai` \| `gemini` \| `openrouter` \| `local`, atau `provider/model` | `groq` | Provider STT bila pengguna tidak memilih |
| `FALLBACK_STT` | sama, atau kosong/`none` | `local` | Cadangan bila STT pilihan gagal |
| `PRIMARY_LLM` | `gemini` \| `openai` \| `groq` \| `anthropic` \| `openrouter` \| `ollama`, atau `provider/model` | `gemini` | Provider LLM bila pengguna tidak memilih |
| `FALLBACK_LLM` | sama, atau kosong/`none` | `ollama` | Cadangan bila LLM pilihan gagal |

Nama lama tetap diterima: `groq-whisper`, `openai-whisper`, `local-whisper`, dan string
LiteLLM seperti `gemini/gemini-3.8-flash`, `ollama/qwen3:4b`, `gpt-4o-mini`, `claude-...`.

**Model default per provider** (ganti lewat variabel di kolom kiri):

| Jenis | Provider | Variabel | Default | API key |
|---|---|---|---|---|
| STT | `groq` | `STT_GROQ_MODEL` | `whisper-large-v3-turbo` | `GROQ_API_KEY` |
| STT | `openai` | `STT_OPENAI_MODEL` | `gpt-transcribe` | `OPENAI_API_KEY` |
| STT | `gemini` (audio ke model multimodal) | `STT_GEMINI_MODEL` | `gemini-3.8-flash` | `GEMINI_API_KEY` |
| STT | `openrouter` (model yang menerima audio) | `STT_OPENROUTER_MODEL` | `google/gemini-3.8-flash` | `OPENROUTER_API_KEY` |
| STT | `local` (faster-whisper) | `STT_LOCAL_MODEL` | `small` | — |
| LLM | `gemini` | `LLM_GEMINI_MODEL` | `gemini-3.8-flash` | `GEMINI_API_KEY` |
| LLM | `openai` | `LLM_OPENAI_MODEL` | `gpt-5.4-mini` | `OPENAI_API_KEY` |
| LLM | `groq` | `LLM_GROQ_MODEL` | `openai/gpt-oss-120b` | `GROQ_API_KEY` |
| LLM | `anthropic` | `LLM_ANTHROPIC_MODEL` | `claude-haiku-5-5` | `CLAUDE_API_KEY` |
| LLM | `openrouter` | `LLM_OPENROUTER_MODEL` | `openai/gpt-oss-120b` | `OPENROUTER_API_KEY` |
| LLM | `ollama` (lokal) | `LLM_OLLAMA_MODEL` | `qwen3:4b` | — |

STT `gemini` dan `openrouter` mengirim potongan audio (mp3, 10 menit) ke model multimodal
dengan perintah transkripsi; keduanya tidak memberi skor keyakinan per kata.

**Model lokal** hanya bisa dipilih bila sudah terpasang. Pengguna dapat mengunduhnya dari
halaman Pengaturan (`POST /api/v1/local-models`), terbatas pada daftar berikut:

| Variabel | Default | Deskripsi |
|---|---|---|
| `LOCAL_STT_DOWNLOADS` | `tiny,base,small,medium,large-v3-turbo,large-v3` | Model faster-whisper yang boleh diunduh |
| `OLLAMA_DOWNLOADS` | `qwen3:1.7b,qwen3:4b,qwen3:8b,gemma3:4b,llama3.2:3b` | Model Ollama yang boleh di-*pull* |

Model default (`STT_LOCAL_MODEL`, `LLM_OLLAMA_MODEL`) selalu termasuk. Model Whisper
disimpan di cache Hugging Face; di Docker Compose cache ini adalah volume `whisper_models`
yang dibagi antara `ai-api` (yang mengunduh) dan `ai-worker` (yang memakai). Status unduhan
yang sedang berjalan disimpan di memori proses API.

#### 🔑 API Keys (Cloud Providers)

Pengguna menyimpan API key sendiri di halaman Pengaturan aplikasi; backend meneruskannya
per permintaan (field `api_keys`) dan key itu didahulukan dari key `.env`. Key pengguna
hanya dibawa pesan Celery untuk job tersebut dan tidak disimpan di database layanan AI.
Key di `.env` di bawah bersifat opsional dan berlaku untuk semua pengguna. Key kosong
atau yang ditolak provider membuat provider ditandai belum siap dan ditolak (HTTP 422)
bila dipilih. Jangan biarkan nilai contoh seperti `sk-...`.

| Variabel | Deskripsi | Kapan Dibutuhkan |
|---|---|---|
| `GROQ_API_KEY` | Kunci API dari [console.groq.com](https://console.groq.com) | STT atau LLM `groq` |
| `GEMINI_API_KEY` | Kunci API dari [aistudio.google.com](https://aistudio.google.com) | STT atau LLM `gemini` |
| `OPENAI_API_KEY` | Kunci API dari [platform.openai.com](https://platform.openai.com) | STT atau LLM `openai` |
| `CLAUDE_API_KEY` | Kunci API dari [console.anthropic.com](https://console.anthropic.com) | LLM `anthropic` |
| `OPENROUTER_API_KEY` | Kunci API dari [openrouter.ai](https://openrouter.ai) | STT atau LLM `openrouter` |

#### 🏠 Konfigurasi Model Lokal

| Variabel | Contoh Nilai | Default | Deskripsi |
|---|---|---|---|
| `OLLAMA_BASE_URL` | `http://ollama:11434` | `http://ollama:11434` | URL endpoint Ollama. Ganti ke `http://host.docker.internal:11434` jika Ollama berjalan di host, bukan di container |
| `DEFAULT_LOCAL_STT_MODEL` | `small` | — | Nama lama `STT_LOCAL_MODEL`; dibaca bila yang baru kosong |
| `DEFAULT_LOCAL_LLM_MODEL` | `qwen3:4b` | — | Nama lama `LLM_OLLAMA_MODEL`; dibaca bila yang baru kosong |
| `DOWNLOAD_LOCAL_LLM` | `true` \| `false` | `false` | Jika `true`, skrip `setup_local_models.sh` akan otomatis menarik model Ollama default |
| `OLLAMA_NUM_CTX` | `8192` | `8192` | Panjang konteks Ollama (token). Default bawaan Ollama memotong prompt panjang diam-diam |

#### 🗣️ Dialek & Perapian Transkrip

Semua aktif secara default; pengguna tidak perlu mengisi apa pun.

| Variabel | Default | Deskripsi |
|---|---|---|
| `STT_LANGUAGE` | `id` | Bahasa audio untuk STT. Kosongkan untuk deteksi otomatis |
| `STT_DIALECT_PROMPT` | `true` | Kirim kamus bawaan Makassar/Sulsel sebagai prompt STT (dipangkas ±200 token) |
| `STT_LOW_CONFIDENCE` | `0.4` | Ambang skor keyakinan STT (0–1); di bawahnya kata ditandai ragu |
| `TRANSCRIPT_CLEANUP` | `true` | Tahap kedua LLM: rapikan transkrip + ekstrak entitas. `false` = notulen langsung dari transkrip mentah |
| `CLEANUP_CHUNK_CHARS` | `3000` | Panjang potongan transkrip per panggilan LLM saat merapikan |

Kamus bisa ditambah di `app/resources/kamus_makassar.json` tanpa mengubah kode.

#### 📁 Storage Paths (Opsional)

| Variabel | Default | Deskripsi |
|---|---|---|
| `AUDIO_DIR` | `/app/audio_data/` | Direktori penyimpanan file audio yang diunggah |
| `AUDIO_CHUNK_DIR` | `/app/audio_chunks/` | Direktori penyimpanan chunk audio sementara (dihapus otomatis) |

---

## 🚀 Getting Started (Deployment Guide)

### Prasyarat

Pastikan perangkat lunak berikut sudah terpasang:

- [Docker Desktop](https://www.docker.com/products/docker-desktop/) (v24+) dengan Docker Compose Plugin
- Git

### Langkah 1: Persiapan

```bash
# Clone repositori
git clone <repository-url>
cd Nome

# Salin file konfigurasi environment
cp .env.example .env
```

Buka file `.env` menggunakan editor teks dan isi variabel yang diperlukan, minimal:
- `DB_PASSWORD` (ganti nilai default `secret`)
- API Key yang sesuai dengan provider yang dipilih

---

### ⚡ Opsi A: Cloud Only (Ringan — Direkomendasikan)

Mode ini menjalankan semua layanan **kecuali** Ollama. Transkripsi dan ringkasan dilakukan via API cloud. Cocok untuk *deployment* server dengan resource terbatas.

**Pastikan di `.env`:**
```dotenv
PRIMARY_STT=groq
FALLBACK_STT=local
PRIMARY_LLM=gemini
FALLBACK_LLM=groq   # Atau provider cloud lain sebagai fallback
GROQ_API_KEY=gsk_...
GEMINI_API_KEY=AIzaSy...
```

**Jalankan:**
```bash
docker compose up -d
```

Layanan yang akan berjalan: `app`, `worker`, `nginx`, `db`, `redis`.

---

### 🏠 Opsi B: Local Model — Ollama (Mode Offline)

Mode ini mengaktifkan container Ollama menggunakan Docker Compose Profile `local`. Cocok untuk lingkungan yang membutuhkan privasi data penuh atau tidak memiliki akses internet.

> [!IMPORTANT]
> Mode ini membutuhkan RAM yang cukup besar. Model `qwen3:4b` memerlukan minimal **8 GB RAM**, sedangkan `qwen2.5:14b` memerlukan minimal **16 GB RAM**.

**Langkah 1 — Konfigurasi `.env` untuk Ollama Docker:**
```dotenv
PRIMARY_LLM=ollama
FALLBACK_LLM=none
OLLAMA_BASE_URL=http://ollama:11434   # Gunakan nama service Docker, bukan host.docker.internal
DOWNLOAD_LOCAL_LLM=true
LLM_OLLAMA_MODEL=qwen3:4b
```

**Langkah 2 — Jalankan dengan profil `local`:**
```bash
docker compose --profile local up -d
```

Layanan yang akan berjalan: `app`, `worker`, `nginx`, `db`, `redis`, **`ollama`**.

**Langkah 3 — Tarik model ke dalam container Ollama:**

*Opsi 3a: Menggunakan skrip otomatis (baca nilai dari `.env`):*
```bash
bash scripts/setup_local_models.sh
```

*Opsi 3b: Menarik model secara manual:*
```bash
# Ganti qwen3:4b dengan model yang Anda inginkan
docker compose exec ollama ollama pull qwen3:4b

# Verifikasi model sudah tersedia
docker compose exec ollama ollama list
```

---

### Langkah Verifikasi

Setelah semua container berjalan, verifikasi status layanan:

```bash
# Cek status semua container
docker compose ps

# Cek log aplikasi secara real-time
docker compose logs -f app worker

# Uji health check endpoint
curl http://localhost:8000/api/v1/health/providers
```

> [!NOTE]
> Pada *booting* pertama, MySQL membutuhkan waktu 30–60 detik untuk menginisialisasi. Lihat bagian [Troubleshooting](#️-troubleshooting--known-issues) jika terjadi error koneksi.

---

## 📡 API Documentation

Swagger UI interaktif tersedia di: **`http://<host>:8000/docs`**

Kontrak API yang menjadi acuan backend dan frontend ada di [`docs/api/openapi.yaml`](../docs/api/openapi.yaml). Perubahan endpoint, nama field, atau payload webhook harus memperbarui file itu lebih dulu.

> [!IMPORTANT]
> Tulis path **tanpa** garis miring di akhir (`/api/v1/transcriptions`). Dengan garis miring, FastAPI membalas redirect `307` yang di belakang Nginx bisa mengarah ke host tanpa port dan membuat unggahan gagal.

> [!TIP]
> Saat menggunakan Ngrok atau URL publik, ganti `<host>` dengan URL Ngrok Anda. Lihat [panduan Ngrok](#menggunakan-ngrok-untuk-integrasi-frontend) di bagian Troubleshooting.

---

### `POST /api/v1/transcriptions`

Mengunggah file audio rapat dan mendaftarkan job transkripsi. Endpoint ini bersifat **non-blocking** — respons langsung dikirim tanpa menunggu pemrosesan selesai.

**Request**

| Properti | Nilai |
|---|---|
| Method | `POST` |
| Content-Type | `multipart/form-data` |
| Batas Ukuran File | **500 MB** (dikonfigurasi di Nginx) |

**Form Fields**

| Field | Tipe | Wajib | Deskripsi |
|---|:---:|:---:|---|
| `audio` | `file` | ✅ | File audio rapat. Format yang didukung: `.mp3`, `.wav`, `.m4a`, `.ogg`, `.flac`, dll. |
| `stt_provider` | `string` | ❌ | Provider STT untuk job ini: `groq` \| `openai` \| `gemini` \| `openrouter` \| `local`. Kosong = `PRIMARY_STT` bila siap, selain itu provider pertama yang siap. |
| `stt_model` | `string` | ❌ | Model STT. Kosong = model default provider (lihat tabel *Model default per provider*). |
| `llm_provider` | `string` | ❌ | Provider LLM: `gemini` \| `openai` \| `groq` \| `anthropic` \| `openrouter` \| `ollama`. Kosong = `PRIMARY_LLM`. |
| `llm_model` | `string` | ❌ | Model LLM tanpa awalan provider (mis. `qwen3:8b`). Kosong = model default provider. |
| `webhook_url` | `string (URL)` | ❌ | URL yang akan dipanggil via HTTP POST saat job selesai (berhasil maupun gagal). |
| `api_keys` | `string (JSON)` | ❌ | API key pengguna, mis. `{"gemini": "...", "openai": "..."}` (`gemini`, `openai`, `anthropic`, `groq`, `openrouter`). Didahulukan dari key `.env`; tidak disimpan. |

**Contoh Request (cURL)**

```bash
# Upload dengan provider default (dari .env)
curl -X POST http://localhost:8000/api/v1/transcriptions \
  -F "audio=@/path/to/rapat_bulanan.mp3"

# Upload dengan override provider spesifik
curl -X POST http://localhost:8000/api/v1/transcriptions \
  -F "audio=@/path/to/rapat_bulanan.mp3" \
  -F "stt_provider=local" -F "stt_model=medium" \
  -F "llm_provider=ollama" \
  -F "webhook_url=https://yourapp.com/api/callbacks/meeting-done"
```

**Response: `202 Accepted`**

```json
{
  "job_id": "a1b2c3d4-e5f6-7890-abcd-ef1234567890",
  "status": "pending",
  "message": "Audio received and job is now pending.",
  "stt_provider": "local",
  "stt_model": "medium",
  "llm_provider": "ollama",
  "llm_model": "qwen3:4b"
}
```

Pilihan yang tidak dikenal, nama model yang tidak valid, provider cloud tanpa API key (atau
dengan key yang ditolak provider), model lokal yang belum diunduh, atau belum adanya satu pun
provider yang siap dibalas `422` dengan `{"detail": "<pesan>"}` dan job tidak dibuat. Daftar
pilihan beserta model default: `GET /api/v1/providers` atau `POST /api/v1/providers/catalog`.

Endpoint pendukung:

| Endpoint | Fungsi |
|---|---|
| `POST /api/v1/providers/catalog` | Seperti `GET /api/v1/providers`, dengan `{"api_keys": {...}}` milik pengguna. Berisi `ready` dan `message` per jenis bila belum ada model yang bisa dipakai. |
| `POST /api/v1/providers/verify-key` | `{"provider", "api_key"}` → `valid`: `true` / `false` (ditolak) / `null` (provider tidak terjangkau). |
| `GET /api/v1/local-models` | Model Whisper dan Ollama yang terpasang / bisa diunduh, dengan status dan progres unduhan. |
| `POST /api/v1/local-models` | `{"kind": "stt"\|"llm", "model"}` → mulai unduh di latar belakang (202). |

> [!IMPORTANT]
> Simpan nilai `job_id` dari respons ini untuk mengambil hasil di langkah berikutnya.

---

### `GET /api/v1/transcriptions/{job_id}`

Mengambil status terkini dan hasil akhir dari sebuah job berdasarkan `job_id`.

**Request**

| Properti | Nilai |
|---|---|
| Method | `GET` |
| URL Parameter | `job_id` (UUID) — diperoleh dari respons `POST` di atas |

**Contoh Request (cURL)**

```bash
curl http://localhost:8000/api/v1/transcriptions/a1b2c3d4-e5f6-7890-abcd-ef1234567890
```

**Response: `200 OK`**

Nilai field `status` menunjukkan kondisi job saat ini:

| Status | Deskripsi |
|---|---|
| `pending` | Job telah terdaftar, menunggu giliran di antrian |
| `processing` | Celery Worker sedang memproses audio |
| `completed` | Selesai; `transcript` dan `structured_minutes` sudah tersedia |
| `failed` | Gagal; semua provider (primary & fallback) mengalami error |

**Contoh Response saat `completed`:**

```json
{
  "job_id": "a1b2c3d4-e5f6-7890-abcd-ef1234567890",
  "status": "completed",
  "transcript": "Rapat dibuka pukul 09.00 oleh Budi Santoso. Agenda utama hari ini adalah pembahasan roadmap Q4...",
  "structured_minutes": "## Notulen Rapat - 24 Oktober 2026\n\n### Ringkasan\nRapat membahas roadmap kuartal keempat...\n\n### Poin-Poin Utama\n- Peluncuran fitur X dijadwalkan pada akhir November\n- Tim backend perlu menyelesaikan migrasi database\n\n### Action Items\n| Penanggung Jawab | Tugas | Tenggat Waktu |\n|---|---|---|\n| Budi | Finalisasi spesifikasi API | 31 Oktober |\n| Sari | Uji coba UAT | 7 November |"
}
```

**Contoh Response saat `pending` atau `processing`:**

```json
{
  "job_id": "a1b2c3d4-e5f6-7890-abcd-ef1234567890",
  "status": "processing",
  "transcript": null,
  "structured_minutes": null
}
```

**Response Error: `404 Not Found`**

```json
{
  "detail": "Job not found"
}
```

---

### Payload Webhook (Opsional)

Jika `webhook_url` disertakan saat upload, sistem akan mengirimkan HTTP `POST` ke URL tersebut dengan payload berikut saat job selesai:

```json
{
  "job_id": "a1b2c3d4-e5f6-7890-abcd-ef1234567890",
  "status": "completed",
  "transcript": "Teks transkrip lengkap...",
  "structured_minutes": "Notulen terstruktur dalam format Markdown..."
}
```

> [!NOTE]
> Kegagalan pengiriman webhook (timeout atau error HTTP) **tidak** akan memengaruhi status job di database. Sistem akan mencatat warning di log dan melanjutkan.

---

## 🛠️ Troubleshooting & Known Issues

### 1. `504 Gateway Timeout` saat Upload File Besar

**Gejala:** Client menerima `504 Gateway Timeout` sesaat setelah melakukan upload file besar (>1 menit proses transfer).

**Penyebab:** Nginx memiliki batas waktu *proxy* default yang sangat singkat.

**Status Saat Ini:** Konfigurasi Nginx pada proyek ini **sudah** disetel ke **300 detik (5 menit)** untuk semua operasi proxy:

```nginx
# docker/nginx/default.conf
proxy_connect_timeout 300s;
proxy_send_timeout    300s;
proxy_read_timeout    300s;
client_max_body_size  500M;
```

Jika masih mengalami timeout:
- Pastikan Anda menggunakan `docker compose restart nginx` setelah setiap perubahan pada `default.conf`.
- Untuk file yang sangat besar atau koneksi yang lambat, pertimbangkan untuk menaikkan nilai timeout di atas.

---

### 2. `Connection refused` atau Error Koneksi MySQL saat Booting Pertama

**Gejala:** Container `app` atau `worker` crash dengan pesan error seperti:
```
sqlalchemy.exc.OperationalError: (pymysql.err.OperationalError)
(2003, "Can't connect to MySQL server on 'db' (111)")
```

**Penyebab:** MySQL membutuhkan waktu 30–60 detik untuk menginisialisasi database pada *booting* pertama, sementara `app` dan `worker` sudah mencoba terhubung terlalu cepat.

**Solusi:**

```bash
# Tunggu 30-60 detik, lalu restart container app dan worker
docker compose restart app worker

# Pantau log untuk memastikan koneksi berhasil
docker compose logs -f app
```

> [!TIP]
> Untuk *deployment* produksi, tambahkan *health check* pada service `db` di `docker-compose.yml` dan gunakan `depends_on.condition: service_healthy` agar `app` dan `worker` hanya dimulai setelah MySQL benar-benar siap.

---

### 3. Menggunakan Ngrok untuk Integrasi Frontend Eksternal

Ngrok memungkinkan tim frontend mengakses API yang berjalan di mesin lokal melalui URL publik sementara, sangat berguna saat pengembangan sebelum *deployment* ke server publik.

**Langkah-Langkah:**

**a) Install Ngrok**
```bash
# Ikuti panduan di: https://ngrok.com/download
# Atau via Chocolatey (Windows):
choco install ngrok

# Daftarkan authtoken (hanya sekali, akun gratis sudah cukup)
ngrok config add-authtoken <YOUR_NGROK_TOKEN>
```

**b) Buka tunnel ke port 8000**
```bash
# Jalankan di terminal terpisah (jangan ditutup)
ngrok http 8000
```

Ngrok akan menampilkan output seperti:
```
Forwarding  https://abcd-12-34-56-78.ngrok-free.app -> http://localhost:8000
```

**c) Gunakan URL Ngrok di tim Frontend**
```
Base URL API: https://abcd-12-34-56-78.ngrok-free.app
Swagger UI:   https://abcd-12-34-56-78.ngrok-free.app/docs
```

**d) Menambahkan Header `ngrok-skip-browser-warning`**

Ngrok akan menampilkan halaman peringatan browser pada request pertama. Untuk melewatinya (terutama saat menggunakan `fetch` atau Axios di frontend), tambahkan header berikut pada **setiap request API**:

```javascript
// Contoh dengan JavaScript Fetch API
const response = await fetch('https://abcd-12-34-56-78.ngrok-free.app/api/v1/transcriptions', {
  method: 'POST',
  headers: {
    'ngrok-skip-browser-warning': 'true'   // <-- Header wajib ditambahkan
  },
  body: formData
});
```

```javascript
// Contoh dengan Axios (konfigurasi global)
import axios from 'axios';

const api = axios.create({
  baseURL: 'https://abcd-12-34-56-78.ngrok-free.app',
  headers: {
    'ngrok-skip-browser-warning': 'true'  // <-- Header wajib ditambahkan
  }
});
```

> [!WARNING]
> URL Ngrok bersifat **sementara** dan akan berubah setiap kali `ngrok http` dijalankan ulang (kecuali menggunakan paket berbayar dengan domain statis). Pastikan tim selalu menggunakan URL terbaru.

---

### 4. Model Ollama Tidak Ditemukan (`model not found`)

**Gejala:** Error `404: model 'qwen3:4b' not found` pada log worker.

**Penyebab:** Container Ollama berjalan, tetapi model belum ditarik.

**Solusi:**
```bash
# Tarik model yang dibutuhkan
docker compose exec ollama ollama pull qwen3:4b

# Verifikasi model tersedia
docker compose exec ollama ollama list
```

---

### 5. Melihat Log Pemrosesan Job

Untuk memantau proses transkripsi secara real-time:

```bash
# Pantau log Celery Worker
docker compose logs -f worker

# Pantau log semua layanan sekaligus
docker compose logs -f app worker nginx
```

Log akan menampilkan setiap tahapan: audio processing, STT provider yang digunakan, dan hasil LLM.

---

*Dokumentasi ini dibuat secara otomatis berdasarkan inspeksi kode sumber. Untuk kontribusi atau laporan bug, silakan buat issue di repositori.*
