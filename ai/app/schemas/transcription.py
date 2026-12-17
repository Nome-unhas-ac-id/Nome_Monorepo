from typing import Optional
from pydantic import BaseModel, ConfigDict
from app.models.job_record import JobStatus


class TranscriptionResponse(BaseModel):
    job_id: str
    status: JobStatus
    message: str
    stt_provider: Optional[str] = None
    stt_model: Optional[str] = None
    llm_provider: Optional[str] = None
    llm_model: Optional[str] = None

    model_config = ConfigDict(from_attributes=True)


class JobResultResponse(BaseModel):
    job_id: str
    status: JobStatus
    transcript: Optional[str] = None
    structured_minutes: Optional[str] = None
    # Saat job berjalan: pilihan yang diminta. Setelah tiap tahap selesai:
    # provider/model yang benar-benar dipakai (bisa cadangan).
    stt_provider: Optional[str] = None
    stt_model: Optional[str] = None
    llm_provider: Optional[str] = None
    llm_model: Optional[str] = None

    model_config = ConfigDict(from_attributes=True)
