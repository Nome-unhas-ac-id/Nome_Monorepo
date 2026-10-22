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
from app.schemas.transcription import TranscriptionResponse, JobResultResponse
from app.worker.tasks import process_audio_job

router = APIRouter()


@router.post("", response_model=TranscriptionResponse, status_code=status.HTTP_202_ACCEPTED)
async def create_transcription_job(
    audio: UploadFile = File(...),
    webhook_url: Optional[AnyHttpUrl] = Form(None),
    stt_provider: str = Form(None),
    llm_provider: str = Form(None),
    db: Session = Depends(get_db),
):
    """
    Terima file audio dan antrekan job transkripsi + pembuatan notulen.

    - **audio**: File audio (mp3, wav, m4a, ogg, dll.).
    - **webhook_url** *(opsional)*: URL yang akan di-POST saat job selesai.
    - **stt_provider** *(opsional)*: Override provider STT. Default dari `PRIMARY_STT` di config.
      - Pilihan: `groq-whisper` | `openai-whisper` | `local-whisper`
    - **llm_provider** *(opsional)*: Override model LLM (format LiteLLM). Default dari `PRIMARY_LLM` di config.
      - Contoh: `gemini/gemini-1.5-flash` | `gpt-4o-mini` | `groq/llama-3.3-70b-versatile` | `ollama/qwen2.5:14b`
    """
    os.makedirs(settings.AUDIO_DIR, exist_ok=True)

    file_extension = os.path.splitext(audio.filename)[1] if audio.filename else ".wav"
    job_id = str(uuid.uuid4())
    file_name = f"{job_id}{file_extension}"
    file_path = os.path.join(settings.AUDIO_DIR, file_name)

    with open(file_path, "wb") as buffer:
        shutil.copyfileobj(audio.file, buffer)

    # Gunakan nilai dari config jika client tidak menentukan provider
    resolved_stt = stt_provider or settings.PRIMARY_STT
    resolved_llm = llm_provider or settings.PRIMARY_LLM

    job_record = JobRecord(
        id=job_id,
        file_path=file_path,
        webhook_url=str(webhook_url) if webhook_url else None,
        stt_provider=resolved_stt,
        llm_provider=resolved_llm,
        status=JobStatus.pending,
    )
    db.add(job_record)
    db.commit()
    db.refresh(job_record)

    # Trigger task asinkron Celery
    process_audio_job.delay(job_id)

    return TranscriptionResponse(
        job_id=job_id,
        status=JobStatus.pending,
        message="Audio received and job is now pending.",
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
        structured_minutes=job_record.structured_minutes,
    )
