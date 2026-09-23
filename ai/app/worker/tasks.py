import os
from celery import Celery
from app.database.session import SessionLocal
from app.models.job_record import JobRecord, JobStatus

CELERY_BROKER_URL = os.getenv("CELERY_BROKER_URL", "redis://localhost:6379/0")

celery_app = Celery("transcription_worker", broker=CELERY_BROKER_URL)

@celery_app.task(name="process_audio_job")
def process_audio_job(job_id: str):
    db = SessionLocal()
    try:
        job = db.query(JobRecord).filter(JobRecord.id == job_id).first()
        if job:
            job.status = JobStatus.processing
            db.commit()
            print(f"Job {job_id} is now PROCESSING. file_path: {job.file_path}")
        else:
            print(f"Job {job_id} not found in database.")
    except Exception as e:
        print(f"Error processing job {job_id}: {e}")
        db.rollback()
    finally:
        db.close()
