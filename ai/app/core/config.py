import os

class Settings:
    # --- Database & Message Broker ---
    DATABASE_URL: str = os.getenv(
        "DATABASE_URL",
        "mysql+pymysql://user:password@localhost:3306/dbname"
    )
    CELERY_BROKER_URL: str = os.getenv("CELERY_BROKER_URL", "redis://localhost:6379/0")

    # --- Multi-Provider Strategy (Standardized Naming) ---
    PRIMARY_STT: str = os.getenv("PRIMARY_STT", "groq-whisper")
    FALLBACK_STT: str = os.getenv("FALLBACK_STT", "local-whisper")
    PRIMARY_LLM: str = os.getenv("PRIMARY_LLM", "gemini/gemini-1.5-flash")
    FALLBACK_LLM: str = os.getenv("FALLBACK_LLM", "ollama/qwen2.5:14b")

    # --- Local Model Config ---
    DEFAULT_LOCAL_STT_MODEL: str = os.getenv("DEFAULT_LOCAL_STT_MODEL", "small")
    DEFAULT_LOCAL_LLM_MODEL: str = os.getenv("DEFAULT_LOCAL_LLM_MODEL", "qwen2.5:3b")

    # --- API Keys (Cloud Providers) ---
    GROQ_API_KEY: str = os.getenv("GROQ_API_KEY", "")
    GEMINI_API_KEY: str = os.getenv("GEMINI_API_KEY", "")
    OPENAI_API_KEY: str = os.getenv("OPENAI_API_KEY", "")
    CLAUDE_API_KEY: str = os.getenv("CLAUDE_API_KEY", "")
    OPENROUTER_API_KEY: str = os.getenv("OPENROUTER_API_KEY", "")

    # --- Local Inference (Ollama) ---
    OLLAMA_BASE_URL: str = os.getenv("OLLAMA_BASE_URL", "http://ollama:11434")

    # --- Storage Paths ---
    AUDIO_DIR: str = os.getenv("AUDIO_DIR", "/app/audio_data/")
    AUDIO_CHUNK_DIR: str = os.getenv("AUDIO_CHUNK_DIR", "/app/audio_chunks/")

    # --- Webhook Security ---
    WEBHOOK_SECRET: str | None = os.getenv("WEBHOOK_SECRET", None)

settings = Settings()
