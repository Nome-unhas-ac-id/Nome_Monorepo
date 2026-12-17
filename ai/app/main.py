from fastapi import FastAPI
from app.api.v1 import transcriptions, health, providers, local_models
from app.database.session import engine
from app.database.schema import ensure_schema

# Buat tabel (dan kolom baru pada tabel lama) secara otomatis saat aplikasi menyala
ensure_schema(engine)

app = FastAPI(title="API Notulen Rapat")

# Router dengan prefix RESTful standar
app.include_router(
    transcriptions.router,
    prefix="/api/v1/transcriptions",
    tags=["transcriptions"],
)
app.include_router(
    providers.router,
    prefix="/api/v1/providers",
    tags=["providers"],
)
app.include_router(
    local_models.router,
    prefix="/api/v1/local-models",
    tags=["local-models"],
)
app.include_router(
    health.router,
    prefix="/api/v1/health",
    tags=["health"],
)


@app.get("/")
def root():
    return {"message": "Sistem SRS berjalan dan siap menerima audio."}
