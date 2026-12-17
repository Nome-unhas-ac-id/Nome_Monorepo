from typing import Literal

from fastapi import APIRouter, HTTPException, status
from pydantic import BaseModel, Field

from app.services import local_models

router = APIRouter()


class DownloadRequest(BaseModel):
    kind: Literal["stt", "llm"]
    model: str = Field(..., min_length=1, max_length=100)


@router.get("")
def list_local_models():
    """
    Model lokal yang boleh diunduh dan yang sudah terpasang: faster-whisper
    (`stt`) dan Ollama (`llm`). `status`: installed | downloading | failed |
    not_installed; `progress` 0-1 bila diketahui. `llm.online` false bila
    Ollama tidak berjalan.
    """
    return local_models.status()


@router.post("", status_code=status.HTTP_202_ACCEPTED)
def download_local_model(body: DownloadRequest):
    """Unduh model lokal dari daftar yang diizinkan di latar belakang."""
    try:
        state = local_models.start_download(body.kind, body.model.strip())
    except local_models.LocalModelError as e:
        raise HTTPException(status_code=422, detail=str(e))
    return {"kind": body.kind, "model": body.model.strip(), **state}
