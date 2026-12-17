import base64
import os
import math
import re
import logging
import threading
from abc import ABC, abstractmethod
from dataclasses import dataclass
from typing import Iterable, List, Optional, Sequence, Tuple

from app.core.config import settings
from app.services.providers import Selection

logger = logging.getLogger(__name__)

# Penanda bagian yang didengar STT dengan keyakinan rendah, dibaca oleh tahap LLM.
LOW_OPEN, LOW_CLOSE = "{?", "?}"
_LOW_SPAN = re.compile(r"\{\?(.*?)\?\}", re.DOTALL)

# Satu potongan teks (kata atau segmen) beserta keyakinannya (0-1), None = tidak tersedia.
Piece = Tuple[str, Optional[float]]


@dataclass
class TranscriptResult:
    text: str                       # teks polos (disimpan sebagai `transcript`)
    marked_text: str                # sama, dengan bagian ragu dibungkus {? ... ?}
    has_confidence: bool = False    # provider memberi skor keyakinan

    @classmethod
    def plain(cls, text: str) -> "TranscriptResult":
        return cls(text=text, marked_text=text)

    @classmethod
    def join(cls, results: Sequence["TranscriptResult"]) -> "TranscriptResult":
        results = [r for r in results if r.text]
        return cls(
            text=" ".join(r.text for r in results),
            marked_text=" ".join(r.marked_text for r in results),
            has_confidence=any(r.has_confidence for r in results),
        )


def strip_marks(text: str) -> str:
    return _LOW_SPAN.sub(lambda m: m.group(1), text)


def low_spans(text: str) -> List[str]:
    return [m.group(1).strip() for m in _LOW_SPAN.finditer(text)]


def assemble(pieces: Iterable[Piece], threshold: float) -> TranscriptResult:
    """Gabungkan kata/segmen; potongan berurutan yang keyakinannya rendah dibungkus bersama."""
    plain, marked, pending_low = [], [], []
    has_confidence = False

    def flush():
        if pending_low:
            marked.append(LOW_OPEN + " ".join(pending_low) + LOW_CLOSE)
            pending_low.clear()

    for raw, confidence in pieces:
        word = " ".join(str(raw).split())
        if not word:
            continue
        plain.append(word)
        if confidence is not None:
            has_confidence = True
        if confidence is not None and confidence < threshold:
            pending_low.append(word)
        else:
            flush()
            marked.append(word)
    flush()
    return TranscriptResult(" ".join(plain), " ".join(marked), has_confidence)


def _get(obj, name, default=None):
    if isinstance(obj, dict):
        return obj.get(name, default)
    return getattr(obj, name, default)


def _prob(logprob) -> Optional[float]:
    try:
        return math.exp(float(logprob)) if logprob is not None else None
    except (TypeError, ValueError, OverflowError):
        return None


def segment_pieces(segments) -> List[Piece]:
    """Segmen Whisper (verbose_json): keyakinan = exp(avg_logprob)."""
    return [(_get(s, "text", ""), _prob(_get(s, "avg_logprob"))) for s in segments or []]


def token_pieces(logprobs) -> List[Piece]:
    """Token berlogprob (gpt-*-transcribe) digabung menjadi kata; keyakinan kata = token terlemah."""
    pieces: List[list] = []
    for item in logprobs or []:
        token = _get(item, "token", "") or ""
        prob = _prob(_get(item, "logprob"))
        if not pieces or token[:1].isspace():
            pieces.append([token, prob])
        else:
            pieces[-1][0] += token
            if prob is not None:
                pieces[-1][1] = prob if pieces[-1][1] is None else min(pieces[-1][1], prob)
    return [(text, prob) for text, prob in pieces]


def _normalize(text: str) -> str:
    return " ".join(re.sub(r"[^\w\s]", " ", text.casefold()).split())


def is_prompt_echo(text: str, prompt: str) -> bool:
    """Whisper kadang mengulang prompt saat audio hening; deteksi teks yang hanya salinan prompt."""
    norm_text, norm_prompt = _normalize(text), _normalize(prompt)
    return len(norm_text) >= 15 and bool(norm_prompt) and norm_text in norm_prompt


class BaseSTT(ABC):
    def __init__(self, model: str, api_key: Optional[str] = None):
        self.model = model
        self.api_key = api_key

    def transcribe(self, chunk_paths: List[str], prompt: str = "", language: str = "") -> TranscriptResult:
        logger.info(f"Using {type(self).__name__} ({self.model}) for {len(chunk_paths)} chunks"
                    f" [language={language or 'auto'}, prompt={len(prompt)} chars]")
        results = []
        for path in chunk_paths:
            result = self.transcribe_chunk(path, prompt, language)
            if prompt and is_prompt_echo(result.text, prompt):
                logger.warning(f"Dropping chunk {os.path.basename(path)}: STT output repeats the prompt")
                continue
            results.append(result)
        return TranscriptResult.join(results)

    @abstractmethod
    def transcribe_chunk(self, path: str, prompt: str, language: str) -> TranscriptResult:
        pass


