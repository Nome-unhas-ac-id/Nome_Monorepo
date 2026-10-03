from fastapi import FastAPI
from app.api.v1 import transcriptions, health
from app.database.session import engine
from app.models.job_record import Base

# Buat tabel database secara otomatis saat aplikasi menyala
Base.metadata.create_all(bind=engine)

app = FastAPI(title="API Notulen Rapat")

# Daftarkan endpoint yang dibuat di Sprint 2
app.include_router(transcriptions.router, prefix="/api/v1")
app.include_router(health.router, prefix="/api/v1/health", tags=["health"])

@app.get("/")
def root():
    return {"message": "Sistem SRS berjalan dan siap menerima audio."}