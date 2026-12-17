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
    """Isi semua API key cloud server dengan nilai palsu."""
    for name in ("GROQ_API_KEY", "GEMINI_API_KEY", "OPENAI_API_KEY", "CLAUDE_API_KEY", "OPENROUTER_API_KEY"):
        monkeypatch.setattr(settings, name, "test-key")


@pytest.fixture(autouse=True)
def local(monkeypatch):
    """
    Model lokal terpasang dan Ollama, tanpa I/O sungguhan. Ubah isinya per tes:
    local["stt"] = [] (belum ada Whisper), local["ollama"] = None (Ollama mati).
    """
    from app.services import local_models, model_catalog

    state = {"stt": ["small", "medium"], "ollama": ["qwen3:4b", "qwen2.5:14b"]}
    monkeypatch.setattr(local_models, "installed_whisper", lambda: list(state["stt"]))
    monkeypatch.setattr(local_models, "ollama_models",
                        lambda: None if state["ollama"] is None else list(state["ollama"]))

    # Tanpa jaringan: daftar model provider dianggap tidak terjangkau kecuali tes menggantinya.
    def offline(key_id, api_key, use_cache=True):
        raise model_catalog.CatalogUnavailable("offline (tes)")
    monkeypatch.setattr(model_catalog, "fetch_models", offline)
    model_catalog.clear_cache()
    return state

from app.database.schema import ensure_schema  # noqa: E402
from app.database.session import engine  # noqa: E402

ensure_schema(engine)
