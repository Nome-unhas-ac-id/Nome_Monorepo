import json
import uuid

import pytest
from sqlalchemy import create_engine, inspect, text

from app.database.schema import ensure_schema
from app.database.session import SessionLocal
from app.models.job_record import JobRecord, JobStatus
from app.services.llm_factory import LLMFactory
from app.services.stt_factory import STTFactory, TranscriptResult
from app.worker import tasks


class FakeSTT:
    calls = []
    prompts = []
    keys = []

    def __init__(self, provider_id, fail=False, result=None):
        self.provider_id, self.fail, self.result = provider_id, fail, result

    def __call__(self, model, api_key=None):
        FakeSTT.calls.append((self.provider_id, model))
        FakeSTT.keys.append(api_key)
        outer = self

        class Instance:
            def transcribe(self, chunks, prompt="", language=""):
                FakeSTT.prompts.append((prompt, language))
                if outer.fail:
                    raise RuntimeError("kuota habis")
                if outer.result is not None:
                    return outer.result
                return TranscriptResult.plain(f"transkrip dari {outer.provider_id}/{model}")
        return Instance()


CLEAN_REPLY = {
    "clean_text": "Saya sudah mengirim laporan ke Andi Baso.",
    "entities": [{"text": "Andi Baso", "type": "person", "uncertain": False}],
}


@pytest.fixture
def worker(monkeypatch):
    FakeSTT.calls, FakeSTT.prompts, FakeSTT.keys = [], [], []
    llm_calls = []
    webhooks = []
    monkeypatch.setattr(tasks.AudioProcessor, "process_audio", staticmethod(lambda src, out: ["chunk.mp3"]))
    monkeypatch.setattr(tasks, "_dispatch_webhook", lambda webhook_url, payload: webhooks.append(payload))

    def fake_complete(selection, messages, json_mode=False):
        llm_calls.append((str(selection), "rapikan" if json_mode else "notulen"))
        if selection.provider.id == "gemini":
            raise RuntimeError("503")
        if json_mode:
            return json.dumps(CLEAN_REPLY)
        return f"notulen oleh {selection}"
    monkeypatch.setattr(LLMFactory, "complete", staticmethod(fake_complete))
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
    assert llm_calls == [
        ("gemini/gemini-3.6-flash", "rapikan"),
        ("ollama/qwen3:4b", "rapikan"),
        ("ollama/qwen3:4b", "notulen"),
    ]
    assert (job.stt_provider, job.stt_model, job.llm_provider, job.llm_model) == ("local", "small", "ollama", "qwen3:4b")
    assert job.structured_minutes == "notulen oleh ollama/qwen3:4b"
    assert webhooks[-1]["status"] == "completed"
    assert (webhooks[-1]["stt_provider"], webhooks[-1]["llm_model"]) == ("local", "qwen3:4b")


def test_key_pengguna_dipakai_provider_dan_cadangan_yang_belum_diunduh_dilewati(worker, monkeypatch, local):
    llm_calls, webhooks = worker
    keys_seen = []
    original = tasks.LLMFactory.complete

    def complete(selection, messages, json_mode=False):
        keys_seen.append(selection.api_key)
        return original(selection, messages, json_mode)
    monkeypatch.setattr(LLMFactory, "complete", staticmethod(complete))
    monkeypatch.setattr(STTFactory, "_providers", {"groq": FakeSTT("groq", fail=True), "local": FakeSTT("local")})
    local["stt"] = []  # Whisper lokal belum diunduh: cadangan dilewati
    job_id = make_job(stt_provider="groq", llm_provider="openai")

    tasks.process_audio_job(job_id, api_keys={"groq": "gsk_user_1", "openai": "sk-user-1"})

    assert FakeSTT.calls == [("groq", "whisper-large-v3-turbo")] and FakeSTT.keys == ["gsk_user_1"]
    assert load(job_id).status == JobStatus.failed
    assert "no fallback" in webhooks[-1]["error"]

    FakeSTT.calls.clear()
    monkeypatch.setattr(STTFactory, "_providers", {"groq": FakeSTT("groq")})
    job_id = make_job(stt_provider="groq", llm_provider="openai")
    tasks.process_audio_job(job_id, api_keys={"groq": "gsk_user_1", "openai": "sk-user-1"})
    assert load(job_id).status == JobStatus.completed
    assert set(keys_seen) == {"sk-user-1"}


