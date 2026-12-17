"""
Model lokal: faster-whisper untuk STT (disimpan di cache Hugging Face) dan
Ollama untuk LLM.

Modul ini mendeteksi model yang sudah terpasang dan mengunduh model dari daftar
yang diizinkan (LOCAL_STT_DOWNLOADS, OLLAMA_DOWNLOADS) di thread latar belakang.
Model terpasang selalu dibaca dari cache/Ollama, jadi tetap benar setelah
restart; hanya status unduhan yang sedang berjalan disimpan di memori proses
API (uvicorn berjalan satu proses).

Cache Hugging Face harus dibagi antara container API dan worker (lihat volume
whisper_models di docker-compose) agar model yang diunduh lewat API dipakai worker.
"""
import json
import logging
import re
import threading
from typing import Dict, List, Literal, Optional, Tuple

import requests

from app.core.config import settings

logger = logging.getLogger(__name__)

Kind = Literal["stt", "llm"]

# Model faster-whisper yang boleh dipilih klien. Dibatasi agar klien tidak bisa
# membuat server mengunduh repositori sembarang dari Hugging Face. Nama kanonis
# lebih dulu (large-v3 sebelum alias large) agar daftar terpasang tidak dobel.
LOCAL_WHISPER_MODELS = (
    "tiny", "tiny.en", "base", "base.en", "small", "small.en",
    "medium", "medium.en", "large-v1", "large-v2", "large-v3", "large",
    "large-v3-turbo", "turbo", "distil-small.en", "distil-medium.en",
    "distil-large-v2", "distil-large-v3",
)

# Perkiraan ukuran unduhan (MB), hanya untuk ditampilkan.
SIZES_MB = {
    "tiny": 75, "base": 145, "small": 485, "medium": 1530,
    "large-v3-turbo": 1620, "turbo": 1620, "large-v3": 3100, "large-v2": 3100, "large": 3100,
    "qwen3:1.7b": 1400, "qwen3:4b": 2500, "qwen3:8b": 5200, "gemma3:4b": 3300, "llama3.2:3b": 2000,
}

_OLLAMA_NAME = re.compile(r"^[a-z0-9][a-z0-9._-]{0,99}(:[A-Za-z0-9._-]{1,60})?$")


class LocalModelError(ValueError):
    """Model tidak boleh diunduh atau server model lokal tidak siap."""


def _csv(value: str) -> List[str]:
    return [item.strip() for item in (value or "").split(",") if item.strip()]


def downloadable(kind: Kind) -> Tuple[str, ...]:
    """Model yang boleh diunduh lewat UI; model default server selalu termasuk."""
    if kind == "stt":
        names = [*_csv(settings.LOCAL_STT_DOWNLOADS), settings.STT_LOCAL_MODEL]
        names = [n for n in names if n in LOCAL_WHISPER_MODELS]
    else:
        names = [*_csv(settings.OLLAMA_DOWNLOADS), settings.LLM_OLLAMA_MODEL]
        names = [n for n in names if _OLLAMA_NAME.match(n)]
    return tuple(dict.fromkeys(names))


# ----------------------------------------------------------------- faster-whisper

def _whisper_repo(name: str) -> Optional[str]:
    try:
        from faster_whisper.utils import _MODELS
    except Exception:  # faster-whisper tidak terpasang
        return None
    return _MODELS.get(name)


def whisper_installed(name: str) -> bool:
    repo = _whisper_repo(name)
    if not repo:
        return False
    try:
        from huggingface_hub import try_to_load_from_cache
        return isinstance(try_to_load_from_cache(repo, "model.bin"), str)
    except Exception:
        return False


def installed_whisper() -> List[str]:
    """Model faster-whisper di cache; alias yang menunjuk repositori sama hanya sekali."""
    seen, names = set(), []
    for name in LOCAL_WHISPER_MODELS:
        repo = _whisper_repo(name)
        if repo and repo not in seen and whisper_installed(name):
            seen.add(repo)
            names.append(name)
    return names


# ------------------------------------------------------------------------ Ollama

def ollama_models() -> Optional[List[str]]:
    """Model yang terpasang di Ollama, atau None bila Ollama tidak menjawab."""
    try:
        response = requests.get(settings.OLLAMA_BASE_URL.rstrip("/") + "/api/tags", timeout=2)
        response.raise_for_status()
        return [m["name"] for m in response.json().get("models", []) if m.get("name")]
    except (requests.exceptions.RequestException, ValueError, TypeError, KeyError):
        return None


