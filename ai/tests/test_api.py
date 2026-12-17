import json
import os

import pytest
from fastapi.testclient import TestClient

from app.core.config import settings
from app.database.session import SessionLocal
from app.main import app
from app.models.job_record import JobRecord
from app.services import local_models, model_catalog
from app.services.model_catalog import CatalogUnavailable, InvalidKeyError, ModelList
from app.worker import tasks


@pytest.fixture
def client(monkeypatch):
    queued, task_keys = [], []

    def delay(job_id, api_keys=None):
        queued.append(job_id)
        task_keys.append(api_keys)
    monkeypatch.setattr(tasks.process_audio_job, "delay", delay)
    c = TestClient(app)
    c.queued, c.task_keys = queued, task_keys
    return c


def upload(client, **fields):
    return client.post(
        "/api/v1/transcriptions",
        files={"audio": ("rapat.mp3", b"ID3fake", "audio/mpeg")},
        data=fields,
    )


def record(job_id):
    db = SessionLocal()
    try:
        return db.query(JobRecord).filter(JobRecord.id == job_id).one()
    finally:
        db.close()


def test_tanpa_pilihan_memakai_default_server(client, keys):
    response = upload(client)
    assert response.status_code == 202
    body = response.json()
    assert (body["stt_provider"], body["stt_model"]) == ("groq", "whisper-large-v3-turbo")
    assert (body["llm_provider"], body["llm_model"]) == ("gemini", "gemini-3.8-flash")
    job = record(body["job_id"])
    assert (job.stt_provider, job.stt_model, job.llm_provider, job.llm_model) == (
        "groq", "whisper-large-v3-turbo", "gemini", "gemini-3.8-flash")
    assert client.queued == [body["job_id"]]
    assert client.task_keys == [None]


def test_tanpa_key_server_default_beralih_ke_provider_yang_siap(client):
    body = upload(client).json()
    assert (body["stt_provider"], body["stt_model"]) == ("local", "small")
    assert (body["llm_provider"], body["llm_model"]) == ("ollama", "qwen3:4b")


def test_key_pengguna_dipakai_dan_hanya_diteruskan_ke_worker(client):
    keys = {"gemini": "AIza-user-key-1", "groq": "gsk_user_key_1"}
    response = upload(client, api_keys=json.dumps(keys))
    assert response.status_code == 202
    body = response.json()
    assert (body["stt_provider"], body["llm_provider"]) == ("groq", "gemini")
    assert client.task_keys == [keys]
    job = record(body["job_id"])
    assert "AIza-user-key-1" not in json.dumps({c.name: str(getattr(job, c.name)) for c in job.__table__.columns})


def test_belum_ada_key_maupun_model_lokal_ditolak_dengan_petunjuk(client, local):
    local["stt"], local["ollama"] = [], None
    response = upload(client)
    assert response.status_code == 422
    assert "Masukkan minimal 1 API key" in response.json()["detail"]
    assert client.queued == []


def test_api_keys_tidak_valid_ditolak_422(client):
    response = upload(client, api_keys='{"azure": "abcdefgh"}')
    assert response.status_code == 422
    assert "tidak dikenal" in response.json()["detail"]


def test_pilihan_provider_dan_model_disimpan(client, keys):
    response = upload(client, stt_provider="local", stt_model="medium",
                      llm_provider="anthropic", llm_model="claude-sonnet-5-5")
    assert response.status_code == 202
    job = record(response.json()["job_id"])
    assert (job.stt_provider, job.stt_model, job.llm_provider, job.llm_model) == (
        "local", "medium", "anthropic", "claude-sonnet-5-5")


def test_nama_lama_diterima(client):
    response = upload(client, stt_provider="local-whisper", llm_provider="ollama/qwen2.5:14b")
    assert response.status_code == 202
    assert response.json()["llm_model"] == "qwen2.5:14b"


@pytest.mark.parametrize("fields", [
    {"stt_provider": "azure"},
    {"llm_provider": "ollama", "llm_model": "bad model"},
    {"stt_provider": "local", "stt_model": "org/huge"},
    {"llm_provider": "openrouter"},  # API key kosong
])
def test_pilihan_tidak_valid_ditolak_422_tanpa_menyimpan_berkas(client, fields):
    before = set(os.listdir(settings.AUDIO_DIR)) if os.path.isdir(settings.AUDIO_DIR) else set()
    response = upload(client, **fields)
    assert response.status_code == 422
    assert isinstance(response.json()["detail"], str)
    after = set(os.listdir(settings.AUDIO_DIR)) if os.path.isdir(settings.AUDIO_DIR) else set()
    assert after == before
    assert client.queued == []


def test_hasil_job_menyertakan_provider_dan_model(client):
    job_id = upload(client, llm_provider="ollama").json()["job_id"]
    body = client.get(f"/api/v1/transcriptions/{job_id}").json()
    assert (body["llm_provider"], body["llm_model"]) == ("ollama", "qwen3:4b")


def test_glosarium_opsional_disimpan_rapi(client):
    response = upload(client, glossary="Bappelitbangda, Karaeng Pattingalloang\n\nbappelitbangda")
    assert response.status_code == 202
    assert record(response.json()["job_id"]).glossary == "Bappelitbangda\nKaraeng Pattingalloang"


def test_tanpa_glosarium_kolom_kosong(client):
    response = upload(client, glossary="  ")
    assert response.status_code == 202
    assert record(response.json()["job_id"]).glossary is None


def test_glosarium_terlalu_panjang_ditolak_422(client):
    response = upload(client, glossary="x" * 1001)
    assert response.status_code == 422
    assert "Glosarium" in response.json()["detail"]
    assert client.queued == []


