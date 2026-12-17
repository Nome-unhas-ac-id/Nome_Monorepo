"""
Daftar model yang disediakan sebuah API key, diambil langsung dari API provider.

Satu panggilan per key menghasilkan model STT dan LLM sekaligus (mis. key Groq
membuka Whisper dan model chat). Hasil disimpan di memori per (provider, hash
key) selama MODEL_CATALOG_TTL detik; kegagalan disimpan sebentar agar provider
yang mati tidak memperlambat setiap permintaan. API key tidak pernah ditulis
ke log maupun pesan galat.
"""
import hashlib
import logging
import threading
import time
from dataclasses import dataclass
from typing import Callable, Dict, Optional, Tuple

import requests

from app.core.config import settings

logger = logging.getLogger(__name__)

TIMEOUT = 10
FAILURE_TTL = 60


class CatalogError(Exception):
    """Daftar model tidak bisa diambil."""


class InvalidKeyError(CatalogError):
    """Provider menolak API key."""


class CatalogUnavailable(CatalogError):
    """Provider tidak terjangkau atau membalas galat lain; key belum tentu salah."""


@dataclass(frozen=True)
class ModelList:
    stt: Tuple[str, ...] = ()
    llm: Tuple[str, ...] = ()


def _has_any(value: str, parts) -> bool:
    return any(part in value for part in parts)


def _error_text(response: requests.Response, api_key: str) -> str:
    try:
        data = response.json()
        error = data.get("error") if isinstance(data, dict) else None
        message = error.get("message") if isinstance(error, dict) else (error or data.get("message"))
    except ValueError:
        message = None
    text = str(message or f"HTTP {response.status_code}")
    return text.replace(api_key, "***")[:200] if api_key else text[:200]


def _get(url: str, api_key: str, headers: Optional[dict] = None, params: Optional[dict] = None,
         invalid_on_400: Tuple[str, ...] = ()) -> dict:
    try:
        response = requests.get(url, headers=headers, params=params, timeout=TIMEOUT)
    except requests.exceptions.RequestException as e:
        raise CatalogUnavailable(f"tidak dapat menghubungi {url.split('/')[2]} ({type(e).__name__})") from None
    if response.status_code in (401, 403) or (
            response.status_code == 400 and _has_any(response.text, invalid_on_400)):
        raise InvalidKeyError(_error_text(response, api_key))
    if not response.ok:
        raise CatalogUnavailable(_error_text(response, api_key))
    try:
        return response.json()
    except ValueError:
        raise CatalogUnavailable("respons daftar model tidak valid") from None


def _ids(data: dict, field: str = "data") -> list:
    return [m["id"] for m in data.get(field) or [] if isinstance(m, dict) and isinstance(m.get("id"), str)]


# ----------------------------------------------------------------- per provider

_OPENAI_NOT_CHAT = ("audio", "realtime", "tts", "transcribe", "whisper", "image", "embedding",
                    "moderation", "dall-e", "davinci", "babbage", "search", "instruct", "codex", "sora")


def _openai(api_key: str) -> ModelList:
    ids = _ids(_get("https://api.openai.com/v1/models", api_key, {"Authorization": f"Bearer {api_key}"}))
    stt = [i for i in ids if ("whisper" in i or "transcribe" in i) and not _has_any(i, ("diarize", "realtime"))]
    llm = [i for i in ids if i.startswith(("gpt-", "chatgpt-", "o1", "o3", "o4")) and not _has_any(i, _OPENAI_NOT_CHAT)]
    return ModelList(tuple(stt), tuple(llm))


_GROQ_NOT_CHAT = ("whisper", "tts", "playai", "orpheus", "guard")


def _groq(api_key: str) -> ModelList:
    data = _get("https://api.groq.com/openai/v1/models", api_key, {"Authorization": f"Bearer {api_key}"})
    ids = [m["id"] for m in data.get("data") or []
           if isinstance(m, dict) and isinstance(m.get("id"), str) and m.get("active", True) is not False]
    stt = [i for i in ids if "whisper" in i]
    llm = [i for i in ids if not _has_any(i, _GROQ_NOT_CHAT)]
    return ModelList(tuple(stt), tuple(llm))


_GEMINI_NOT_CHAT = ("embedding", "tts", "image", "live", "native-audio", "robotics", "computer-use", "aqa")