def _whisper_api_kwargs(model: str, prompt: str, language: str) -> dict:
    kwargs = {"model": model}
    if prompt:
        kwargs["prompt"] = prompt
    if language:
        kwargs["language"] = language
    return kwargs


class GroqSTT(BaseSTT):
    def __init__(self, model: str, api_key: Optional[str] = None):
        super().__init__(model, api_key or settings.GROQ_API_KEY)
        from groq import Groq
        self.client = Groq(api_key=self.api_key)

    def transcribe_chunk(self, path: str, prompt: str, language: str) -> TranscriptResult:
        with open(path, "rb") as file:
            transcription = self.client.audio.transcriptions.create(
                file=(os.path.basename(path), file.read()),
                response_format="verbose_json",
                **_whisper_api_kwargs(self.model, prompt, language),
            )
        segments = _get(transcription, "segments")
        if segments:
            return assemble(segment_pieces(segments), settings.STT_LOW_CONFIDENCE)
        return TranscriptResult.plain(_get(transcription, "text", "") or "")


# Model faster-whisper mahal dimuat (ratusan MB sampai GB), jadi disimpan per nama model.
_local_models: dict = {}
_local_models_lock = threading.Lock()


def _load_local_whisper(model: str):
    with _local_models_lock:
        if model not in _local_models:
            from faster_whisper import WhisperModel
            logger.info(f"Loading faster-whisper model '{model}' (cpu, int8)")
            _local_models[model] = WhisperModel(model, device="cpu", compute_type="int8")
        return _local_models[model]


class LocalWhisperSTT(BaseSTT):
    def __init__(self, model: str, api_key: Optional[str] = None):
        super().__init__(model)
        self.whisper = _load_local_whisper(model)

    def transcribe_chunk(self, path: str, prompt: str, language: str) -> TranscriptResult:
        segments, _info = self.whisper.transcribe(
            path,
            beam_size=5,
            initial_prompt=prompt or None,
            language=language or None,
            word_timestamps=True,
        )
        pieces: List[Piece] = []
        for segment in segments:
            words = getattr(segment, "words", None)
            if words:
                pieces.extend((w.word, w.probability) for w in words)
            else:
                pieces.append((segment.text, _prob(getattr(segment, "avg_logprob", None))))
        return assemble(pieces, settings.STT_LOW_CONFIDENCE)


class OpenAISTT(BaseSTT):
    def __init__(self, model: str, api_key: Optional[str] = None):
        super().__init__(model, api_key or settings.OPENAI_API_KEY)
        from openai import OpenAI
        self.client = OpenAI(api_key=self.api_key)

    def _create(self, path: str, **kwargs):
        with open(path, "rb") as file:
            return self.client.audio.transcriptions.create(file=file, **kwargs)

    def transcribe_chunk(self, path: str, prompt: str, language: str) -> TranscriptResult:
        kwargs = _whisper_api_kwargs(self.model, prompt, language)
        threshold = settings.STT_LOW_CONFIDENCE

        if self.model.startswith("whisper"):
            # whisper-1: skor per segmen lewat verbose_json.
            transcription = self._create(path, response_format="verbose_json", **kwargs)
            segments = _get(transcription, "segments")
            if segments:
                return assemble(segment_pieces(segments), threshold)
            return TranscriptResult.plain(_get(transcription, "text", "") or "")

        # gpt-*-transcribe: skor per token lewat logprobs; tidak semua model mendukungnya.
        from openai import BadRequestError
        try:
            transcription = self._create(path, response_format="json", include=["logprobs"], **kwargs)
        except BadRequestError as e:
            logger.info(f"OpenAI STT {self.model} rejected logprobs ({e}); retrying without confidence")
            transcription = self._create(path, **kwargs)
        logprobs = _get(transcription, "logprobs")
        if logprobs:
            return assemble(token_pieces(logprobs), threshold)
        return TranscriptResult.plain(_get(transcription, "text", "") or "")


def transcription_instruction(prompt: str, language: str) -> str:
    """Perintah transkripsi untuk model multimodal (Gemini, OpenRouter) yang tidak punya API Whisper."""
    target = "bahasa Indonesia (termasuk dialek Makassar/Sulawesi Selatan)" if language == "id" else (
        f'bahasa berkode "{language}"' if language else "bahasa aslinya")
    lines = [
        f"Transkripsikan audio rapat ini kata demi kata dalam {target}.",
        "Tulis hanya transkripnya: tanpa judul, komentar, ringkasan, terjemahan, atau penanda waktu.",
        "Bagian yang tidak terdengar jelas ditulis [tidak jelas]; jangan menebak.",
        "Bila audio hening atau tidak berisi ucapan, balas dengan teks kosong.",
    ]
    if prompt:
        lines.append(f"Ejaan nama dan istilah yang mungkin muncul (jangan ditulis bila tidak diucapkan): {prompt}")
    return "\n".join(lines)


def _audio_base64(path: str) -> str:
    with open(path, "rb") as file:
        return base64.b64encode(file.read()).decode("ascii")


