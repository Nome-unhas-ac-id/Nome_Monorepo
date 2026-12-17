from typing import Dict, Literal, Optional

from fastapi import APIRouter, HTTPException
from pydantic import BaseModel, Field

from app.services import model_catalog
from app.services.providers import KEY_PROVIDERS, ProviderSelectionError, catalog, clean_keys

router = APIRouter()


class CatalogRequest(BaseModel):
    api_keys: Optional[Dict[str, Optional[str]]] = Field(
        default=None, description="API key pengguna per provider; kosong = hanya key server.")


class VerifyKeyRequest(BaseModel):
    provider: Literal["gemini", "openai", "anthropic", "groq", "openrouter"]
    api_key: str = Field(..., min_length=1, max_length=500)


@router.get("")
def list_providers():
    """
    Provider STT dan LLM yang bisa dipilih saat mengunggah audio dengan API key
    server (.env), beserta model default masing-masing dan provider default.

    `configured`: punya API key (provider lokal selalu `true`).
    `available`: siap dipakai: key diterima provider, atau model lokal sudah terpasang.
    `models`: model yang disediakan key (`models_source: live`), saran bawaan
    bila daftar provider tidak bisa diambil (`suggested`), atau model lokal
    yang terpasang (`installed`).
    """
    return catalog()


@router.post("/catalog")
def provider_catalog(body: CatalogRequest):
    """Seperti GET /providers, tetapi memakai API key pengguna (didahulukan dari key server)."""
    try:
        keys = clean_keys(body.api_keys)
    except ProviderSelectionError as e:
        raise HTTPException(status_code=422, detail=str(e))
    return catalog(keys)


@router.post("/verify-key")
def verify_key(body: VerifyKeyRequest):
    """
    Periksa API key ke provider-nya. `valid`: true (diterima), false (ditolak),
    atau null bila provider tidak terjangkau sehingga key belum bisa diperiksa.
    """
    try:
        key = clean_keys({body.provider: body.api_key})[body.provider]
    except (ProviderSelectionError, KeyError):
        raise HTTPException(status_code=422, detail=f"API key {KEY_PROVIDERS[body.provider][0]} tidak valid.")
    label = KEY_PROVIDERS[body.provider][0]
    try:
        models = model_catalog.fetch_models(body.provider, key, use_cache=False)
    except model_catalog.InvalidKeyError as e:
        return {"valid": False, "message": f"API key ditolak {label}: {e}", "stt_models": None, "llm_models": None}
    except model_catalog.CatalogError as e:
        return {"valid": None, "message": f"{label} belum bisa dihubungi untuk memeriksa key: {e}",
                "stt_models": None, "llm_models": None}
    return {"valid": True, "message": f"API key {label} diterima.",
            "stt_models": len(models.stt), "llm_models": len(models.llm)}
