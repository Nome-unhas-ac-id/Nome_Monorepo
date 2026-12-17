import logging
from dataclasses import dataclass
from functools import partial
from typing import List, Optional, Sequence, Tuple

from app.core.config import settings
from app.services import lexicon
from app.services.providers import Selection
from app.services.stt_factory import TranscriptResult
from app.services.transcript_cleaner import UNCLEAR, TranscriptCleaner

logger = logging.getLogger(__name__)

MINUTES_SYSTEM_PROMPT = f"""Anda menyusun notulen rapat profesional dalam bahasa Indonesia baku, berformat Markdown, dengan bagian:
## Ringkasan
## Poin Penting
## Tindak Lanjut (siapa, apa, tenggat bila disebut)

Aturan:
- Hanya gunakan informasi dari transkrip. Jangan menebak atau menambah fakta.
- Tulis nama orang, tempat, organisasi, dan istilah persis seperti di daftar entitas.
- Entitas yang ditandai ragu ditulis apa adanya diikuti "(?)".
- Pertahankan {UNCLEAR} untuk bagian yang tidak terbaca; jangan menebak isinya."""


@dataclass
class LLMResult:
    minutes: str
    clean_transcript: Optional[str] = None
    entities: Optional[List[dict]] = None


def _entities_block(entities: Optional[Sequence[dict]]) -> str:
    if not entities:
        return ""
    lines = ["Daftar entitas (ejaan resmi):"]
    lines += [f"- {e['text']} ({e['type']}{', ragu' if e.get('uncertain') else ''})" for e in entities]
    return "\n".join(lines) + "\n\n"


class LLMFactory:
    @staticmethod
    def complete(selection: Selection, messages: list, json_mode: bool = False) -> str:
        import litellm

        kwargs = {}
        api_key = selection.api_key or selection.provider.api_key  # key pengguna, lalu key server
        if api_key:
            kwargs["api_key"] = api_key
        if selection.provider.id == "ollama":
            kwargs["api_base"] = settings.OLLAMA_BASE_URL
            kwargs["num_ctx"] = settings.OLLAMA_NUM_CTX
        if json_mode:
            kwargs["response_format"] = {"type": "json_object"}

        response = litellm.completion(
            model=selection.litellm_model,
            messages=messages,
            drop_params=True,  # provider yang tidak mendukung response_format/num_ctx tidak error
            **kwargs
        )
        return response.choices[0].message.content or ""

    @classmethod
    def generate_minutes(cls, transcript: str, selection: Selection,
                         entities: Optional[Sequence[dict]] = None) -> str:
        logger.info(f"Generating minutes using LLM: {selection}")
        messages = [
            {"role": "system", "content": MINUTES_SYSTEM_PROMPT},
            {"role": "user", "content": f"{_entities_block(entities)}Transkrip:\n{transcript}"},
        ]
        return cls.complete(selection, messages)

    @classmethod
    def process(cls, stt: TranscriptResult, selection: Selection,
                glossary: Sequence[str] = ()) -> LLMResult:
        """Rapikan transkrip + ekstrak entitas (bila TRANSCRIPT_CLEANUP), lalu buat notulen."""
        if not settings.TRANSCRIPT_CLEANUP or not stt.text.strip():
            return LLMResult(minutes=cls.generate_minutes(stt.text, selection))

        cleaner = TranscriptCleaner(
            complete=partial(cls.complete, selection),
            reference=lexicon.llm_reference(glossary),
            chunk_chars=settings.CLEANUP_CHUNK_CHARS,
        )
        logger.info(f"Cleaning transcript using LLM: {selection}")
        cleaned = cleaner.clean(stt.marked_text)
        if cleaned.degraded_chunks:
            logger.warning(f"{cleaned.degraded_chunks} transcript chunk(s) kept raw: LLM returned invalid JSON")
        minutes = cls.generate_minutes(cleaned.text, selection, cleaned.entities)
        return LLMResult(minutes=minutes, clean_transcript=cleaned.text, entities=cleaned.entities)

    @classmethod
    def process_with_fallback(
        cls, stt: TranscriptResult, primary: Selection, fallback: Optional[Selection],
        glossary: Sequence[str] = (),
    ) -> Tuple[LLMResult, Selection]:
        """Kembalikan hasil LLM beserta provider/model yang benar-benar dipakai."""
        try:
            logger.info(f"Attempting LLM stage with primary: {primary}")
            return cls.process(stt, primary, glossary), primary
        except Exception as e:
            if fallback is None or fallback == primary:
                raise RuntimeError(f"LLM {primary} failed and no fallback is available: {e}") from e
            logger.warning(f"Primary LLM ({primary}) failed: {e}. Falling back to {fallback}")
            try:
                return cls.process(stt, fallback, glossary), fallback
            except Exception as fallback_e:
                logger.error(f"Fallback LLM ({fallback}) also failed: {fallback_e}")
                raise RuntimeError(
                    f"Both primary and fallback LLM failed. Primary ({primary}): {e}, Fallback ({fallback}): {fallback_e}"
                )
