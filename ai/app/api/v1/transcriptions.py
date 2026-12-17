import os
import uuid
import shutil
from fastapi import APIRouter, Depends, UploadFile, File, Form, status, HTTPException
from sqlalchemy.orm import Session
from pydantic import AnyHttpUrl
from typing import Optional

from app.core.config import settings
from app.database.session import get_db
from app.models.job_record import JobRecord, JobStatus
from app.schemas.transcription import TranscriptionResponse, JobResultResponse, load_entities
from app.services.lexicon import GlossaryError, parse_glossary
from app.services.providers import Availability, ProviderSelectionError, clean_keys, resolve
from app.worker.tasks import process_audio_job

router = APIRouter()


@router.post("", response_model=TranscriptionResponse, status_code=status.HTTP_202_ACCEPTED)
async def create_transcription_job(
    audio: UploadFile = File(...),
    webhook_url: Optional[AnyHttpUrl] = Form(None),
    stt_provider: Optional[str] = Form(None),
    stt_model: Optional[str] = Form(None),
    llm_provider: Optional[str] = Form(None),
    llm_model: Optional[str] = Form(None),
    glossary: Optional[str] = Form(None),
    api_keys: Optional[str] = Form(None),
    db: Session = Depends(get_db),
):
    """
    Terima file audio dan antrekan job transkripsi + pembuatan notulen.

    - **audio**: File audio (mp3, wav, m4a, ogg, dll.).
    - **webhook_url** *(opsional)*: URL yang akan di-POST saat job selesai.
    - **stt_provider** *(opsional)*: `groq` | `openai` | `gemini` | `openrouter` | `local`.
    - **stt_model** *(opsional)*: model STT; default model provider tersebut.
    - **llm_provider** *(opsional)*: `gemini` | `openai` | `groq` | `anthropic` | `openrouter` | `ollama`.
    - **llm_model** *(opsional)*: model LLM tanpa awalan provider; default model provider tersebut.
    - **glossary** *(opsional)*: nama/istilah dengan ejaan resmi, dipisah baris baru, koma,
      atau titik koma (maks 50 istilah, 1000 karakter). Tanpa glosarium, kamus bawaan
      dialek Makassar/Sulsel tetap dipakai.
    - **api_keys** *(opsional)*: objek JSON API key pengguna, mis. `{"gemini": "..."}`
      (gemini, openai, anthropic, groq, openrouter). Didahulukan dari key server dan
      hanya dibawa ke worker untuk job ini; tidak disimpan di database.

    Tanpa provider dipakai PRIMARY_STT/PRIMARY_LLM bila siap, selain itu provider
    pertama yang siap. Provider tanpa API key dan model lokal yang belum diunduh
    ditolak 422, begitu pula bila belum ada satu pun provider yang siap.
    Nama lama tetap diterima (`groq-whisper`, `gemini/gemini-3.8-flash`, ...).
    Daftar provider dan model: `GET /api/v1/providers` atau `POST /api/v1/providers/catalog`.
    """
    try:
        keys = clean_keys(api_keys)
        availability = Availability(keys)
        stt = resolve("stt", stt_provider, stt_model, require_configured=True, availability=availability)
        llm = resolve("llm", llm_provider, llm_model, require_configured=True, availability=availability)
        glossary_terms = parse_glossary(glossary)
    except (ProviderSelectionError, GlossaryError) as e:
        raise HTTPException(status_code=422, detail=str(e))

    os.makedirs(settings.AUDIO_DIR, exist_ok=True)

    file_extension = os.path.splitext(audio.filename)[1] if audio.filename else ".wav"
    job_id = str(uuid.uuid4())
    file_name = f"{job_id}{file_extension}"
    file_path = os.path.join(settings.AUDIO_DIR, file_name)

    with open(file_path, "wb") as buffer:
        shutil.copyfileobj(audio.file, buffer)

    job_record = JobRecord(
        id=job_id,
        file_path=file_path,
        webhook_url=str(webhook_url) if webhook_url else None,
        stt_provider=stt.provider.id,
        stt_model=stt.model,
        llm_provider=llm.provider.id,
        llm_model=llm.model,
        glossary="\n".join(glossary_terms) or None,
        status=JobStatus.pending,
    )
    db.add(job_record)
    db.commit()
    db.refresh(job_record)

    # Trigger task asinkron Celery
    # Key pengguna hanya dibawa pesan Celery untuk job ini, tidak disimpan di database.
    process_audio_job.delay(job_id, api_keys=keys or None)

    return TranscriptionResponse(
        job_id=job_id,
        status=JobStatus.pending,
        message="Audio received and job is now pending.",
        stt_provider=stt.provider.id,
        stt_model=stt.model,
        llm_provider=llm.provider.id,
        llm_model=llm.model,
    )


@router.get("/{job_id}", response_model=JobResultResponse)
def get_transcription_result(job_id: str, db: Session = Depends(get_db)):
    """
    Ambil status dan hasil transkripsi/notulen berdasarkan `job_id`.
    """
    job_record = db.query(JobRecord).filter(JobRecord.id == job_id).first()

    if not job_record:
        raise HTTPException(status_code=404, detail="Job not found")

    return JobResultResponse(
        job_id=job_record.id,
        status=job_record.status,
        transcript=job_record.transcript,
        clean_transcript=job_record.clean_transcript,
        entities=load_entities(job_record.entities),
        structured_minutes=job_record.structured_minutes,
        stt_provider=job_record.stt_provider,
        stt_model=job_record.stt_model,
        llm_provider=job_record.llm_provider,
        llm_model=job_record.llm_model,
    )
