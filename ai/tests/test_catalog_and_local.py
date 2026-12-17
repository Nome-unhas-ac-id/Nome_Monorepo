import json

import pytest

from app.core.config import settings
from app.services import local_models, model_catalog
from app.services.model_catalog import CatalogUnavailable, InvalidKeyError
from app.services.model_catalog import fetch_models as real_fetch_models  # sebelum fixture menggantinya
from app.services.providers import Selection, get_provider
from app.services.stt_factory import GeminiSTT, OpenRouterSTT, STTFactory, transcription_instruction


class FakeResponse:
    def __init__(self, status=200, data=None, lines=()):
        self.status_code, self._data, self._lines = status, data, lines

    @property
    def ok(self):
        return self.status_code < 400

    @property
    def text(self):
        return json.dumps(self._data)

    def json(self):
        return self._data

    def raise_for_status(self):
        if not self.ok:
            raise RuntimeError(f"HTTP {self.status_code}")

    def iter_lines(self):
        return iter(self._lines)

    def __enter__(self):
        return self

    def __exit__(self, *exc):
        return False


@pytest.fixture
def http(monkeypatch):
    """Ganti requests.get: responses[url_prefix] = FakeResponse; panggilan dicatat."""
    responses, calls = {}, []

    def get(url, headers=None, params=None, timeout=None):
        calls.append((url, headers or {}, params or {}))
        for prefix, response in responses.items():
            if url.startswith(prefix):
                return response
        raise AssertionError(f"URL tak terduga: {url}")
    monkeypatch.setattr(model_catalog.requests, "get", get)
    return responses, calls


def test_openai_memisah_model_transkripsi_dan_chat(http):
    responses, calls = http
    responses["https://api.openai.com"] = FakeResponse(data={"data": [{"id": i} for i in (
        "gpt-5.4-mini", "gpt-4o-transcribe", "gpt-4o-transcribe-diarize", "whisper-1", "tts-1",
        "text-embedding-3-small", "gpt-realtime", "o4-mini", "dall-e-3", "gpt-image-1", "gpt-5-codex")]})
    result = model_catalog._openai("sk-user-1")
    assert result.stt == ("gpt-4o-transcribe", "whisper-1")
    assert result.llm == ("gpt-5.4-mini", "o4-mini")
    assert calls[0][1]["Authorization"] == "Bearer sk-user-1"


def test_groq_whisper_untuk_stt_dan_model_nonaktif_dilewati(http):
    responses, _ = http
    responses["https://api.groq.com"] = FakeResponse(data={"data": [
        {"id": "whisper-large-v3-turbo"}, {"id": "openai/gpt-oss-120b"}, {"id": "meta-llama/llama-guard-4-12b"},
        {"id": "playai-tts"}, {"id": "llama-3.3-70b-versatile", "active": False}]})
    result = model_catalog._groq("gsk_user")
    assert result.stt == ("whisper-large-v3-turbo",)
    assert result.llm == ("openai/gpt-oss-120b",)


def test_gemini_model_yang_bisa_generate_dipakai_untuk_stt_dan_llm(http):
    responses, calls = http
    responses["https://generativelanguage.googleapis.com"] = FakeResponse(data={"models": [
        {"name": "models/gemini-3.8-flash", "supportedGenerationMethods": ["generateContent", "countTokens"]},
        {"name": "models/gemini-3.8-flash-tts", "supportedGenerationMethods": ["generateContent"]},
        {"name": "models/gemini-embedding-001", "supportedGenerationMethods": ["embedContent"]},
        {"name": "models/imagen-4", "supportedGenerationMethods": ["predict"]},
    ]})
    result = model_catalog._gemini("AIza-user")
    assert result.stt == result.llm == ("gemini-3.8-flash",)
    # Key dikirim lewat header, bukan query string yang bisa tercatat di log.
    assert calls[0][1] == {"x-goog-api-key": "AIza-user"} and "key" not in calls[0][2]


def test_gemini_key_salah_dibalas_400(http):
    responses, _ = http
    responses["https://generativelanguage.googleapis.com"] = FakeResponse(
        400, {"error": {"message": "API key not valid. Please pass a valid API key.", "status": "INVALID_ARGUMENT"}})
    with pytest.raises(InvalidKeyError, match="API key not valid"):
        model_catalog._gemini("AIza-salah")


