import os
import uuid
import shutil
from fastapi import APIRouter, Depends, UploadFile, File, Form, status, HTTPException
from sqlalchemy.orm import Session
from pydantic import AnyHttpUrl
from typing import Optional

from app.database.session import get_db
from app.models.job_record import JobRecord, JobStatus
from app.schemas.transcription import TranscriptionResponse, JobResultResponse
from app.worker.tasks import process_audio_job

router = APIRouter()

AUDIO_DIR = "/app/audio_data/"

@router.post("/", response_model=TranscriptionResponse, status_code=status.HTTP_202_ACCEPTED)
async def create_transcription_job(
    audio: UploadFile = File(...),
    webhook_url: Optional[AnyHttpUrl] = Form(None),
    stt_provider: str = Form("groq-whisper"),
    llm_provider: str = Form("gemini-1.5"),
    db: Session = Depends(get_db)
):
    os.makedirs(AUDIO_DIR, exist_ok=True)
    
    file_extension = os.path.splitext(audio.filename)[1] if audio.filename else ".wav"
    job_id = str(uuid.uuid4())
    file_name = f"{job_id}{file_extension}"
    file_path = os.path.join(AUDIO_DIR, file_name)
    
    with open(file_path, "wb") as buffer:
        shutil.copyfileobj(audio.file, buffer)
        
    job_record = JobRecord(
        id=job_id,
        file_path=file_path,
        webhook_url=str(webhook_url) if webhook_url else None,
        stt_provider=stt_provider,
        llm_provider=llm_provider,
        status=JobStatus.pending
    )
    db.add(job_record)
    db.commit()
    db.refresh(job_record)
    
    # Trigger task asinkron
    process_audio_job.delay(job_id)
    
    return TranscriptionResponse(
        job_id=job_id,
        status=JobStatus.pending,
        message="Audio received and job is now pending."
    )

@router.get("/{job_id}", response_model=JobResultResponse)
def get_transcription_result(job_id: str, db: Session = Depends(get_db)):
    job_record = db.query(JobRecord).filter(JobRecord.id == job_id).first()
    
    if not job_record:
        raise HTTPException(status_code=404, detail="Job not found")
        
    return JobResultResponse(
        job_id=job_record.id,
        status=job_record.status,
        transcript=job_record.transcript,
        structured_minutes=job_record.structured_minutes
    )
