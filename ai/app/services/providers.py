"""
Daftar provider STT dan LLM beserta model default masing-masing.

Setiap provider punya model default (bisa diganti lewat .env, mis.
STT_GROQ_MODEL atau LLM_GEMINI_MODEL). Klien boleh memilih provider dan/atau
model sendiri per job; yang tidak dipilih memakai PRIMARY_STT/PRIMARY_LLM
dan model default provider tersebut.

Modul ini sengaja tidak mengimpor SDK provider agar ringan dan mudah diuji.
"""
import re
from dataclasses import dataclass
from typing import Literal, Optional

from app.core.config import settings

Kind = Literal["stt", "llm"]

# Nama model: huruf, angka dan . _ : / @ + - (mis. "openai/gpt-oss-120b", "qwen3:4b").
_MODEL_PATTERN = re.compile(r"^[A-Za-z0-9][A-Za-z0-9._:/@+-]{0,199}$")

# Model faster-whisper yang boleh dipilih klien. Dibatasi agar klien tidak bisa
# membuat server mengunduh repositori sembarang dari Hugging Face.
LOCAL_WHISPER_MODELS = (
    "tiny", "tiny.en", "base", "base.en", "small", "small.en",
    "medium", "medium.en", "large-v1", "large-v2", "large-v3", "large",
    "large-v3-turbo", "turbo", "distil-small.en", "distil-medium.en",
    "distil-large-v2", "distil-large-v3",
)


class ProviderSelectionError(ValueError):
    """Pilihan provider/model tidak dikenal, tidak valid, atau belum dikonfigurasi."""


@dataclass(frozen=True)
class Provider:
    id: str
    kind: Kind
    label: str
    model_setting: str                      # atribut settings berisi model default
    key_setting: Optional[str] = None       # atribut API key; None = berjalan lokal
    litellm_prefix: str = ""                # khusus LLM
    aliases: tuple[str, ...] = ()
    suggested_models: tuple[str, ...] = ()
    restrict_to_suggested: bool = False     # True = hanya model di daftar (dan default)

    @property
    def local(self) -> bool:
        return self.key_setting is None

    @property
    def default_model(self) -> str:
        return getattr(settings, self.model_setting)

    @property
    def api_key(self) -> Optional[str]:
        return getattr(settings, self.key_setting) or None if self.key_setting else None

    def is_configured(self) -> bool:
        """Provider cloud dianggap siap bila API key-nya terisi; provider lokal selalu."""
        return self.local or bool(self.api_key)

    def models(self) -> list[str]:
        """Model default lebih dulu, lalu saran lain tanpa duplikat."""
        return list(dict.fromkeys((self.default_model, *self.suggested_models)))


@dataclass(frozen=True)
class Selection:
    provider: Provider
    model: str

    @property
    def litellm_model(self) -> str:
        return self.provider.litellm_prefix + self.model

    def as_dict(self) -> dict:
        return {"provider": self.provider.id, "model": self.model}

    def __str__(self) -> str:
        return f"{self.provider.id}/{self.model}"


STT_PROVIDERS: tuple[Provider, ...] = (
    Provider(
        "groq", "stt", "Groq Whisper", "STT_GROQ_MODEL", "GROQ_API_KEY",
        aliases=("groq-whisper",),
        suggested_models=("whisper-large-v3-turbo", "whisper-large-v3"),
    ),
    Provider(
        "openai", "stt", "OpenAI", "STT_OPENAI_MODEL", "OPENAI_API_KEY",
        aliases=("openai-whisper",),
        suggested_models=("gpt-transcribe", "gpt-4o-mini-transcribe", "gpt-4o-transcribe", "whisper-1"),
    ),
    Provider(
        "local", "stt", "Whisper lokal (faster-whisper)", "STT_LOCAL_MODEL",
        aliases=("local-whisper", "faster-whisper"),
        suggested_models=LOCAL_WHISPER_MODELS,
        restrict_to_suggested=True,
    ),
)

LLM_PROVIDERS: tuple[Provider, ...] = (
    Provider(
        "gemini", "llm", "Google Gemini", "LLM_GEMINI_MODEL", "GEMINI_API_KEY",
        litellm_prefix="gemini/", aliases=("google",),
        suggested_models=("gemini-3.8-flash", "gemini-3.6-flash"),
    ),
    Provider(
        "openai", "llm", "OpenAI", "LLM_OPENAI_MODEL", "OPENAI_API_KEY",
        litellm_prefix="openai/",
        suggested_models=("gpt-5.4-mini", "gpt-5.6-luna", "gpt-5.6-terra"),
    ),
    Provider(
        "groq", "llm", "Groq", "LLM_GROQ_MODEL", "GROQ_API_KEY",
        litellm_prefix="groq/",
        suggested_models=("openai/gpt-oss-120b", "openai/gpt-oss-20b"),
    ),
    Provider(
        "anthropic", "llm", "Anthropic Claude", "LLM_ANTHROPIC_MODEL", "CLAUDE_API_KEY",
        litellm_prefix="anthropic/", aliases=("claude",),
        suggested_models=("claude-haiku-5-5", "claude-sonnet-5-5"),
    ),
    Provider(
        "openrouter", "llm", "OpenRouter", "LLM_OPENROUTER_MODEL", "OPENROUTER_API_KEY",
        litellm_prefix="openrouter/",
        suggested_models=("openai/gpt-oss-120b",),
    ),
    Provider(
        "ollama", "llm", "Ollama (lokal)", "LLM_OLLAMA_MODEL",
        litellm_prefix="ollama/",
        suggested_models=("qwen3:4b",),
    ),
)

