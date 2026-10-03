import os
import shutil
import logging
from celery import Celery
from app.database.session import SessionLocal
from app.models.job_record import JobRecord, JobStatus
from app.services.audio_processor import AudioProcessor
from app.services.stt_factory import STTFactory
from app.services.llm_factory import LLMFactory
from app.core.config import settings

CELERY_BROKER_URL = os.getenv("CELERY_BROKER_URL", "redis://localhost:6379/0")

celery_app = Celery("transcription_worker", broker=CELERY_BROKER_URL)

AUDIO_CHUNK_DIR = os.getenv("AUDIO_CHUNK_DIR", "/app/audio_chunks/")

logger = logging.getLogger(__name__)

@celery_app.task(name="process_audio_job")
def process_audio_job(job_id: str):
    db = SessionLocal()
    job = None
    try:
        # Get Job from DB
        job = db.query(JobRecord).filter(JobRecord.id == job_id).first()
        if not job:
            logger.error(f"Job {job_id} not found in database.")
            return

        # Update status to processing
        job.status = JobStatus.processing
        db.commit()
        logger.info(f"Job {job_id} is now PROCESSING. file_path: {job.file_path}")

        # Chunk output directory
        job_output_dir = os.path.join(AUDIO_CHUNK_DIR, job_id)
        
        # 1. AUDIO PROCESSING (Chunking)
        logger.info(f"Starting audio processing (downsampling & chunking) for {job_id}...")
        chunks = AudioProcessor.process_audio(job.file_path, job_output_dir)
        
        # 2. SPEECH-TO-TEXT (Transcription with Fallback)
        logger.info(f"Job {job_id} audio processing completed. Transcribing {len(chunks)} chunks...")
        primary_stt = job.stt_provider if job.stt_provider else settings.DEFAULT_STT_PROVIDER
        fallback_stt = settings.FALLBACK_STT
        
        transcript = STTFactory.transcribe_with_fallback(
            chunks, 
            primary=primary_stt, 
            fallback=fallback_stt
        )
        job.transcript = transcript
        db.commit()
        logger.info(f"Job {job_id} transcription completed.")
        
        # 3. LLM SUMMARIZATION (Meeting Minutes with Fallback)
        logger.info(f"Starting LLM summarization for {job_id}...")
        primary_llm = job.llm_provider if job.llm_provider else settings.DEFAULT_LLM_PROVIDER
        fallback_llm = settings.FALLBACK_LLM
        
        structured_minutes = LLMFactory.generate_minutes_with_fallback(
            transcript, 
            primary_model=primary_llm, 
            fallback_model=fallback_llm
        )
        
        # 4. SAVE FINAL RESULT & CLEANUP
        job.structured_minutes = structured_minutes
        job.status = JobStatus.completed
        db.commit()
        logger.info(f"Job {job_id} marked as COMPLETED in database.")
        
        # Clean up chunk files to save storage
        if os.path.exists(job_output_dir):
            shutil.rmtree(job_output_dir)
            logger.info(f"Cleaned up chunk directory: {job_output_dir}")
            
    except Exception as e:
        logger.error(f"Error processing job {job_id}: {e}")
        db.rollback()
        # Mark as failed in DB
        if job:
            try:
                job.status = JobStatus.failed
                db.commit()
                logger.info(f"Job {job_id} marked as FAILED in database.")
            except Exception as update_err:
                logger.error(f"Failed to update job status to failed: {update_err}")
                db.rollback()
    finally:
        db.close()
