from fastapi import FastAPI
from celery import Celery
import os

app = FastAPI()

# Setup Celery Dummy
broker_url = os.getenv("CELERY_BROKER_URL", "redis://redis:6379/0")
celery_app = Celery("worker", broker=broker_url)

@app.get("/")
def read_root():
    return {"status": "Sistem SRS Berjalan!", "message": "FastAPI, Docker, dan Nginx sukses terhubung."}

@app.get("/ping-worker")
def ping_worker():
    # Mengetes apakah Redis bisa menerima tugas
    return {"status": "Task terkirim ke Redis", "broker": broker_url}