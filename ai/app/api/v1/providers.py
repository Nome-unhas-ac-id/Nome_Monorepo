import requests
from fastapi import APIRouter

from app.core.config import settings
from app.services.providers import describe

router = APIRouter()


def _ollama_online() -> bool:
    try:
        return requests.get(settings.OLLAMA_BASE_URL, timeout=2).status_code == 200
    except requests.exceptions.RequestException:
        return False


@router.get("")
def list_providers():
    """
    Daftar provider STT dan LLM yang bisa dipilih saat mengunggah audio,
    beserta model default masing-masing dan provider default server.

    `configured`: API key terisi (provider lokal selalu `true`).
    `available`: siap dipakai; untuk Ollama juga berarti server Ollama menjawab.
    """
    stt, llm = describe("stt"), describe("llm")
    for entry in stt["providers"] + llm["providers"]:
        entry["available"] = entry["configured"]
    for entry in llm["providers"]:
        if entry["id"] == "ollama":
            entry["available"] = _ollama_online()
    return {"stt": stt, "llm": llm}
