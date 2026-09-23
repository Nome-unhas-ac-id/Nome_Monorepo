import os
from celery import Celery
from app.database.session import SessionLocal
from app.models.job_record import JobRecord, JobStatus
from app.services.audio_processor import AudioProcessor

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

        # Chunk output directory (one folder per job)
        job_output_dir = os.path.join(AUDIO_CHUNK_DIR, job_id)
        
        print(f"Starting audio processing (downsampling & chunking) for {job_id}...")
        chunks = AudioProcessor.process_audio(job.file_path, job_output_dir)
        
        print(f"Job {job_id} audio processing completed. Generated chunks:")
        for chunk in chunks:
            print(f" - {chunk}")

        # Future logic (STT processing) will go here
        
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