def test_anthropic_hanya_llm(http):
    responses, calls = http
    responses["https://api.anthropic.com"] = FakeResponse(data={"data": [{"id": "claude-haiku-5-5"}, {"id": "claude-opus-5-5"}]})
    result = model_catalog._anthropic("sk-ant-user")
    assert result.stt == () and result.llm == ("claude-haiku-5-5", "claude-opus-5-5")
    assert calls[0][1]["x-api-key"] == "sk-ant-user"


def test_openrouter_memeriksa_key_lalu_memisah_model_audio(http):
    responses, calls = http
    responses["https://openrouter.ai/api/v1/key"] = FakeResponse(data={"data": {"label": "x"}})
    responses["https://openrouter.ai/api/v1/models"] = FakeResponse(data={"data": [
        {"id": "google/gemini-3.8-flash", "architecture": {"input_modalities": ["text", "audio", "image"], "output_modalities": ["text"]}},
        {"id": "openai/gpt-oss-120b", "architecture": {"input_modalities": ["text"], "output_modalities": ["text"]}},
        {"id": "x/image-gen", "architecture": {"input_modalities": ["text"], "output_modalities": ["image"]}},
    ]})
    result = model_catalog._openrouter("sk-or-user")
    assert result.stt == ("google/gemini-3.8-flash",)
    assert result.llm == ("google/gemini-3.8-flash", "openai/gpt-oss-120b")
    assert calls[0][0] == "https://openrouter.ai/api/v1/key"

    responses["https://openrouter.ai/api/v1/key"] = FakeResponse(401, {"error": {"message": "No auth credentials found"}})
    with pytest.raises(InvalidKeyError):
        model_catalog._openrouter("sk-or-salah")


def test_pesan_galat_tidak_memuat_key(http):
    responses, _ = http
    responses["https://api.openai.com"] = FakeResponse(401, {"error": {"message": "Incorrect API key provided: sk-bocor-123"}})
    with pytest.raises(InvalidKeyError) as error:
        model_catalog._openai("sk-bocor-123")
    assert "sk-bocor-123" not in str(error.value)


def test_provider_tidak_terjangkau(monkeypatch):
    def boom(*a, **kw):
        raise model_catalog.requests.exceptions.ConnectTimeout("timeout")
    monkeypatch.setattr(model_catalog.requests, "get", boom)
    with pytest.raises(CatalogUnavailable, match="api.anthropic.com"):
        model_catalog._anthropic("sk-ant-user")


def test_daftar_model_disimpan_per_key(monkeypatch):
    calls = []

    def fetcher(api_key):
        calls.append(api_key)
        if api_key == "salah-key-1":
            raise InvalidKeyError("ditolak")
        return model_catalog.ModelList(llm=("m",))
    monkeypatch.setitem(model_catalog.FETCHERS, "anthropic", fetcher)

    assert real_fetch_models("anthropic", "benar-key-1").llm == ("m",)
    assert real_fetch_models("anthropic", "benar-key-1").llm == ("m",)
    assert real_fetch_models("anthropic", "benar-key-1", use_cache=False).llm == ("m",)
    for _ in range(2):
        with pytest.raises(InvalidKeyError):
            real_fetch_models("anthropic", "salah-key-1")
    assert calls == ["benar-key-1", "benar-key-1", "salah-key-1"]
    assert model_catalog.known_invalid("anthropic", "salah-key-1")
    assert not model_catalog.known_invalid("anthropic", "benar-key-1")
    assert not model_catalog.known_invalid("anthropic", "belum-pernah-dicek")


def test_key_yang_baru_ditolak_tidak_bisa_dipakai_unggah(keys, monkeypatch):
    from app.services.providers import ProviderSelectionError, catalog, resolve
    monkeypatch.setattr(model_catalog, "fetch_models", real_fetch_models)

    def rejected(api_key):
        raise InvalidKeyError("Invalid API Key")
    monkeypatch.setitem(model_catalog.FETCHERS, "groq", rejected)
    for key_id in ("gemini", "openai", "anthropic", "openrouter"):
        monkeypatch.setitem(model_catalog.FETCHERS, key_id, lambda api_key: model_catalog.ModelList())

    catalog()  # mengisi cache: key server Groq ditolak
    with pytest.raises(ProviderSelectionError, match="ditolak provider"):
        resolve("stt", "groq", require_configured=True)
    # Key pengguna yang lain untuk Groq belum pernah ditolak: boleh dipakai.
    assert resolve("stt", "groq", require_configured=True, keys={"groq": "gsk_user_baru"}).provider.id == "groq"


# ------------------------------------------------------------------ model lokal

