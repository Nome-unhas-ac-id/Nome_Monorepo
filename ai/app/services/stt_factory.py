import os
import logging
import threading
from abc import ABC, abstractmethod
from typing import List, Optional, Tuple

from app.core.config import settings
from app.services.providers import Selection

logger = logging.getLogger(__name__)


class BaseSTT(ABC):
    def __init__(self, model: str):
        self.model = model

    @abstractmethod
    def transcribe(self, chunk_paths: List[str]) -> str:
        pass


class GroqSTT(BaseSTT):
    def __init__(self, model: str):
        super().__init__(model)
        from groq import Groq
        self.client = Groq(api_key=settings.GROQ_API_KEY)

    def transcribe(self, chunk_paths: List[str]) -> str:
        logger.info(f"Using Groq STT ({self.model}) for {len(chunk_paths)} chunks")
        full_transcript = []
        for path in chunk_paths:
            with open(path, "rb") as file:
                transcription = self.client.audio.transcriptions.create(
                    file=(os.path.basename(path), file.read()),
                    model=self.model,
                )
                full_transcript.append(transcription.text)
        return " ".join(full_transcript)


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
    def __init__(self, model: str):
        super().__init__(model)
        self.whisper = _load_local_whisper(model)

    def transcribe(self, chunk_paths: List[str]) -> str:
        logger.info(f"Using Local Whisper STT ({self.model}) for {len(chunk_paths)} chunks")
        full_transcript = []
        for path in chunk_paths:
            segments, info = self.whisper.transcribe(path, beam_size=5)
            text = " ".join([segment.text for segment in segments])
            full_transcript.append(text)
        return " ".join(full_transcript)


class OpenAISTT(BaseSTT):
    def __init__(self, model: str):
        super().__init__(model)
        from openai import OpenAI
        self.client = OpenAI(api_key=settings.OPENAI_API_KEY)

    def transcribe(self, chunk_paths: List[str]) -> str:
        logger.info(f"Using OpenAI STT ({self.model}) for {len(chunk_paths)} chunks")
        full_transcript = []
        for path in chunk_paths:
            with open(path, "rb") as file:
                transcription = self.client.audio.transcriptions.create(
                    file=file,
                    model=self.model,
                )
                full_transcript.append(transcription.text)
        return " ".join(full_transcript)


class STTFactory:
    _providers = {
        "groq": GroqSTT,
        "local": LocalWhisperSTT,
        "openai": OpenAISTT,
    }

    @classmethod
    def get_provider(cls, selection: Selection) -> BaseSTT:
        provider_class = cls._providers.get(selection.provider.id)
        if not provider_class:
            raise ValueError(f"Unknown STT provider: {selection.provider.id}")
        return provider_class(selection.model)

    @classmethod
    def transcribe_with_fallback(
        cls, chunk_paths: List[str], primary: Selection, fallback: Optional[Selection]
    ) -> Tuple[str, Selection]:
        """Kembalikan transkrip beserta provider/model yang benar-benar dipakai."""
        try:
            logger.info(f"Attempting transcription with primary: {primary}")
            return cls.get_provider(primary).transcribe(chunk_paths), primary
        except Exception as e:
            if fallback is None or fallback == primary:
                raise RuntimeError(f"STT {primary} failed and no fallback is available: {e}") from e
            logger.warning(f"Primary STT ({primary}) failed: {e}. Falling back to {fallback}")
            try:
                return cls.get_provider(fallback).transcribe(chunk_paths), fallback
            except Exception as fallback_e:
                logger.error(f"Fallback STT ({fallback}) also failed: {fallback_e}")
                raise RuntimeError(
                    f"Both primary and fallback STT failed. Primary ({primary}): {e}, Fallback ({fallback}): {fallback_e}"
                )
