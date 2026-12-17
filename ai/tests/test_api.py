import json
import os

import pytest
from fastapi.testclient import TestClient

from app.api.v1 import providers as providers_api
from app.core.config import settings
from app.database.session import SessionLocal
from app.main import app
from app.models.job_record import JobRecord
from app.worker import tasks


@pytest.fixture
def client(monkeypatch):
    queued = []
    monkeypatch.setattr(tasks.process_audio_job, "delay", lambda job_id: queued.append(job_id))
    monkeypatch.setattr(providers_api, "_ollama_online", lambda: True)
    c = TestClient(app)
    c.queued = queued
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


def test_tanpa_pilihan_memakai_default_server(client):
    response = upload(client)
    assert response.status_code == 202
    body = response.json()
    assert (body["stt_provider"], body["stt_model"]) == ("groq", "whisper-large-v3-turbo")
    assert (body["llm_provider"], body["llm_model"]) == ("gemini", "gemini-3.8-flash")
    job = record(body["job_id"])
    assert (job.stt_provider, job.stt_model, job.llm_provider, job.llm_model) == (
        "groq", "whisper-large-v3-turbo", "gemini", "gemini-3.8-flash")
    assert client.queued == [body["job_id"]]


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