def test_job_lama_tanpa_kolom_model_memakai_default_provider(worker, monkeypatch):
    llm_calls, _ = worker
    monkeypatch.setattr(STTFactory, "_providers", {"groq": FakeSTT("groq"), "local": FakeSTT("local")})
    job_id = make_job(stt_provider="groq-whisper", llm_provider="ollama/qwen2.5:14b")

    tasks.process_audio_job(job_id)

    assert FakeSTT.calls == [("groq", "whisper-large-v3-turbo")]
    assert [call[0] for call in llm_calls] == ["ollama/qwen2.5:14b", "ollama/qwen2.5:14b"]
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


def test_alur_otomatis_tanpa_glosarium(worker, monkeypatch):
    """Pengguna hanya mengunggah audio: kamus bawaan dikirim ke STT, hasil berisi entitas."""
    _, webhooks = worker
    marked = TranscriptResult("sudah mi kukirim ke Andi Baso", "sudah mi kukirim ke {?Andi Baso?}", True)
    monkeypatch.setattr(STTFactory, "_providers", {"groq": FakeSTT("groq", result=marked)})
    job_id = make_job(stt_provider="groq", llm_provider="ollama")

    tasks.process_audio_job(job_id)

    prompt, language = FakeSTT.prompts[0]
    assert language == "id"
    assert "ji" in prompt and "pale" in prompt and "Makassar" in prompt
    job = load(job_id)
    assert job.status == JobStatus.completed
    assert job.transcript == "sudah mi kukirim ke Andi Baso"          # teks mentah STT, kontrak lama
    assert job.clean_transcript == CLEAN_REPLY["clean_text"]
    # LLM bilang yakin, tetapi STT ragu pada "Andi Baso": kode memaksa uncertain.
    expected = [{"text": "Andi Baso", "type": "person", "uncertain": True}]
    assert json.loads(job.entities) == expected
    assert webhooks[-1]["entities"] == expected
    assert webhooks[-1]["clean_transcript"] == CLEAN_REPLY["clean_text"]


def test_glosarium_pengguna_masuk_prompt_stt_dan_llm(worker, monkeypatch):
    llm_calls, _ = worker
    seen = []
    original = LLMFactory.complete

    def spy(selection, messages, json_mode=False):
        seen.append(messages[-1]["content"])
        return original(selection, messages, json_mode)
    monkeypatch.setattr(LLMFactory, "complete", staticmethod(spy))
    monkeypatch.setattr(STTFactory, "_providers", {"groq": FakeSTT("groq")})
    job_id = make_job(stt_provider="groq", llm_provider="ollama", glossary="Karaeng Pattingalloang\nBappelitbangda")

    tasks.process_audio_job(job_id)

    assert FakeSTT.prompts[0][0].startswith("Karaeng Pattingalloang, Bappelitbangda.")
    assert "Karaeng Pattingalloang; Bappelitbangda" in seen[0]
    assert load(job_id).status == JobStatus.completed


def test_cleanup_dimatikan_notulen_dari_transkrip_mentah(worker, monkeypatch):
    llm_calls, webhooks = worker
    monkeypatch.setattr(tasks.settings, "TRANSCRIPT_CLEANUP", False)
    monkeypatch.setattr(STTFactory, "_providers", {"groq": FakeSTT("groq")})
    job_id = make_job(stt_provider="groq", llm_provider="ollama")

    tasks.process_audio_job(job_id)

    job = load(job_id)
    assert llm_calls == [("ollama/qwen3:4b", "notulen")]
    assert (job.clean_transcript, job.entities) == (None, None)
    assert webhooks[-1]["entities"] is None and job.status == JobStatus.completed


def test_json_rusak_tidak_menggagalkan_job(worker, monkeypatch):
    llm_calls, _ = worker

    def broken(selection, messages, json_mode=False):
        llm_calls.append((str(selection), "rapikan" if json_mode else "notulen"))
        return "maaf, saya tidak bisa" if json_mode else "notulen"
    monkeypatch.setattr(LLMFactory, "complete", staticmethod(broken))
    monkeypatch.setattr(STTFactory, "_providers", {"groq": FakeSTT("groq")})
    job_id = make_job(stt_provider="groq", llm_provider="ollama")

    tasks.process_audio_job(job_id)

    job = load(job_id)
    assert job.status == JobStatus.completed
    assert job.clean_transcript == "transkrip dari groq/whisper-large-v3-turbo"  # teks mentah dipakai
    assert json.loads(job.entities) == []
    assert [c[1] for c in llm_calls] == ["rapikan", "rapikan", "notulen"]       # dicoba ulang sekali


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
    assert {"stt_model", "llm_model", "glossary", "clean_transcript", "entities"} <= columns
