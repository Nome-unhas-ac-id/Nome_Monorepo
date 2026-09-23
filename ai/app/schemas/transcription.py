from pydantic import BaseModel, ConfigDict
from app.models.job_record import JobStatus

class TranscriptionResponse(BaseModel):
    job_id: str
    status: JobStatus
    message: str

    model_config = ConfigDict(from_attributes=True)