def _raise_for_status(response: "requests.Response", provider: str, api_key: Optional[str]) -> None:
    if response.ok:
        return
    try:
        error = response.json().get("error")
        message = error.get("message") if isinstance(error, dict) else error
    except (ValueError, AttributeError):
        message = None
    message = str(message or response.text[:200] or f"HTTP {response.status_code}")
    if api_key:
        message = message.replace(api_key, "***")
    raise RuntimeError(f"{provider} STT HTTP {response.status_code}: {message[:300]}")


# Potongan audio 10 menit bisa butuh beberapa menit diproses model multimodal.
_MULTIMODAL_TIMEOUT = (15, 600)


class GeminiSTT(BaseSTT):
    """Transkripsi lewat Gemini generateContent dengan audio inline (potongan audio < 20 MB)."""

    URL = "https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent"

    def __init__(self, model: str, api_key: Optional[str] = None):
        super().__init__(model, api_key or settings.GEMINI_API_KEY)

    def transcribe_chunk(self, path: str, prompt: str, language: str) -> TranscriptResult:
        import requests
        body = {
            "contents": [{"role": "user", "parts": [
                {"text": transcription_instruction(prompt, language)},
                {"inline_data": {"mime_type": "audio/mp3", "data": _audio_base64(path)}},
            ]}],
            "generationConfig": {"temperature": 0},
        }
        response = requests.post(self.URL.format(model=self.model), json=body,
                                 headers={"x-goog-api-key": self.api_key or ""}, timeout=_MULTIMODAL_TIMEOUT)
        _raise_for_status(response, "Gemini", self.api_key)
        candidates = response.json().get("candidates") or []
        parts = (candidates[0].get("content") or {}).get("parts") or [] if candidates else []
        return TranscriptResult.plain("".join(p.get("text", "") for p in parts if isinstance(p, dict)).strip())


class OpenRouterSTT(BaseSTT):
    """Transkripsi lewat model OpenRouter yang menerima audio (input_audio)."""

    URL = "https://openrouter.ai/api/v1/chat/completions"

    def __init__(self, model: str, api_key: Optional[str] = None):
        super().__init__(model, api_key or settings.OPENROUTER_API_KEY)

    def transcribe_chunk(self, path: str, prompt: str, language: str) -> TranscriptResult:
        import requests
        body = {
            "model": self.model,
            "temperature": 0,
            "messages": [{"role": "user", "content": [
                {"type": "text", "text": transcription_instruction(prompt, language)},
                {"type": "input_audio", "input_audio": {"data": _audio_base64(path), "format": "mp3"}},
            ]}],
        }
        response = requests.post(self.URL, json=body, headers={"Authorization": f"Bearer {self.api_key or ''}"},
                                 timeout=_MULTIMODAL_TIMEOUT)
        _raise_for_status(response, "OpenRouter", self.api_key)
        choices = response.json().get("choices") or []
        content = (choices[0].get("message") or {}).get("content") if choices else ""
        if isinstance(content, list):  # beberapa model membalas daftar bagian
            content = "".join(p.get("text", "") for p in content if isinstance(p, dict))
        return TranscriptResult.plain((content or "").strip())


class STTFactory:
    _providers = {
        "groq": GroqSTT,
        "local": LocalWhisperSTT,
        "openai": OpenAISTT,
        "gemini": GeminiSTT,
        "openrouter": OpenRouterSTT,
    }

    @classmethod
    def get_provider(cls, selection: Selection) -> BaseSTT:
        provider_class = cls._providers.get(selection.provider.id)
        if not provider_class:
            raise ValueError(f"Unknown STT provider: {selection.provider.id}")
        # Key pengguna (bila ada) didahulukan; setiap kelas memakai key server bila kosong.
        if selection.api_key:
            return provider_class(selection.model, api_key=selection.api_key)
        return provider_class(selection.model)

    @classmethod
    def _run(cls, selection: Selection, chunk_paths, prompt, language) -> TranscriptResult:
        result = cls.get_provider(selection).transcribe(chunk_paths, prompt=prompt, language=language)
        if isinstance(result, str):  # provider lama/uji yang hanya mengembalikan teks
            result = TranscriptResult.plain(result)
        return result

    @classmethod
    def transcribe_with_fallback(
        cls, chunk_paths: List[str], primary: Selection, fallback: Optional[Selection],
        prompt: str = "", language: str = "",
    ) -> Tuple[TranscriptResult, Selection]:
        """Kembalikan hasil transkripsi beserta provider/model yang benar-benar dipakai."""
        try:
            logger.info(f"Attempting transcription with primary: {primary}")
            return cls._run(primary, chunk_paths, prompt, language), primary
        except Exception as e:
            if fallback is None or fallback == primary:
                raise RuntimeError(f"STT {primary} failed and no fallback is available: {e}") from e
            logger.warning(f"Primary STT ({primary}) failed: {e}. Falling back to {fallback}")
            try:
                return cls._run(fallback, chunk_paths, prompt, language), fallback
            except Exception as fallback_e:
                logger.error(f"Fallback STT ({fallback}) also failed: {fallback_e}")
                raise RuntimeError(
                    f"Both primary and fallback STT failed. Primary ({primary}): {e}, Fallback ({fallback}): {fallback_e}"
                )