def _ollama_name(name: str) -> str:
    return name if ":" in name else name + ":latest"


# ---------------------------------------------------------------------- bersama

def installed(kind: Kind) -> List[str]:
    """Model lokal yang siap dipakai (kosong bila Ollama mati)."""
    if kind == "stt":
        return installed_whisper()
    return ollama_models() or []


def has_model(kind: Kind, names: List[str], model: str) -> bool:
    """Apakah `model` ada di daftar terpasang (`qwen3` sama dengan `qwen3:latest`)."""
    if kind == "llm":
        return _ollama_name(model) in {_ollama_name(n) for n in names}
    if model in names:
        return True
    repo = _whisper_repo(model)
    return bool(repo) and any(_whisper_repo(n) == repo for n in names)


# ----------------------------------------------------------------------- unduhan

_lock = threading.Lock()
_downloads: Dict[Tuple[str, str], dict] = {}


def _set(key, **state) -> None:
    with _lock:
        _downloads[key] = {"status": "downloading", "progress": None, "error": None, **state}


def _download_whisper(model: str) -> None:
    from faster_whisper import download_model
    download_model(model)


def _pull_ollama(model: str, key) -> None:
    url = settings.OLLAMA_BASE_URL.rstrip("/") + "/api/pull"
    with requests.post(url, json={"model": model, "stream": True}, stream=True, timeout=(5, 900)) as response:
        response.raise_for_status()
        for line in response.iter_lines():
            if not line:
                continue
            data = json.loads(line)
            if data.get("error"):
                raise RuntimeError(data["error"])
            total, completed = data.get("total"), data.get("completed")
            if total and completed is not None:
                _set(key, progress=round(min(completed / total, 1.0), 3))


def _run(kind: Kind, model: str) -> None:
    key = (kind, model)
    try:
        logger.info(f"Downloading local {kind} model '{model}'")
        if kind == "stt":
            _download_whisper(model)
        else:
            _pull_ollama(model, key)
        with _lock:
            _downloads.pop(key, None)
        logger.info(f"Local {kind} model '{model}' downloaded")
    except Exception as e:
        logger.warning(f"Download of local {kind} model '{model}' failed: {e}")
        _set(key, status="failed", error=str(e)[:300] or type(e).__name__)


def start_download(kind: Kind, model: str) -> dict:
    """Mulai unduh di latar belakang dan kembalikan statusnya."""
    if kind not in ("stt", "llm"):
        raise LocalModelError("Jenis model harus stt atau llm.")
    if model not in downloadable(kind):
        raise LocalModelError(f"Model '{model}' tidak ada di daftar model lokal yang boleh diunduh.")
    if kind == "llm":
        names = ollama_models()
        if names is None:
            raise LocalModelError("Ollama belum berjalan di server, jadi model LLM lokal belum bisa diunduh.")
    else:
        names = installed_whisper()
    if has_model(kind, names, model):
        return {"status": "installed", "progress": 1.0, "error": None}

    key = (kind, model)
    with _lock:
        current = _downloads.get(key)
        if current and current["status"] == "downloading":
            return dict(current)
        _downloads[key] = {"status": "downloading", "progress": None, "error": None}
    threading.Thread(target=_run, args=(kind, model), daemon=True, name=f"download-{kind}-{model}").start()
    return {"status": "downloading", "progress": None, "error": None}


def status() -> dict:
    """Model lokal yang bisa diunduh dan yang terpasang, beserta status unduhan."""
    ollama = ollama_models()
    result = {}
    for kind, names, online in (("stt", installed_whisper(), True), ("llm", ollama or [], ollama is not None)):
        with _lock:
            running = {model: dict(state) for (k, model), state in _downloads.items() if k == kind}
        models = []
        for name in dict.fromkeys([*downloadable(kind), *names]):
            is_installed = has_model(kind, names, name)
            state = running.get(name) if not is_installed else None
            models.append({
                "id": name,
                "size_mb": SIZES_MB.get(name),
                "installed": is_installed,
                "downloadable": name in downloadable(kind),
                "status": "installed" if is_installed else (state["status"] if state else "not_installed"),
                "progress": state["progress"] if state else None,
                "error": state["error"] if state else None,
            })
        result[kind] = {"online": online, "models": models}
    return result