def test_has_model_menyamakan_alias():
    assert local_models.has_model("llm", ["llama3.2:latest"], "llama3.2")
    assert not local_models.has_model("llm", ["qwen3:4b"], "qwen3:8b")
    assert local_models.has_model("stt", ["large-v3"], "large")  # alias repositori sama
    assert not local_models.has_model("stt", ["small"], "medium")


def test_daftar_unduhan_dibatasi_dan_selalu_berisi_default(monkeypatch):
    monkeypatch.setattr(settings, "LOCAL_STT_DOWNLOADS", "tiny, org/model-aneh, base")
    monkeypatch.setattr(settings, "OLLAMA_DOWNLOADS", "qwen3:8b,Bad Name,../x")
    assert local_models.downloadable("stt") == ("tiny", "base", "small")
    assert local_models.downloadable("llm") == ("qwen3:8b", "qwen3:4b")


def test_tarik_model_ollama_mencatat_progres(monkeypatch):
    lines = [json.dumps(x).encode() for x in (
        {"status": "pulling manifest"}, {"status": "pulling", "total": 200, "completed": 50},
        {"status": "pulling", "total": 200, "completed": 200}, {"status": "success"})]
    progress = []
    monkeypatch.setattr(local_models.requests, "post", lambda *a, **kw: FakeResponse(lines=lines))
    monkeypatch.setattr(local_models, "_set", lambda key, **state: progress.append(state["progress"]))
    local_models._pull_ollama("qwen3:8b", ("llm", "qwen3:8b"))
    assert progress == [0.25, 1.0]


def test_unduhan_gagal_dicatat(monkeypatch):
    def fail(model):
        raise OSError("disk penuh")
    monkeypatch.setattr(local_models, "_download_whisper", fail)
    local_models._run("stt", "medium")
    assert local_models._downloads[("stt", "medium")] == {"status": "failed", "progress": None, "error": "disk penuh"}
    local_models._downloads.clear()


# ------------------------------------------------------- STT multimodal (Gemini)

def test_instruksi_transkripsi_memuat_bahasa_dan_glosarium():
    text = transcription_instruction("Karaeng, Bappelitbangda", "id")
    assert "bahasa Indonesia" in text and "Karaeng, Bappelitbangda" in text and "[tidak jelas]" in text
    assert "Ejaan" not in transcription_instruction("", "")


def test_gemini_stt_mengirim_audio_inline(monkeypatch, tmp_path):
    chunk = tmp_path / "c.mp3"
    chunk.write_bytes(b"ID3audio")
    sent = {}

    def post(url, json=None, headers=None, timeout=None):
        sent.update(url=url, json=json, headers=headers)
        return FakeResponse(data={"candidates": [{"content": {"parts": [{"text": "Rapat dimulai. "}]}}]})
    import requests
    monkeypatch.setattr(requests, "post", post)

    stt = STTFactory.get_provider(Selection(get_provider("stt", "gemini"), "gemini-3.8-flash", "AIza-user"))
    assert isinstance(stt, GeminiSTT)
    result = stt.transcribe_chunk(str(chunk), "", "id")
    assert result.text == "Rapat dimulai."
    assert sent["url"].endswith("/models/gemini-3.8-flash:generateContent")
    assert sent["headers"] == {"x-goog-api-key": "AIza-user"}
    assert sent["json"]["contents"][0]["parts"][1]["inline_data"] == {"mime_type": "audio/mp3", "data": "SUQzYXVkaW8="}


def test_openrouter_stt_dan_galat_tanpa_key(monkeypatch, tmp_path):
    chunk = tmp_path / "c.mp3"
    chunk.write_bytes(b"ID3audio")
    replies = [FakeResponse(data={"choices": [{"message": {"content": "Selamat pagi."}}]}),
               FakeResponse(401, {"error": {"message": "bad key sk-or-user"}})]
    sent = []

    def post(url, json=None, headers=None, timeout=None):
        sent.append(json)
        return replies.pop(0)
    import requests
    monkeypatch.setattr(requests, "post", post)

    stt = OpenRouterSTT("google/gemini-3.8-flash", api_key="sk-or-user")
    assert stt.transcribe_chunk(str(chunk), "", "id").text == "Selamat pagi."
    assert sent[0]["messages"][0]["content"][1] == {"type": "input_audio", "input_audio": {"data": "SUQzYXVkaW8=", "format": "mp3"}}
    with pytest.raises(RuntimeError) as error:
        stt.transcribe_chunk(str(chunk), "", "id")
    assert "401" in str(error.value) and "sk-or-user" not in str(error.value)
