import os

class Settings:
    DEFAULT_STT_PROVIDER: str = os.getenv("DEFAULT_STT_PROVIDER", "groq-whisper")
    FALLBACK_STT: str = os.getenv("FALLBACK_STT", "local-whisper")
    DEFAULT_LLM_PROVIDER: str = os.getenv("DEFAULT_LLM_PROVIDER", "gemini/gemini-1.5-flash")
    FALLBACK_LLM: str = os.getenv("FALLBACK_LLM", "ollama/qwen2.5:14b")
    
    DEFAULT_LOCAL_STT_MODEL: str = os.getenv("DEFAULT_LOCAL_STT_MODEL", "small")
    DEFAULT_LOCAL_LLM_MODEL: str = os.getenv("DEFAULT_LOCAL_LLM_MODEL", "qwen2.5:3b")

    GROQ_API_KEY: str = os.getenv("GROQ_API_KEY", "")
    GEMINI_API_KEY: str = os.getenv("GEMINI_API_KEY", "")
    OPENAI_API_KEY: str = os.getenv("OPENAI_API_KEY", "")
    CLAUDE_API_KEY: str = os.getenv("CLAUDE_API_KEY", "")
    OPENROUTER_API_KEY: str = os.getenv("OPENROUTER_API_KEY", "")
    
    OLLAMA_BASE_URL: str = os.getenv("OLLAMA_BASE_URL", "http://ollama:11434")

settings = Settings()
