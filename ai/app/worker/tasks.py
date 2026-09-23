import os
import shutil
from celery import Celery
from app.database.session import SessionLocal
from app.models.job_record import JobRecord, JobStatus
from app.services.audio_processor import AudioProcessor
from app.services.stt_router import STTRouter
from app.services.llm_router import LLMRouter

CELERY_BROKER_URL = os.getenv("CELERY_BROKER_URL", "redis://localhost:6379/0")

celery_app = Celery("transcription_worker", broker=CELERY_BROKER_URL)

AUDIO_CHUNK_DIR = os.getenv("AUDIO_CHUNK_DIR", "/app/audio_chunks/")

@celery_app.task(name="process_audio_job")
def process_audio_job(job_id: str):
    db = SessionLocal()
    job = None
    try:
        # Get Job from DB
        job = db.query(JobRecord).filter(JobRecord.id == job_id).first()
        if not job:
            print(f"Job {job_id} not found in database.")
            return

        # Update status to processing
        job.status = JobStatus.processing
        db.commit()
        print(f"Job {job_id} is now PROCESSING. file_path: {job.file_path}")

        # Chunk output directory
        job_output_dir = os.path.join(AUDIO_CHUNK_DIR, job_id)
        
        # 1. AUDIO PROCESSING (Chunking)
        print(f"Starting audio processing (downsampling & chunking) for {job_id}...")
        chunks = AudioProcessor.process_audio(job.file_path, job_output_dir)
        
        # 2. SPEECH-TO-TEXT (Transcription)
        print(f"Job {job_id} audio processing completed. Transcribing {len(chunks)} chunks...")
        transcript = STTRouter.transcribe_chunks(chunks, job.stt_provider)
        job.transcript = transcript
        db.commit()
        print(f"Job {job_id} transcription completed.")
        
        # 3. LLM SUMMARIZATION (Meeting Minutes)
        print(f"Starting LLM summarization for {job_id} using {job.llm_provider}...")
        structured_minutes = LLMRouter.generate_minutes(transcript, job.llm_provider)
        
        # 4. SAVE FINAL RESULT & CLEANUP
        job.structured_minutes = structured_minutes
        job.status = JobStatus.completed
        db.commit()
        print(f"Job {job_id} marked as COMPLETED in database.")
        
        # Clean up chunk files to save storage
        if os.path.exists(job_output_dir):
            shutil.rmtree(job_output_dir)
            print(f"Cleaned up chunk directory: {job_output_dir}")
            
    except Exception as e:
        print(f"Error processing job {job_id}: {e}")
        db.rollback()
        # Mark as failed in DB
        if job:
            try:
                job.status = JobStatus.failed
                db.commit()
                print(f"Job {job_id} marked as FAILED in database.")
            except Exception as update_err:
                print(f"Failed to update job status to failed: {update_err}")
                db.rollback()
    finally:
        db.close()
