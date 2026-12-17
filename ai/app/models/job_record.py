import uuid
import enum
from datetime import datetime, timezone
from sqlalchemy import Column, String, Enum, DateTime, Text
from sqlalchemy.dialects.mysql import LONGTEXT
from app.database.session import Base

# TEXT MySQL hanya 64 KB; transkrip rapat panjang bisa melebihinya.
LongText = Text().with_variant(LONGTEXT(), "mysql")

class JobStatus(str, enum.Enum):
    pending = "pending"
    processing = "processing"
    completed = "completed"
    failed = "failed"

class JobRecord(Base):
    __tablename__ = "job_records"

    id = Column(String(36), primary_key=True, default=lambda: str(uuid.uuid4()))
    file_path = Column(String(255), nullable=False)
    webhook_url = Column(String(255), nullable=True)
    stt_provider = Column(String(50), nullable=False)
    stt_model = Column(String(255), nullable=True)      # None pada job lama: model default provider
    llm_provider = Column(String(50), nullable=False)
    llm_model = Column(String(255), nullable=True)
    glossary = Column(Text, nullable=True)              # opsional, satu istilah per baris
    status = Column(Enum(JobStatus), default=JobStatus.pending, nullable=False)
    transcript = Column(Text, nullable=True)
    clean_transcript = Column(LongText, nullable=True)  # transkrip dirapikan LLM
    entities = Column(LongText, nullable=True)          # JSON: [{text, type, uncertain}]
    structured_minutes = Column(Text, nullable=True)
    created_at = Column(DateTime, default=lambda: datetime.now(timezone.utc))
    updated_at = Column(DateTime, default=lambda: datetime.now(timezone.utc), onupdate=lambda: datetime.now(timezone.utc))
