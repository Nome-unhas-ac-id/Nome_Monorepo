import uuid

import pytest
from sqlalchemy import create_engine, inspect, text

from app.database.schema import ensure_schema
from app.database.session import SessionLocal
from app.models.job_record import JobRecord, JobStatus
from app.services.llm_factory import LLMFactory
from app.services.stt_factory import STTFactory
from app.worker import tasks


class FakeSTT:
    calls = []

    def __init__(self, provider_id, fail=False):
        self.provider_id, self.fail = provider_id, fail

    def __call__(self, model):
        FakeSTT.calls.append((self.provider_id, model))
        outer = self

        class Instance:
            def transcribe(self, chunks):
                if outer.fail:
                    raise RuntimeError("kuota habis")
                return f"transkrip dari {outer.provider_id}/{model}"
        return Instance()


@pytest.fixture
def worker(monkeypatch):
    FakeSTT.calls = []
    llm_calls = []
    webhooks = []
    monkeypatch.setattr(tasks.AudioProcessor, "process_audio", staticmethod(lambda src, out: ["chunk.mp3"]))
    monkeypatch.setattr(tasks, "_dispatch_webhook", lambda webhook_url, payload: webhooks.append(payload))

    def fake_llm(transcript, selection):
        llm_calls.append(str(selection))
        if selection.provider.id == "gemini":
            raise RuntimeError("503")
        return f"notulen oleh {selection}"
    monkeypatch.setattr(LLMFactory, "generate_minutes", staticmethod(fake_llm))
    return llm_calls, webhooks


def make_job(**fields):
    db = SessionLocal()
    job_id = str(uuid.uuid4())
    job = JobRecord(id=job_id, file_path="/tmp/x.mp3", webhook_url="http://backend/hook",
                    status=JobStatus.pending, **fields)
    db.add(job)
    db.commit()
    db.close()
    return job_id


def load(job_id):
    db = SessionLocal()
    try:
        return db.query(JobRecord).filter(JobRecord.id == job_id).one()
    finally:
        db.close()


def test_job_memakai_pilihan_dan_mencatat_cadangan_yang_dipakai(worker, monkeypatch):
    llm_calls, webhooks = worker
    monkeypatch.setattr(STTFactory, "_providers", {"groq": FakeSTT("groq", fail=True), "local": FakeSTT("local")})
    job_id = make_job(stt_provider="groq", stt_model="whisper-large-v3", llm_provider="gemini", llm_model="gemini-3.6-flash")

    tasks.process_audio_job(job_id)

    job = load(job_id)
    assert job.status == JobStatus.completed
    assert FakeSTT.calls == [("groq", "whisper-large-v3"), ("local", "small")]
    assert llm_calls == ["gemini/gemini-3.6-flash", "ollama/qwen3:4b"]
    assert (job.stt_provider, job.stt_model, job.llm_provider, job.llm_model) == ("local", "small", "ollama", "qwen3:4b")
    assert job.structured_minutes == "notulen oleh ollama/qwen3:4b"
    assert webhooks[-1]["status"] == "completed"
    assert (webhooks[-1]["stt_provider"], webhooks[-1]["llm_model"]) == ("local", "qwen3:4b")


def test_job_lama_tanpa_kolom_model_memakai_default_provider(worker, monkeypatch):
    llm_calls, _ = worker
    monkeypatch.setattr(STTFactory, "_providers", {"groq": FakeSTT("groq"), "local": FakeSTT("local")})
    job_id = make_job(stt_provider="groq-whisper", llm_provider="ollama/qwen2.5:14b")

    tasks.process_audio_job(job_id)

    assert FakeSTT.calls == [("groq", "whisper-large-v3-turbo")]
    assert llm_calls == ["ollama/qwen2.5:14b"]
    assert load(job_id).status == JobStatus.completed


def test_tanpa_cadangan_job_gagal_dan_webhook_gagal_dikirim(worker, monkeypatch):
    _, webhooks = worker
    monkeypatch.setattr(tasks.settings, "FALLBACK_STT", "none")
    monkeypatch.setattr(STTFactory, "_providers", {"groq": FakeSTT("groq", fail=True), "local": FakeSTT("local")})
    job_id = make_job(stt_provider="groq", llm_provider="ollama")

    tasks.process_audio_job(job_id)

    assert FakeSTT.calls == [("groq", "whisper-large-v3-turbo")]
    assert load(job_id).status == JobStatus.failed
    assert webhooks[-1]["status"] == "failed" and "kuota habis" in webhooks[-1]["error"]


def test_ensure_schema_menambah_kolom_ke_tabel_lama(tmp_path):
    engine = create_engine(f"sqlite:///{tmp_path}/lama.db")
    with engine.begin() as conn:
        conn.execute(text(
            "CREATE TABLE job_records (id VARCHAR(36) PRIMARY KEY, file_path VARCHAR(255) NOT NULL,"
            " webhook_url VARCHAR(255), stt_provider VARCHAR(50) NOT NULL, llm_provider VARCHAR(50) NOT NULL,"
            " status VARCHAR(10) NOT NULL, transcript TEXT, structured_minutes TEXT,"
            " created_at DATETIME, updated_at DATETIME)"))

    ensure_schema(engine)
    ensure_schema(engine)  # aman dijalankan ulang

    columns = {c["name"] for c in inspect(engine).get_columns("job_records")}
    assert {"stt_model", "llm_model"} <= columns
