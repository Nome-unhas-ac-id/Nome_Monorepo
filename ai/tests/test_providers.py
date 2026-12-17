import pytest

from app.core.config import settings
from app.services import model_catalog
from app.services.model_catalog import InvalidKeyError, ModelList
from app.services.providers import (
    ProviderSelectionError, catalog, clean_keys, describe, fallback, parse_choice, resolve,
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
    ("gemini", ("gemini", "gemini-3.8-flash")),
    ("openrouter", ("openrouter", "google/gemini-3.8-flash")),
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
    with pytest.raises(ProviderSelectionError, match="API key Anthropic Claude belum diisi"):
        resolve("llm", "anthropic", require_configured=True)
    # Provider lokal tidak butuh key, cukup modelnya terpasang.
    assert pick("llm", "ollama", require_configured=True) == ("ollama", "qwen3:4b")


def test_default_beralih_ke_provider_pertama_yang_siap_bila_primary_belum_siap():
    # PRIMARY_STT=groq tanpa key: Whisper lokal yang terpasang dipakai.
    assert pick("stt", None, require_configured=True) == ("local", "small")
    assert pick("llm", None, require_configured=True) == ("ollama", "qwen3:4b")
    # Hanya key OpenAI milik pengguna: STT default ke OpenAI dengan model default-nya.
    assert pick("stt", None, require_configured=True, keys={"openai": "sk-user-123"}) == ("openai", "gpt-transcribe")


def test_primary_dipakai_bila_key_pengguna_tersedia():
    assert pick("llm", None, require_configured=True, keys={"gemini": "AIza-user-key"}) == ("gemini", "gemini-3.8-flash")


def test_belum_ada_provider_siap_memberi_tahu_cara_menyiapkan(local):
    local["stt"], local["ollama"] = [], None
    with pytest.raises(ProviderSelectionError, match="Masukkan minimal 1 API key") as error:
        resolve("stt", require_configured=True)
    assert "Whisper lokal" in str(error.value)
    with pytest.raises(ProviderSelectionError, match="unduh model Ollama"):
        resolve("llm", require_configured=True)


def test_model_lokal_yang_belum_diunduh_ditolak(local):
    with pytest.raises(ProviderSelectionError, match="belum diunduh"):
        resolve("stt", "local", "large-v3", require_configured=True)
    with pytest.raises(ProviderSelectionError, match="belum diunduh"):
        resolve("llm", "ollama", "qwen3:8b", require_configured=True)
    local["ollama"] = None
    with pytest.raises(ProviderSelectionError, match="Ollama belum berjalan"):
        resolve("llm", "ollama", require_configured=True)


def test_default_lokal_memakai_model_terpasang_bila_default_belum_diunduh(local):
    local["stt"] = ["medium"]
    local["ollama"] = ["llama3.2:latest"]
    assert pick("stt", "local", require_configured=True) == ("local", "medium")
    assert pick("llm", None, require_configured=True) == ("ollama", "llama3.2:latest")
    # "llama3.2" sama dengan "llama3.2:latest".
    assert pick("llm", "ollama", "llama3.2", require_configured=True) == ("ollama", "llama3.2")


def test_key_pengguna_didahulukan_dari_key_server(keys):
    selection = resolve("llm", "anthropic", require_configured=True, keys={"anthropic": "sk-ant-user"})
    assert selection.api_key == "sk-ant-user"
    assert resolve("llm", "anthropic", require_configured=True).api_key == "test-key"
    # Key tidak ikut dibandingkan atau dicetak.
    assert selection == resolve("llm", "anthropic")
    assert "sk-ant-user" not in repr(selection) and "sk-ant-user" not in str(selection)


@pytest.mark.parametrize("raw,expected", [
    (None, {}),
    ("", {}),
    ('{"gemini": "AIza-abcdefgh", "openai": ""}', {"gemini": "AIza-abcdefgh"}),
    ({"groq": "  gsk_12345678  "}, {"groq": "gsk_12345678"}),
])
def test_clean_keys(raw, expected):
    assert clean_keys(raw) == expected


@pytest.mark.parametrize("raw", ["[1]", "{bukan json", '{"azure": "abcdefgh"}', '{"gemini": "pendek"}',
                                 '{"gemini": "ada spasi di tengah"}', '{"gemini": 12345678}'])
def test_clean_keys_menolak_isian_aneh(raw):
    with pytest.raises(ProviderSelectionError):
        clean_keys(raw)


def test_cadangan_hanya_dipakai_bila_siap(local):
    assert fallback("llm", only_ready=True).as_dict() == {"provider": "ollama", "model": "qwen3:4b"}
    local["ollama"] = None
    assert fallback("llm", only_ready=True) is None
    local["stt"] = ["base"]
    assert fallback("stt", only_ready=True).as_dict() == {"provider": "local", "model": "base"}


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

    stt = describe("stt")
    assert [p["id"] for p in stt["providers"]] == ["groq", "openai", "gemini", "openrouter", "local"]
    local = next(p for p in stt["providers"] if p["id"] == "local")
    assert local["custom_model_allowed"] is False and local["models"] == ["small", "medium"]


def test_describe_tidak_gagal_bila_primary_salah_konfigurasi(monkeypatch):
    monkeypatch.setattr(settings, "PRIMARY_LLM", "tidak-ada")
    # Provider pertama yang siap (Ollama lokal) menjadi default.
    assert describe("llm")["default"] == {"provider": "ollama", "model": "qwen3:4b"}


def test_katalog_memberi_tahu_bila_belum_ada_key_maupun_model_lokal(local):
    local["stt"], local["ollama"] = [], None
    result = catalog()
    for kind in ("stt", "llm"):
        assert result[kind]["ready"] is False and result[kind]["default"] is None
        assert "Masukkan minimal 1 API key" in result[kind]["message"]
        assert not any(p["available"] for p in result[kind]["providers"])
    ollama = next(p for p in result["llm"]["providers"] if p["id"] == "ollama")
    assert ollama["error"] == "Ollama belum berjalan di server."
    assert all(k["source"] is None for k in result["keys"])


def test_katalog_hanya_menyediakan_model_dari_key_pengguna(local, monkeypatch):
    local["stt"], local["ollama"] = [], None
    calls = []

    def fetch(key_id, api_key, use_cache=True):
        calls.append((key_id, api_key))
        return ModelList(stt=("gemini-3.6-flash", "gemini-3.8-flash"),
                         llm=("gemini-3.6-flash", "gemini-3.8-flash", "gemini-4-pro"))
    monkeypatch.setattr(model_catalog, "fetch_models", fetch)

    result = catalog({"gemini": "AIza-user-key"})
    assert calls == [("gemini", "AIza-user-key")]
    for kind in ("stt", "llm"):
        available = [p for p in result[kind]["providers"] if p["available"]]
        assert [p["id"] for p in available] == ["gemini"]
        assert available[0]["models_source"] == "live" and available[0]["key_source"] == "user"
        assert result[kind]["default"] == {"provider": "gemini", "model": "gemini-3.8-flash"}
    gemini_llm = next(p for p in result["llm"]["providers"] if p["id"] == "gemini")
    # Default lebih dulu, lalu saran, lalu sisanya urut abjad.
    assert gemini_llm["models"] == ["gemini-3.8-flash", "gemini-3.6-flash", "gemini-4-pro"]
    assert next(k for k in result["keys"] if k["id"] == "gemini")["valid"] is True


def test_katalog_memilih_default_yang_disediakan_provider(monkeypatch):
    monkeypatch.setattr(model_catalog, "fetch_models",
                        lambda key_id, api_key, use_cache=True: ModelList(llm=("gpt-5.6-terra", "gpt-4.1")))
    openai = next(p for p in catalog({"openai": "sk-user-1234"})["llm"]["providers"] if p["id"] == "openai")
    # gpt-5.4-mini (default) tidak disediakan key ini: saran berikutnya yang tersedia dipakai.
    assert openai["default_model"] == "gpt-5.6-terra"
    assert openai["models"] == ["gpt-5.6-terra", "gpt-4.1"]


def test_katalog_menandai_key_yang_ditolak(monkeypatch):
    def fetch(key_id, api_key, use_cache=True):
        raise InvalidKeyError("Incorrect API key")
    monkeypatch.setattr(model_catalog, "fetch_models", fetch)
    result = catalog({"openai": "sk-salah-123"})
    openai = next(p for p in result["llm"]["providers"] if p["id"] == "openai")
    assert openai["configured"] is True and openai["available"] is False
    assert "ditolak" in openai["error"]
    assert next(k for k in result["keys"] if k["id"] == "openai")["valid"] is False


def test_katalog_memakai_saran_bila_provider_tidak_terjangkau():
    result = catalog({"anthropic": "sk-ant-user"})
    claude = next(p for p in result["llm"]["providers"] if p["id"] == "anthropic")
    assert claude["available"] is True and claude["models_source"] == "suggested"
    assert claude["models"][0] == "claude-haiku-5-5" and "belum bisa diambil" in claude["error"]
    # PRIMARY gemini belum siap: provider pertama yang siap (key pengguna, sebelum Ollama lokal).
    assert result["llm"]["default"] == {"provider": "anthropic", "model": "claude-haiku-5-5"}
