import os
import hmac
import json
import shutil
import hashlib
import logging
import requests
from celery import Celery
from app.database.session import SessionLocal
from app.models.job_record import JobRecord, JobStatus
from app.services.audio_processor import AudioProcessor
from app.services.stt_factory import STTFactory
from app.services.llm_factory import LLMFactory
from app.core.config import settings

logger = logging.getLogger(__name__)

celery_app = Celery("transcription_worker", broker=settings.CELERY_BROKER_URL)


def _dispatch_webhook(webhook_url: str, payload: dict) -> None:
    """
    Kirimkan notifikasi hasil job ke webhook_url via HTTP POST.
    Kegagalan pengiriman tidak akan menggagalkan task Celery.
    Jika WEBHOOK_SECRET dikonfigurasi, header X-Webhook-Signature (HMAC SHA-256)
    akan disertakan agar penerima dapat memverifikasi keaslian payload.
    """
    try:
        logger.info(f"Dispatching webhook to: {webhook_url}")

        # Serialisasi payload ke raw bytes agar body yang dikirim
        # identik dengan body yang digunakan untuk menghitung signature.
        raw_payload = json.dumps(payload).encode("utf-8")

        headers = {"Content-Type": "application/json"}

        # Tambahkan HMAC SHA-256 signature jika secret dikonfigurasi.
        if settings.WEBHOOK_SECRET:
            signature = hmac.new(
                settings.WEBHOOK_SECRET.encode("utf-8"),
                raw_payload,
                hashlib.sha256,
            ).hexdigest()
            headers["X-Webhook-Signature"] = signature

        response = requests.post(
            webhook_url,
            data=raw_payload,
            timeout=10,
            headers=headers,
        )
        response.raise_for_status()
        logger.info(f"Webhook dispatched successfully. HTTP {response.status_code}")
    except requests.exceptions.Timeout:
        logger.warning(f"Webhook dispatch timed out for URL: {webhook_url}")
    except requests.exceptions.RequestException as e:
        logger.warning(f"Webhook dispatch failed for URL {webhook_url}: {e}")


@celery_app.task(name="process_audio_job")
def process_audio_job(job_id: str):
    db = SessionLocal()
    job = None
    try:
        # --- 1. Ambil Job dari DB & Tandai sebagai PROCESSING ---
        job = db.query(JobRecord).filter(JobRecord.id == job_id).first()
        if not job:
            logger.error(f"Job {job_id} not found in database.")
            return

        job.status = JobStatus.processing
        db.commit()
        logger.info(f"Job {job_id} is now PROCESSING. file_path: {job.file_path}")

        # --- 2. AUDIO PROCESSING (Downsampling & Chunking via FFmpeg) ---
        job_output_dir = os.path.join(settings.AUDIO_CHUNK_DIR, job_id)
        logger.info(f"Starting audio processing (downsampling & chunking) for {job_id}...")
        chunks = AudioProcessor.process_audio(job.file_path, job_output_dir)
        logger.info(f"Job {job_id} audio processing completed. {len(chunks)} chunks generated.")

        # --- 3. SPEECH-TO-TEXT (Transcription with Fallback) ---
        primary_stt = job.stt_provider if job.stt_provider else settings.PRIMARY_STT
        fallback_stt = settings.FALLBACK_STT

        logger.info(f"Transcribing {len(chunks)} chunks [primary={primary_stt}, fallback={fallback_stt}]...")
        transcript = STTFactory.transcribe_with_fallback(
            chunks,
            primary=primary_stt,
            fallback=fallback_stt,
        )
        job.transcript = transcript
        db.commit()
        logger.info(f"Job {job_id} transcription completed.")

        # --- 4. LLM SUMMARIZATION (Meeting Minutes with Fallback) ---
        primary_llm = job.llm_provider if job.llm_provider else settings.PRIMARY_LLM
        fallback_llm = settings.FALLBACK_LLM

        logger.info(f"Starting LLM summarization [primary={primary_llm}, fallback={fallback_llm}]...")
        structured_minutes = LLMFactory.generate_minutes_with_fallback(
            transcript,
            primary_model=primary_llm,
            fallback_model=fallback_llm,
        )

        # --- 5. SIMPAN HASIL FINAL & CLEANUP ---
        job.structured_minutes = structured_minutes
        job.status = JobStatus.completed
        db.commit()
        logger.info(f"Job {job_id} marked as COMPLETED in database.")

        # Bersihkan direktori chunk untuk membebaskan storage disk
        if os.path.exists(job_output_dir):
            shutil.rmtree(job_output_dir)
            logger.info(f"Cleaned up chunk directory: {job_output_dir}")

        # --- 6. WEBHOOK DISPATCH (Non-blocking) ---
        if job.webhook_url:
            _dispatch_webhook(
                webhook_url=job.webhook_url,
                payload={
                    "job_id": job.id,
                    "status": job.status.value,
                    "transcript": job.transcript,
                    "structured_minutes": job.structured_minutes,
                },
            )

    except Exception as e:
        logger.error(f"Error processing job {job_id}: {e}", exc_info=True)
        db.rollback()
        if job:
            try:
                job.status = JobStatus.failed
                db.commit()
                logger.info(f"Job {job_id} marked as FAILED in database.")

                # Tetap coba kirim webhook bahkan saat gagal, jika webhook_url tersedia
                if job.webhook_url:
                    _dispatch_webhook(
                        webhook_url=job.webhook_url,
                        payload={
                            "job_id": job.id,
                            "status": JobStatus.failed.value,
                            "error": str(e),
                        },
                    )
            except Exception as update_err:
                logger.error(f"Failed to update job status to FAILED: {update_err}")
                db.rollback()
    finally:
        db.close()
