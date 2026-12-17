"""
Membuat tabel saat aplikasi menyala dan menambah kolom baru ke tabel lama.

`create_all` hanya membuat tabel yang belum ada; kolom yang ditambahkan
belakangan ke model harus ditambahkan sendiri ke database yang sudah berjalan.
"""
import logging

from sqlalchemy import inspect, text
from sqlalchemy.engine import Engine

from app.database.session import Base
from app.models import job_record  # noqa: F401  (mendaftarkan model ke Base)

logger = logging.getLogger(__name__)

# (tabel, kolom, definisi SQL) yang mungkin belum ada di database lama
_ADDED_COLUMNS = (
    ("job_records", "stt_model", "VARCHAR(255) NULL"),
    ("job_records", "llm_model", "VARCHAR(255) NULL"),
)


def ensure_schema(engine: Engine) -> None:
    Base.metadata.create_all(bind=engine)
    inspector = inspect(engine)
    for table, column, definition in _ADDED_COLUMNS:
        existing = {c["name"] for c in inspector.get_columns(table)}
        if column not in existing:
            logger.info(f"Menambah kolom {table}.{column}")
            with engine.begin() as conn:
                conn.execute(text(f"ALTER TABLE {table} ADD COLUMN {column} {definition}"))