def _gemini(api_key: str) -> ModelList:
    names, token = [], None
    for _ in range(5):
        params = {"pageSize": 1000, **({"pageToken": token} if token else {})}
        data = _get("https://generativelanguage.googleapis.com/v1beta/models", api_key,
                    {"x-goog-api-key": api_key}, params, invalid_on_400=("API_KEY_INVALID", "API key not valid"))
        for model in data.get("models") or []:
            name = str(model.get("name", "")).removeprefix("models/")
            if (name.startswith("gemini-") and "generateContent" in (model.get("supportedGenerationMethods") or [])
                    and not _has_any(name, _GEMINI_NOT_CHAT)):
                names.append(name)
        token = data.get("nextPageToken")
        if not token:
            break
    # Model Gemini menerima audio, jadi daftar yang sama dipakai untuk transkripsi.
    return ModelList(tuple(names), tuple(names))


def _anthropic(api_key: str) -> ModelList:
    data = _get("https://api.anthropic.com/v1/models", api_key,
                {"x-api-key": api_key, "anthropic-version": "2023-06-01"}, {"limit": 1000})
    return ModelList((), tuple(_ids(data)))


def _openrouter(api_key: str) -> ModelList:
    # /models bersifat publik, jadi key diperiksa lewat /key.
    _get("https://openrouter.ai/api/v1/key", api_key, {"Authorization": f"Bearer {api_key}"})
    data = _get("https://openrouter.ai/api/v1/models", api_key, {"Authorization": f"Bearer {api_key}"})
    stt, llm = [], []
    for model in data.get("data") or []:
        if not isinstance(model, dict) or not isinstance(model.get("id"), str):
            continue
        arch = model.get("architecture") or {}
        inputs, outputs = arch.get("input_modalities") or ["text"], arch.get("output_modalities") or ["text"]
        if "text" not in outputs:
            continue
        if "text" in inputs:
            llm.append(model["id"])
        if "audio" in inputs:
            stt.append(model["id"])
    return ModelList(tuple(stt), tuple(llm))


FETCHERS: Dict[str, Callable[[str], ModelList]] = {
    "openai": _openai, "groq": _groq, "gemini": _gemini, "anthropic": _anthropic, "openrouter": _openrouter,
}

# ------------------------------------------------------------------------ cache

_cache: Dict[Tuple[str, str], Tuple[float, object]] = {}
_cache_lock = threading.Lock()


def _cache_key(key_id: str, api_key: str) -> Tuple[str, str]:
    return key_id, hashlib.sha256(api_key.encode("utf-8")).hexdigest()


def clear_cache() -> None:
    with _cache_lock:
        _cache.clear()


def known_invalid(key_id: str, api_key: str) -> bool:
    """True bila provider baru saja menolak key ini (dari cache, tanpa panggilan jaringan)."""
    with _cache_lock:
        hit = _cache.get(_cache_key(key_id, api_key))
    return bool(hit) and hit[0] > time.monotonic() and isinstance(hit[1], InvalidKeyError)


def fetch_models(key_id: str, api_key: str, use_cache: bool = True) -> ModelList:
    """
    Model STT dan LLM yang bisa dipakai dengan `api_key`.
    Raises InvalidKeyError bila key ditolak, CatalogUnavailable bila provider tidak terjangkau.
    """
    fetcher = FETCHERS.get(key_id)
    if fetcher is None:
        raise CatalogUnavailable(f"provider {key_id} tidak punya daftar model")
    cache_key = _cache_key(key_id, api_key)
    now = time.monotonic()
    if use_cache:
        with _cache_lock:
            hit = _cache.get(cache_key)
        if hit and hit[0] > now:
            if isinstance(hit[1], CatalogError):
                raise hit[1]
            return hit[1]
    try:
        result = fetcher(api_key)
    except CatalogError as e:
        logger.info(f"Model list for {key_id} unavailable: {type(e).__name__}: {e}")
        # Key yang ditolak tidak berubah sendiri (key baru = entri cache baru); galat jaringan dicoba lagi cepat.
        ttl = max(settings.MODEL_CATALOG_TTL, FAILURE_TTL) if isinstance(e, InvalidKeyError) else FAILURE_TTL
        with _cache_lock:
            _cache[cache_key] = (now + ttl, e)
        raise
    with _cache_lock:
        _cache[cache_key] = (now + max(settings.MODEL_CATALOG_TTL, 0), result)
    return result
