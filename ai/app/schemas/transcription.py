import json
import logging
from typing import List, Literal, Optional
from pydantic import BaseModel, ConfigDict
from app.models.job_record import JobStatus

logger = logging.getLogger(__name__)


class TranscriptionResponse(BaseModel):
    job_id: str
    status: JobStatus
    message: str
    stt_provider: Optional[str] = None
    stt_model: Optional[str] = None
    llm_provider: Optional[str] = None
    llm_model: Optional[str] = None

    model_config = ConfigDict(from_attributes=True)


class Entity(BaseModel):
    text: str                   # "[tidak jelas]" bila tidak terbaca
    type: Literal["person", "place", "organization", "term"]
    uncertain: bool             # true = ejaan/kebenaran belum pasti; jangan dianggap fakta


class JobResultResponse(BaseModel):
    job_id: str
    status: JobStatus
    transcript: Optional[str] = None
    # Tahap kedua (opsional): transkrip dalam bahasa Indonesia baku + entitas.
    clean_transcript: Optional[str] = None
    entities: Optional[List[Entity]] = None
    structured_minutes: Optional[str] = None
    # Saat job berjalan: pilihan yang diminta. Setelah tiap tahap selesai:
    # provider/model yang benar-benar dipakai (bisa cadangan).
    stt_provider: Optional[str] = None
    stt_model: Optional[str] = None
    llm_provider: Optional[str] = None
    llm_model: Optional[str] = None

    model_config = ConfigDict(from_attributes=True)


def load_entities(raw: Optional[str]) -> Optional[list]:
    """Baca kolom `entities` (JSON); None bila kosong atau rusak."""
    if not raw:
        return None
    try:
        data = json.loads(raw)
    except json.JSONDecodeError:
        logger.warning("Stored entities are not valid JSON; ignoring")
        return None
    return data if isinstance(data, list) else None
