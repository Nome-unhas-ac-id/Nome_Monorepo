import logging
import litellm
from app.core.config import settings
import os

logger = logging.getLogger(__name__)

# Set API keys for litellm
os.environ["GROQ_API_KEY"] = settings.GROQ_API_KEY
os.environ["GEMINI_API_KEY"] = settings.GEMINI_API_KEY
os.environ["OPENAI_API_KEY"] = settings.OPENAI_API_KEY
os.environ["ANTHROPIC_API_KEY"] = settings.CLAUDE_API_KEY
os.environ["OPENROUTER_API_KEY"] = settings.OPENROUTER_API_KEY

class LLMFactory:
    @staticmethod
    def generate_minutes(transcript: str, model_name: str) -> str:
        logger.info(f"Generating minutes using LLM: {model_name}")
        prompt = f"""
        Please generate professional meeting minutes from the following transcript.
        Include Key Points, Action Items, and Summary.
        
        Transcript:
        {transcript}
        """
        
        kwargs = {}
        if model_name.startswith("ollama/"):
            kwargs["api_base"] = settings.OLLAMA_BASE_URL
            
        response = litellm.completion(
            model=model_name,
            messages=[{"role": "user", "content": prompt}],
            **kwargs
        )
        return response.choices[0].message.content

    @classmethod
    def generate_minutes_with_fallback(cls, transcript: str, primary_model: str, fallback_model: str) -> str:
        try:
            logger.info(f"Attempting summarization with primary model: {primary_model}")
            return cls.generate_minutes(transcript, primary_model)
        except Exception as e:
            logger.warning(f"Primary LLM ({primary_model}) failed: {e}. Falling back to {fallback_model}")
            try:
                return cls.generate_minutes(transcript, fallback_model)
            except Exception as fallback_e:
                logger.error(f"Fallback LLM ({fallback_model}) also failed: {fallback_e}")
                raise RuntimeError(f"Both primary and fallback LLM failed. Primary: {e}, Fallback: {fallback_e}")
