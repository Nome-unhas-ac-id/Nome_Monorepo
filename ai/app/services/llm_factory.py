import logging
from typing import Optional, Tuple

from app.core.config import settings
from app.services.providers import Selection

logger = logging.getLogger(__name__)


class LLMFactory:
    @staticmethod
    def generate_minutes(transcript: str, selection: Selection) -> str:
        import litellm

        logger.info(f"Generating minutes using LLM: {selection}")
        prompt = f"""
        Please generate professional meeting minutes from the following transcript.
        Include Key Points, Action Items, and Summary.

        Transcript:
        {transcript}
        """

        kwargs = {}
        if selection.provider.api_key:
            kwargs["api_key"] = selection.provider.api_key
        if selection.provider.id == "ollama":
            kwargs["api_base"] = settings.OLLAMA_BASE_URL

        response = litellm.completion(
            model=selection.litellm_model,
            messages=[{"role": "user", "content": prompt}],
            **kwargs
        )
        return response.choices[0].message.content

    @classmethod
    def generate_minutes_with_fallback(
        cls, transcript: str, primary: Selection, fallback: Optional[Selection]
    ) -> Tuple[str, Selection]:
        """Kembalikan notulen beserta provider/model yang benar-benar dipakai."""
        try:
            logger.info(f"Attempting summarization with primary: {primary}")
            return cls.generate_minutes(transcript, primary), primary
        except Exception as e:
            if fallback is None or fallback == primary:
                raise RuntimeError(f"LLM {primary} failed and no fallback is available: {e}") from e
            logger.warning(f"Primary LLM ({primary}) failed: {e}. Falling back to {fallback}")
            try:
                return cls.generate_minutes(transcript, fallback), fallback
            except Exception as fallback_e:
                logger.error(f"Fallback LLM ({fallback}) also failed: {fallback_e}")
                raise RuntimeError(
                    f"Both primary and fallback LLM failed. Primary ({primary}): {e}, Fallback ({fallback}): {fallback_e}"
                )
