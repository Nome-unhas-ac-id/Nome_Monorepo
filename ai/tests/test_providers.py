import pytest

from app.core.config import settings
from app.services.providers import (
    ProviderSelectionError, describe, fallback, parse_choice, resolve,
)


def pick(kind, provider=None, model=None, **kw):
    s = resolve(kind, provider, model, **kw)
    return s.provider.id, s.model


def test_default_server_memakai_primary_dan_model_default_provider():
    assert pick("stt") == ("groq", "whisper-large-v3-turbo")
    assert pick("llm") == ("gemini", "gemini-3.8-flash")


@pytest.mark.parametrize("provider,expected", [
    ("groq", ("groq", "whisper-large-v3-turbo")),
    ("openai", ("openai", "gpt-transcribe")),
    ("local", ("local", "small")),
])
def test_setiap_provider_stt_punya_model_default(provider, expected):
    assert pick("stt", provider) == expected


@pytest.mark.parametrize("provider,expected", [
    ("gemini", ("gemini", "gemini-3.8-flash")),
    ("openai", ("openai", "gpt-5.4-mini")),
    ("groq", ("groq", "openai/gpt-oss-120b")),
    ("anthropic", ("anthropic", "claude-haiku-5-5")),
    ("openrouter", ("openrouter", "openai/gpt-oss-120b")),
    ("ollama", ("ollama", "qwen3:4b")),
])
def test_setiap_provider_llm_termasuk_lokal_punya_model_default(provider, expected):
    assert pick("llm", provider) == expected


@pytest.mark.parametrize("kind,value,expected", [
    ("stt", "groq-whisper", ("groq", "whisper-large-v3-turbo")),
    ("stt", "openai-whisper", ("openai", "gpt-transcribe")),
    ("stt", "local-whisper", ("local", "small")),
    ("llm", "gemini/gemini-1.5-flash", ("gemini", "gemini-1.5-flash")),
    ("llm", "ollama/qwen2.5:14b", ("ollama", "qwen2.5:14b")),
    ("llm", "groq/openai/gpt-oss-20b", ("groq", "openai/gpt-oss-20b")),
    ("llm", "gpt-4o-mini", ("openai", "gpt-4o-mini")),
    ("llm", "claude-3-5-sonnet-20241022", ("anthropic", "claude-3-5-sonnet-20241022")),
    ("llm", "claude", ("anthropic", "claude-haiku-5-5")),
    ("llm", "GEMINI", ("gemini", "gemini-3.8-flash")),
])
def test_nama_lama_dan_format_litellm_tetap_diterima(kind, value, expected):
    assert pick(kind, value) == expected


def test_model_pilihan_pengguna_mengalahkan_default_dan_model_di_provider():
    assert pick("llm", "ollama", "llama3.2:3b") == ("ollama", "llama3.2:3b")
    assert pick("llm", "gemini/gemini-3.6-flash", "gemini-3.8-flash") == ("gemini", "gemini-3.8-flash")
    assert pick("stt", "openai", "whisper-1") == ("openai", "whisper-1")


def test_model_tanpa_provider_dipakai_untuk_provider_default():
    assert pick("llm", None, "gemini-3.6-flash") == ("gemini", "gemini-3.6-flash")
    assert pick("stt", "", "whisper-large-v3") == ("groq", "whisper-large-v3")


def test_model_default_bisa_diganti_lewat_env(monkeypatch):
    monkeypatch.setattr(settings, "LLM_OLLAMA_MODEL", "qwen3:8b")
    monkeypatch.setattr(settings, "STT_GROQ_MODEL", "whisper-large-v3")
    assert pick("llm", "ollama") == ("ollama", "qwen3:8b")
    assert pick("stt") == ("groq", "whisper-large-v3")


def test_primary_bisa_berisi_provider_dan_model(monkeypatch):
    monkeypatch.setattr(settings, "PRIMARY_LLM", "ollama/qwen3:8b")
    monkeypatch.setattr(settings, "PRIMARY_STT", "local")
    assert pick("llm") == ("ollama", "qwen3:8b")
    assert pick("stt") == ("local", "small")


@pytest.mark.parametrize("kind,provider,model", [
    ("stt", "azure", None),
    ("llm", "mistral-large", None),
    ("llm", "unknown/model-x", None),
    ("llm", "gemini", "gemini flash; rm -rf"),
    ("llm", "ollama", "../etc/passwd"),
    ("stt", "local", "someone/huge-model"),
])
def test_pilihan_tidak_valid_ditolak(kind, provider, model):
    with pytest.raises(ProviderSelectionError):
        resolve(kind, provider, model)


def test_provider_cloud_tanpa_api_key_ditolak_bila_dipilih_eksplisit():
    with pytest.raises(ProviderSelectionError, match="belum dikonfigurasi"):
        resolve("llm", "anthropic", require_configured=True)
    # Provider lokal tidak butuh key; default server tidak ditolak (cadangan menangani).
    assert pick("llm", "ollama", require_configured=True) == ("ollama", "qwen3:4b")
    assert pick("stt", None, require_configured=True) == ("groq", "whisper-large-v3-turbo")


def test_provider_cloud_dengan_api_key_diterima(keys):
    assert pick("llm", "anthropic", "claude-sonnet-5-5", require_configured=True) == ("anthropic", "claude-sonnet-5-5")


def test_awalan_litellm():
    assert resolve("llm", "groq").litellm_model == "groq/openai/gpt-oss-120b"
    assert resolve("llm", "anthropic").litellm_model == "anthropic/claude-haiku-5-5"
    assert resolve("llm", "ollama").litellm_model == "ollama/qwen3:4b"


def test_fallback_bawaan_dan_bisa_dimatikan(monkeypatch):
    stt, llm = fallback("stt"), fallback("llm")
    assert (stt.provider.id, stt.model) == ("local", "small")
    assert (llm.provider.id, llm.model) == ("ollama", "qwen3:4b")
    for value in ("", "none", "off"):
        monkeypatch.setattr(settings, "FALLBACK_LLM", value)
        assert fallback("llm") is None


def test_parse_choice_memisah_provider_dan_model():
    provider, model = parse_choice("llm", "openrouter/openai/gpt-oss-120b")
    assert (provider.id, model) == ("openrouter", "openai/gpt-oss-120b")


def test_describe_mendaftar_semua_provider_dengan_default(keys):
    llm = describe("llm")
    assert llm["default"] == {"provider": "gemini", "model": "gemini-3.8-flash"}
    assert llm["fallback"] == {"provider": "ollama", "model": "qwen3:4b"}
    ids = [p["id"] for p in llm["providers"]]
    assert ids == ["gemini", "openai", "groq", "anthropic", "openrouter", "ollama"]
    ollama = next(p for p in llm["providers"] if p["id"] == "ollama")
    assert ollama["local"] and ollama["configured"] and ollama["models"][0] == "qwen3:4b"

    local = next(p for p in describe("stt")["providers"] if p["id"] == "local")
    assert local["custom_model_allowed"] is False and local["models"][0] == "small"


def test_describe_tidak_gagal_bila_primary_salah_konfigurasi(monkeypatch):
    monkeypatch.setattr(settings, "PRIMARY_LLM", "tidak-ada")
    assert describe("llm")["default"] is None