# Awalan nama model LiteLLM tanpa provider (format lama, mis. "gpt-4o-mini").
_BARE_LLM_PREFIXES = (
    ("gpt-", "openai"), ("chatgpt-", "openai"), ("o1", "openai"), ("o3", "openai"), ("o4", "openai"),
    ("claude-", "anthropic"), ("gemini-", "gemini"),
)


def providers(kind: Kind) -> tuple[Provider, ...]:
    return STT_PROVIDERS if kind == "stt" else LLM_PROVIDERS


def get_provider(kind: Kind, name: str) -> Optional[Provider]:
    key = name.strip().lower()
    for provider in providers(kind):
        if key == provider.id or key in provider.aliases:
            return provider
    return None


def _choices(kind: Kind) -> str:
    return ", ".join(p.id for p in providers(kind))


def parse_choice(kind: Kind, value: str) -> tuple[Provider, Optional[str]]:
    """
    Urai "provider" atau "provider/model" (juga nama lama seperti groq-whisper
    dan string LiteLLM seperti gemini/gemini-3.8-flash atau gpt-4o-mini).
    """
    value = (value or "").strip()
    if not value:
        raise ProviderSelectionError(f"Provider {kind.upper()} kosong. Pilihan: {_choices(kind)}.")

    provider = get_provider(kind, value)
    if provider:
        return provider, None

    head, sep, rest = value.partition("/")
    if sep and rest:
        provider = get_provider(kind, head)
        if provider:
            return provider, rest

    if kind == "llm" and not sep:
        lowered = value.lower()
        for prefix, provider_id in _BARE_LLM_PREFIXES:
            if lowered.startswith(prefix):
                return get_provider("llm", provider_id), value

    raise ProviderSelectionError(
        f"Provider {kind.upper()} tidak dikenal: '{value}'. Pilihan: {_choices(kind)}."
    )


def _validate_model(provider: Provider, model: str) -> str:
    model = model.strip()
    if not _MODEL_PATTERN.match(model):
        raise ProviderSelectionError(f"Nama model tidak valid untuk {provider.id}: '{model}'.")
    if provider.restrict_to_suggested and model not in provider.models():
        raise ProviderSelectionError(
            f"Model '{model}' tidak tersedia untuk {provider.id}. Pilihan: {', '.join(provider.models())}."
        )
    return model


def resolve(kind: Kind, provider: Optional[str] = None, model: Optional[str] = None,
            require_configured: bool = False) -> Selection:
    """
    Tentukan provider dan model untuk satu job.

    - `provider` kosong: pakai PRIMARY_STT/PRIMARY_LLM.
    - `model` kosong: pakai model yang tertulis di `provider` ("provider/model"),
      atau model default provider tersebut.
    - `require_configured`: tolak provider cloud yang API key-nya kosong.
    """
    explicit = bool(provider and provider.strip())
    primary = settings.PRIMARY_STT if kind == "stt" else settings.PRIMARY_LLM
    chosen, embedded_model = parse_choice(kind, provider if explicit else primary)

    if require_configured and explicit and not chosen.is_configured():
        raise ProviderSelectionError(
            f"Provider {kind.upper()} '{chosen.id}' belum dikonfigurasi di server (API key kosong)."
        )

    final_model = (model or "").strip() or embedded_model or chosen.default_model
    return Selection(chosen, _validate_model(chosen, final_model))


def fallback(kind: Kind) -> Optional[Selection]:
    """Provider cadangan dari FALLBACK_STT/FALLBACK_LLM, atau None bila dimatikan."""
    value = settings.FALLBACK_STT if kind == "stt" else settings.FALLBACK_LLM
    if not value or value.strip().lower() in ("none", "off", "-"):
        return None
    provider, model = parse_choice(kind, value)
    return Selection(provider, _validate_model(provider, model or provider.default_model))


def describe(kind: Kind) -> dict:
    """Ringkasan untuk GET /api/v1/providers."""
    def safe(fn):
        try:
            selection = fn()
            return selection.as_dict() if selection else None
        except ProviderSelectionError:
            return None

    return {
        "default": safe(lambda: resolve(kind)),
        "fallback": safe(lambda: fallback(kind)),
        "providers": [
            {
                "id": p.id,
                "label": p.label,
                "local": p.local,
                "configured": p.is_configured(),
                "default_model": p.default_model,
                "models": p.models(),
                "custom_model_allowed": not p.restrict_to_suggested,
            }
            for p in providers(kind)
        ],
    }
