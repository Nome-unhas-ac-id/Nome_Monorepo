import os


def _env(name: str, default: str, *legacy: str) -> str:
    """Baca env `name`; bila kosong, coba nama lama (`legacy`) lalu `default`."""
    for key in (name, *legacy):
        value = os.getenv(key, "").strip()
        if value:
            return value
    return default


def _flag(name: str, default: bool) -> bool:
    value = os.getenv(name, "").strip().lower()
    if not value:
        return default
    return value not in ("0", "false", "no", "off")


def _number(name: str, default, cast):
    try:
        return cast(_env(name, str(default)))
    except ValueError:
        return default


class Settings:
    # --- Database & Message Broker ---
    DATABASE_URL: str = os.getenv(
        "DATABASE_URL",
        "mysql+pymysql://user:password@localhost:3306/dbname"
    )
    CELERY_BROKER_URL: str = os.getenv("CELERY_BROKER_URL", "redis://localhost:6379/0")

    # --- Provider utama & cadangan ---
    # Nilai: nama provider saja (pakai model default provider itu) atau
    # "provider/model". Nama lama tetap diterima: groq-whisper, openai-whisper,
    # local-whisper, dan string LiteLLM seperti gemini/gemini-3.8-flash.
    # FALLBACK_* boleh dikosongkan (atau "none") untuk mematikan cadangan.
    PRIMARY_STT: str = _env("PRIMARY_STT", "groq")
    FALLBACK_STT: str = os.getenv("FALLBACK_STT", "local").strip()
    PRIMARY_LLM: str = _env("PRIMARY_LLM", "gemini")
    FALLBACK_LLM: str = os.getenv("FALLBACK_LLM", "ollama").strip()

    # --- Model default per provider STT ---
    STT_GROQ_MODEL: str = _env("STT_GROQ_MODEL", "whisper-large-v3-turbo")
    STT_OPENAI_MODEL: str = _env("STT_OPENAI_MODEL", "gpt-transcribe")
    STT_GEMINI_MODEL: str = _env("STT_GEMINI_MODEL", "gemini-3.8-flash")
    STT_OPENROUTER_MODEL: str = _env("STT_OPENROUTER_MODEL", "google/gemini-3.8-flash")
    STT_LOCAL_MODEL: str = _env("STT_LOCAL_MODEL", "small", "DEFAULT_LOCAL_STT_MODEL")

    # --- Model default per provider LLM (tanpa awalan provider) ---
    LLM_GEMINI_MODEL: str = _env("LLM_GEMINI_MODEL", "gemini-3.8-flash")
    LLM_OPENAI_MODEL: str = _env("LLM_OPENAI_MODEL", "gpt-5.4-mini")
    LLM_GROQ_MODEL: str = _env("LLM_GROQ_MODEL", "openai/gpt-oss-120b")
    LLM_ANTHROPIC_MODEL: str = _env("LLM_ANTHROPIC_MODEL", "claude-haiku-5-5")
    LLM_OPENROUTER_MODEL: str = _env("LLM_OPENROUTER_MODEL", "openai/gpt-oss-120b")
    LLM_OLLAMA_MODEL: str = _env("LLM_OLLAMA_MODEL", "qwen3:4b", "DEFAULT_LOCAL_LLM_MODEL")

    # Nama lama, dipertahankan untuk skrip setup_local_models.sh
    DEFAULT_LOCAL_STT_MODEL: str = STT_LOCAL_MODEL
    DEFAULT_LOCAL_LLM_MODEL: str = LLM_OLLAMA_MODEL

    # --- API Keys (Cloud Providers) ---
    GROQ_API_KEY: str = os.getenv("GROQ_API_KEY", "")
    GEMINI_API_KEY: str = os.getenv("GEMINI_API_KEY", "")
    OPENAI_API_KEY: str = os.getenv("OPENAI_API_KEY", "")
    CLAUDE_API_KEY: str = os.getenv("CLAUDE_API_KEY", "")
    OPENROUTER_API_KEY: str = os.getenv("OPENROUTER_API_KEY", "")

    # --- Local Inference (Ollama) ---
    OLLAMA_BASE_URL: str = os.getenv("OLLAMA_BASE_URL", "http://ollama:11434")
    # Konteks default Ollama kecil (2048-4096 token) dan memotong prompt panjang diam-diam.
    OLLAMA_NUM_CTX: int = _number("OLLAMA_NUM_CTX", 8192, int)

    # --- Model lokal yang boleh diunduh pengguna lewat UI ---
    # Dibatasi agar pengguna tidak bisa membuat server menarik model sembarang.
    LOCAL_STT_DOWNLOADS: str = _env(
        "LOCAL_STT_DOWNLOADS", "tiny,base,small,medium,large-v3-turbo,large-v3")
    OLLAMA_DOWNLOADS: str = _env(
        "OLLAMA_DOWNLOADS", "qwen3:1.7b,qwen3:4b,qwen3:8b,gemma3:4b,llama3.2:3b")

    # --- Daftar model dari API provider ---
    # Berapa lama daftar model per API key disimpan di memori (detik).
    MODEL_CATALOG_TTL: int = _number("MODEL_CATALOG_TTL", 600, int)

    # --- Dialek & perapian transkrip ---
    # Bahasa audio untuk STT (ISO-639-1). Kosongkan (STT_LANGUAGE=) untuk deteksi otomatis.
    STT_LANGUAGE: str = os.getenv("STT_LANGUAGE", "id").strip()
    # Kirim kamus bawaan Makassar/Sulsel sebagai prompt ke STT.
    STT_DIALECT_PROMPT: bool = _flag("STT_DIALECT_PROMPT", True)
    # Kata/segmen dengan keyakinan STT di bawah ambang ini ditandai ragu (0-1).
    STT_LOW_CONFIDENCE: float = _number("STT_LOW_CONFIDENCE", 0.4, float)
    # Tahap kedua: LLM merapikan transkrip dan mengekstrak nama/tempat/istilah.
    TRANSCRIPT_CLEANUP: bool = _flag("TRANSCRIPT_CLEANUP", True)
    # Panjang potongan transkrip per panggilan LLM saat merapikan.
    CLEANUP_CHUNK_CHARS: int = _number("CLEANUP_CHUNK_CHARS", 3000, int)

    # --- Storage Paths ---
    AUDIO_DIR: str = os.getenv("AUDIO_DIR", "/app/audio_data/")
    AUDIO_CHUNK_DIR: str = os.getenv("AUDIO_CHUNK_DIR", "/app/audio_chunks/")

    # --- Webhook Security ---
    WEBHOOK_SECRET: str | None = os.getenv("WEBHOOK_SECRET", None)

settings = Settings()
