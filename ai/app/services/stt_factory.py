import os
import logging
from abc import ABC, abstractmethod
from typing import List
from groq import Groq
from openai import OpenAI
from faster_whisper import WhisperModel
from app.core.config import settings

logger = logging.getLogger(__name__)

class BaseSTT(ABC):
    @abstractmethod
    def transcribe(self, chunk_paths: List[str]) -> str:
        pass

class GroqSTT(BaseSTT):
    def __init__(self):
        self.client = Groq(api_key=settings.GROQ_API_KEY)
        self.model = "whisper-large-v3"
        
    def transcribe(self, chunk_paths: List[str]) -> str:
        logger.info(f"Using Groq STT for {len(chunk_paths)} chunks")
        full_transcript = []
        for path in chunk_paths:
            with open(path, "rb") as file:
                transcription = self.client.audio.transcriptions.create(
                    file=(os.path.basename(path), file.read()),
                    model=self.model,
                )
                full_transcript.append(transcription.text)
        return " ".join(full_transcript)

class LocalWhisperSTT(BaseSTT):
    def __init__(self):
        # Defaulting to cpu for wider compatibility, can be configurable
        self.model = WhisperModel(settings.DEFAULT_LOCAL_STT_MODEL, device="cpu", compute_type="int8")
        
    def transcribe(self, chunk_paths: List[str]) -> str:
        logger.info(f"Using Local Whisper STT for {len(chunk_paths)} chunks")
        full_transcript = []
        for path in chunk_paths:
            segments, info = self.model.transcribe(path, beam_size=5)
            text = " ".join([segment.text for segment in segments])
            full_transcript.append(text)
        return " ".join(full_transcript)

class OpenAIWhisperSTT(BaseSTT):
    def __init__(self):
        self.client = OpenAI(api_key=settings.OPENAI_API_KEY)
        self.model = "whisper-1"

    def transcribe(self, chunk_paths: List[str]) -> str:
        logger.info(f"Using OpenAI Whisper STT for {len(chunk_paths)} chunks")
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
        "groq-whisper": GroqSTT,
        "local-whisper": LocalWhisperSTT,
        "openai-whisper": OpenAIWhisperSTT,
    }

    @classmethod
    def get_provider(cls, name: str) -> BaseSTT:
        provider_class = cls._providers.get(name)
        if not provider_class:
            raise ValueError(f"Unknown STT provider: {name}")
        return provider_class()

    @classmethod
    def transcribe_with_fallback(cls, chunk_paths: List[str], primary: str, fallback: str) -> str:
        try:
            logger.info(f"Attempting transcription with primary provider: {primary}")
            provider = cls.get_provider(primary)
            return provider.transcribe(chunk_paths)
        except Exception as e:
            logger.warning(f"Primary STT ({primary}) failed: {e}. Falling back to {fallback}")
            try:
                fallback_provider = cls.get_provider(fallback)
                return fallback_provider.transcribe(chunk_paths)
            except Exception as fallback_e:
                logger.error(f"Fallback STT ({fallback}) also failed: {fallback_e}")
                raise RuntimeError(f"Both primary and fallback STT failed. Primary: {e}, Fallback: {fallback_e}")