def test_hasil_job_menyertakan_transkrip_rapi_dan_entitas(client):
    job_id = upload(client).json()["job_id"]
    body = client.get(f"/api/v1/transcriptions/{job_id}").json()
    assert body["clean_transcript"] is None and body["entities"] is None  # belum diproses

    db = SessionLocal()
    job = db.query(JobRecord).filter(JobRecord.id == job_id).one()
    job.clean_transcript = "Rapat dimulai."
    job.entities = json.dumps([{"text": "[tidak jelas]", "type": "person", "uncertain": True}])
    db.commit()
    db.close()

    body = client.get(f"/api/v1/transcriptions/{job_id}").json()
    assert body["clean_transcript"] == "Rapat dimulai."
    assert body["entities"] == [{"text": "[tidak jelas]", "type": "person", "uncertain": True}]


def test_entitas_rusak_di_database_dibaca_null(client):
    job_id = upload(client).json()["job_id"]
    db = SessionLocal()
    db.query(JobRecord).filter(JobRecord.id == job_id).update({"entities": "{rusak"})
    db.commit()
    db.close()
    assert client.get(f"/api/v1/transcriptions/{job_id}").json()["entities"] is None


def test_daftar_provider(client, monkeypatch):
    monkeypatch.setattr(settings, "GROQ_API_KEY", "x")
    body = client.get("/api/v1/providers").json()
    assert body["stt"]["default"] == {"provider": "groq", "model": "whisper-large-v3-turbo"}
    groq = next(p for p in body["stt"]["providers"] if p["id"] == "groq")
    assert groq["available"] is True and groq["models"][0] == "whisper-large-v3-turbo"
    openai = next(p for p in body["llm"]["providers"] if p["id"] == "openai")
    assert openai["configured"] is False and openai["available"] is False
    ollama = next(p for p in body["llm"]["providers"] if p["id"] == "ollama")
    assert ollama["available"] is True and ollama["local"] is True
    assert body["stt"]["ready"] is True and body["llm"]["ready"] is True


def test_katalog_dengan_key_pengguna(client, monkeypatch, local):
    local["stt"], local["ollama"] = [], None
    monkeypatch.setattr(model_catalog, "fetch_models",
                        lambda key_id, api_key, use_cache=True: ModelList(llm=("claude-haiku-5-5", "claude-opus-5-5")))
    body = client.post("/api/v1/providers/catalog", json={"api_keys": {"anthropic": "sk-ant-user-1"}}).json()
    assert body["llm"]["default"] == {"provider": "anthropic", "model": "claude-haiku-5-5"}
    assert [p["id"] for p in body["llm"]["providers"] if p["available"]] == ["anthropic"]
    # Claude tidak punya STT: pengguna diberi tahu.
    assert body["stt"]["ready"] is False and "Masukkan minimal 1 API key" in body["stt"]["message"]
    assert "sk-ant-user-1" not in json.dumps(body)


def test_katalog_menolak_key_aneh(client):
    response = client.post("/api/v1/providers/catalog", json={"api_keys": {"azure": "abcdefgh"}})
    assert response.status_code == 422


@pytest.mark.parametrize("outcome,valid", [
    (ModelList(stt=("whisper-large-v3",), llm=("openai/gpt-oss-120b",)), True),
    (InvalidKeyError("Invalid API Key"), False),
    (CatalogUnavailable("timeout"), None),
])
def test_verifikasi_key(client, monkeypatch, outcome, valid):
    def fetch(key_id, api_key, use_cache=True):
        assert (key_id, api_key, use_cache) == ("groq", "gsk_user_key_1", False)
        if isinstance(outcome, Exception):
            raise outcome
        return outcome
    monkeypatch.setattr(model_catalog, "fetch_models", fetch)
    body = client.post("/api/v1/providers/verify-key", json={"provider": "groq", "api_key": "gsk_user_key_1"}).json()
    assert body["valid"] is valid
    if valid:
        assert (body["stt_models"], body["llm_models"]) == (1, 1)


def test_daftar_dan_unduh_model_lokal(client, monkeypatch, local):
    started = []
    monkeypatch.setattr(local_models.threading, "Thread",
                        lambda target, args, **kw: type("T", (), {"start": lambda self: started.append(args)})())
    body = client.get("/api/v1/local-models").json()
    small = next(m for m in body["stt"]["models"] if m["id"] == "small")
    assert small["installed"] is True and small["status"] == "installed"
    turbo = next(m for m in body["stt"]["models"] if m["id"] == "large-v3-turbo")
    assert turbo["installed"] is False and turbo["downloadable"] is True
    assert body["llm"]["online"] is True

    response = client.post("/api/v1/local-models", json={"kind": "stt", "model": "large-v3-turbo"})
    assert response.status_code == 202 and response.json()["status"] == "downloading"
    assert started == [("stt", "large-v3-turbo")]
    # Unduhan yang sedang berjalan tidak dimulai dua kali.
    client.post("/api/v1/local-models", json={"kind": "stt", "model": "large-v3-turbo"})
    assert started == [("stt", "large-v3-turbo")]
    turbo = next(m for m in client.get("/api/v1/local-models").json()["stt"]["models"] if m["id"] == "large-v3-turbo")
    assert turbo["status"] == "downloading"
    local_models._downloads.clear()

    assert client.post("/api/v1/local-models", json={"kind": "stt", "model": "small"}).json()["status"] == "installed"
    assert client.post("/api/v1/local-models", json={"kind": "llm", "model": "org/apa-saja"}).status_code == 422
    local["ollama"] = None
    response = client.post("/api/v1/local-models", json={"kind": "llm", "model": "qwen3:8b"})
    assert response.status_code == 422 and "Ollama belum berjalan" in response.json()["detail"]
