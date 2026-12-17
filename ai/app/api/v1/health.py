import requests
from fastapi import APIRouter
from app.core.config import settings

router = APIRouter()

@router.get("/providers")
def check_providers_health():
    status = {
        "groq_api_key": bool(settings.GROQ_API_KEY),
        "gemini_api_key": bool(settings.GEMINI_API_KEY),
        "openai_api_key": bool(settings.OPENAI_API_KEY),
        "ollama": "offline"
    }

    # Ping Ollama
    try:
        response = requests.get(settings.OLLAMA_BASE_URL, timeout=2)
        # Ollama root endpoint usually returns "Ollama is running"
        if response.status_code == 200:
            status["ollama"] = "online"
    except requests.exceptions.RequestException:
        pass

    return {"status": "ok", "providers": status}
