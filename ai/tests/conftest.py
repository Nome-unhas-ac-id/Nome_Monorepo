import os
import tempfile

# Settings dibaca saat modul diimpor, jadi lingkungan uji diisi sebelum impor app.
_tmp = tempfile.mkdtemp(prefix="nome-ai-test-")
os.environ["DATABASE_URL"] = f"sqlite:///{_tmp}/test.db"
os.environ["CELERY_BROKER_URL"] = "memory://"
os.environ["AUDIO_DIR"] = os.path.join(_tmp, "audio")
os.environ["AUDIO_CHUNK_DIR"] = os.path.join(_tmp, "chunks")
for key in (
    "PRIMARY_STT", "FALLBACK_STT", "PRIMARY_LLM", "FALLBACK_LLM",
    "GROQ_API_KEY", "GEMINI_API_KEY", "OPENAI_API_KEY", "CLAUDE_API_KEY", "OPENROUTER_API_KEY",
    "DEFAULT_LOCAL_STT_MODEL", "DEFAULT_LOCAL_LLM_MODEL", "WEBHOOK_SECRET",
    "STT_LANGUAGE", "STT_DIALECT_PROMPT", "STT_LOW_CONFIDENCE", "TRANSCRIPT_CLEANUP",
    "CLEANUP_CHUNK_CHARS", "OLLAMA_NUM_CTX",
):
    os.environ.pop(key, None)

import pytest  # noqa: E402

from app.core.config import settings  # noqa: E402


@pytest.fixture
def keys(monkeypatch):
    """Isi semua API key cloud dengan nilai palsu."""
    for name in ("GROQ_API_KEY", "GEMINI_API_KEY", "OPENAI_API_KEY", "CLAUDE_API_KEY", "OPENROUTER_API_KEY"):
        monkeypatch.setattr(settings, name, "test-key")

from app.database.schema import ensure_schema  # noqa: E402
from app.database.session import engine  # noqa: E402

ensure_schema(engine)
