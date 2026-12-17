"""
Daftar provider STT dan LLM beserta model default masing-masing.

Setiap provider punya model default (bisa diganti lewat .env, mis.
STT_GROQ_MODEL atau LLM_GEMINI_MODEL). Klien boleh memilih provider dan/atau
model sendiri per job; yang tidak dipilih memakai PRIMARY_STT/PRIMARY_LLM bila
siap, atau provider pertama yang siap, dengan model default provider tersebut.

API key bisa datang dari pengguna (per permintaan) atau dari .env server; key
pengguna didahulukan. Provider cloud siap bila punya key; provider lokal siap
bila modelnya sudah terpasang (faster-whisper di cache, Ollama berjalan).

Modul ini sengaja tidak mengimpor SDK provider agar ringan dan mudah diuji.
"""
import json
import re
from concurrent.futures import ThreadPoolExecutor
from dataclasses import dataclass, field
from typing import Dict, List, Literal, Mapping, Optional, Tuple

from app.core.config import settings
from app.services import local_models, model_catalog
from app.services.local_models import LOCAL_WHISPER_MODELS  # noqa: F401  (diekspor ulang)

Kind = Literal["stt", "llm"]

# Nama model: huruf, angka dan . _ : / @ + - (mis. "openai/gpt-oss-120b", "qwen3:4b").
_MODEL_PATTERN = re.compile(r"^[A-Za-z0-9][A-Za-z0-9._:/@+-]{0,199}$")

# Pemilik API key: id -> (label, atribut settings). Satu key bisa membuka STT dan LLM.
KEY_PROVIDERS: Dict[str, Tuple[str, str]] = {
    "gemini": ("Google Gemini", "GEMINI_API_KEY"),
    "openai": ("OpenAI", "OPENAI_API_KEY"),
    "anthropic": ("Anthropic Claude", "CLAUDE_API_KEY"),
    "groq": ("Groq", "GROQ_API_KEY"),
    "openrouter": ("OpenRouter", "OPENROUTER_API_KEY"),
}

Keys = Mapping[str, str]


class ProviderSelectionError(ValueError):
    """Pilihan provider/model tidak dikenal, tidak valid, atau belum siap."""


@dataclass(frozen=True)
class Provider:
    id: str
    kind: Kind
    label: str
    model_setting: str                      # atribut settings berisi model default
    key_id: Optional[str] = None            # pemilik API key (KEY_PROVIDERS); None = berjalan lokal
    litellm_prefix: str = ""                # khusus LLM
    aliases: tuple = ()
    suggested_models: tuple = ()
    restrict_to_suggested: bool = False     # True = hanya model di daftar (dan default)

    @property
    def local(self) -> bool:
        return self.key_id is None

    @property
    def default_model(self) -> str:
        return getattr(settings, self.model_setting)

    @property
    def api_key(self) -> Optional[str]:
        """API key dari .env server."""
        return (getattr(settings, KEY_PROVIDERS[self.key_id][1]) or None) if self.key_id else None

    def key_for(self, keys: Optional[Keys] = None) -> Optional[str]:
        """Key pengguna bila ada, selain itu key server."""
        if self.local:
            return None
        return (keys or {}).get(self.key_id) or self.api_key

    def key_source(self, keys: Optional[Keys] = None) -> Optional[str]:
        if self.local:
            return None
        if (keys or {}).get(self.key_id):
            return "user"
        return "server" if self.api_key else None

    def is_configured(self, keys: Optional[Keys] = None) -> bool:
        """Provider cloud dianggap siap bila punya API key; provider lokal selalu."""
        return self.local or bool(self.key_for(keys))

    def models(self) -> List[str]:
        """Model default lebih dulu, lalu saran lain tanpa duplikat."""
        return list(dict.fromkeys((self.default_model, *self.suggested_models)))


@dataclass(frozen=True)
class Selection:
    provider: Provider
    model: str
    # Key tidak ikut dibandingkan atau dicetak ke log.
    api_key: Optional[str] = field(default=None, compare=False, repr=False)

    @property
    def litellm_model(self) -> str:
        return self.provider.litellm_prefix + self.model

    def as_dict(self) -> dict:
        return {"provider": self.provider.id, "model": self.model}

    def __str__(self) -> str:
        return f"{self.provider.id}/{self.model}"


STT_PROVIDERS: Tuple[Provider, ...] = (
    Provider(
        "groq", "stt", "Groq Whisper", "STT_GROQ_MODEL", "groq",
        aliases=("groq-whisper",),
        suggested_models=("whisper-large-v3-turbo", "whisper-large-v3"),
    ),
    Provider(
        "openai", "stt", "OpenAI", "STT_OPENAI_MODEL", "openai",
        aliases=("openai-whisper",),
        suggested_models=("gpt-transcribe", "gpt-4o-mini-transcribe", "gpt-4o-transcribe", "whisper-1"),
    ),
    Provider(
        "gemini", "stt", "Google Gemini", "STT_GEMINI_MODEL", "gemini",
        aliases=("google",),
        suggested_models=("gemini-3.8-flash", "gemini-3.6-flash"),
    ),
    Provider(
        "openrouter", "stt", "OpenRouter", "STT_OPENROUTER_MODEL", "openrouter",
        suggested_models=("google/gemini-3.8-flash",),
    ),
    Provider(
        "local", "stt", "Whisper lokal (faster-whisper)", "STT_LOCAL_MODEL",
        aliases=("local-whisper", "faster-whisper"),
        suggested_models=LOCAL_WHISPER_MODELS,
        restrict_to_suggested=True,
    ),
)

LLM_PROVIDERS: Tuple[Provider, ...] = (
    Provider(
        "gemini", "llm", "Google Gemini", "LLM_GEMINI_MODEL", "gemini",
        litellm_prefix="gemini/", aliases=("google",),
        suggested_models=("gemini-3.8-flash", "gemini-3.6-flash"),
    ),
    Provider(
        "openai", "llm", "OpenAI", "LLM_OPENAI_MODEL", "openai",
        litellm_prefix="openai/",
        suggested_models=("gpt-5.4-mini", "gpt-5.6-luna", "gpt-5.6-terra"),
    ),
    Provider(
        "groq", "llm", "Groq", "LLM_GROQ_MODEL", "groq",
        litellm_prefix="groq/",
        suggested_models=("openai/gpt-oss-120b", "openai/gpt-oss-20b"),
    ),
    Provider(
        "anthropic", "llm", "Anthropic Claude", "LLM_ANTHROPIC_MODEL", "anthropic",
        litellm_prefix="anthropic/", aliases=("claude",),
        suggested_models=("claude-haiku-5-5", "claude-sonnet-5-5"),
    ),
    Provider(
        "openrouter", "llm", "OpenRouter", "LLM_OPENROUTER_MODEL", "openrouter",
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


def providers(kind: Kind) -> Tuple[Provider, ...]:
    return STT_PROVIDERS if kind == "stt" else LLM_PROVIDERS


def get_provider(kind: Kind, name: str) -> Optional[Provider]:
    key = name.strip().lower()
    for provider in providers(kind):
        if key == provider.id or key in provider.aliases:
            return provider
    return None


def _choices(kind: Kind) -> str:
    return ", ".join(p.id for p in providers(kind))


def setup_message(kind: Kind) -> str:
    """Pesan saat belum ada satu pun provider yang siap untuk `kind`."""
    labels = list(dict.fromkeys(KEY_PROVIDERS[p.key_id][0].replace("Anthropic ", "").replace("Google ", "")
                                for p in providers(kind) if not p.local))
    names = ", ".join(labels[:-1]) + " atau " + labels[-1]
    if kind == "stt":
        return ("Belum ada model STT (transkripsi) yang bisa dipakai. Masukkan minimal 1 API key "
                f"({names}) atau unduh model Whisper lokal di Pengaturan.")
    return ("Belum ada model LLM (pembuat notulen) yang bisa dipakai. Masukkan minimal 1 API key "
            f"({names}) atau unduh model Ollama lokal di Pengaturan.")


def clean_keys(raw) -> Dict[str, str]:
    """
    Validasi API key pengguna: objek {provider: key} atau string JSON-nya.
    Nilai kosong diabaikan; provider tak dikenal atau key berbentuk aneh ditolak.
    """
    if raw is None or (isinstance(raw, str) and not raw.strip()):
        return {}
    if isinstance(raw, str):
        try:
            raw = json.loads(raw)
        except ValueError:
            raise ProviderSelectionError("api_keys harus berupa objek JSON.") from None
    if not isinstance(raw, dict):
        raise ProviderSelectionError("api_keys harus berupa objek JSON.")
    keys = {}
    for key_id, value in raw.items():
        if key_id not in KEY_PROVIDERS:
            raise ProviderSelectionError(f"API key untuk provider '{key_id}' tidak dikenal. Pilihan: {', '.join(KEY_PROVIDERS)}.")
        if value is None or value == "":
            continue
        value = value.strip() if isinstance(value, str) else value
        if not isinstance(value, str) or not 8 <= len(value) <= 500 or any(c.isspace() or not c.isprintable() for c in value):
            raise ProviderSelectionError(f"API key {KEY_PROVIDERS[key_id][0]} tidak valid.")
        keys[key_id] = value
    return keys


def parse_choice(kind: Kind, value: str) -> Tuple[Provider, Optional[str]]:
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


class Availability:
    """
    Kesiapan provider untuk satu permintaan: API key pengguna dan model lokal
    terpasang (dibaca sekali per kind, karena butuh I/O).
    """

    def __init__(self, keys: Optional[Keys] = None):
        self.keys: Dict[str, str] = dict(keys or {})
        self._installed: Dict[str, List[str]] = {}

    def installed(self, kind: Kind) -> List[str]:
        if kind not in self._installed:
            self._installed[kind] = local_models.installed(kind)
        return self._installed[kind]

    def key_ok(self, provider: Provider) -> bool:
        """Punya key, dan key itu tidak baru saja ditolak provider (dilihat dari cache daftar model)."""
        key = provider.key_for(self.keys)
        return bool(key) and not model_catalog.known_invalid(provider.key_id, key)

    def ready(self, provider: Provider) -> bool:
        if provider.local:
            return bool(self.installed(provider.kind))
        return self.key_ok(provider)

    def model_ready(self, provider: Provider, model: str) -> bool:
        if provider.local:
            return local_models.has_model(provider.kind, self.installed(provider.kind), model)
        return self.key_ok(provider)

    def default_model(self, provider: Provider) -> str:
        """Model default provider; untuk lokal, model terpasang pertama bila default belum diunduh."""
        if provider.local:
            names = self.installed(provider.kind)
            if names and not self.model_ready(provider, provider.default_model):
                return names[0]
        return provider.default_model

    def selection(self, provider: Provider, model: str) -> Selection:
        return Selection(provider, _validate_model(provider, model), provider.key_for(self.keys))

    def check(self, selection: Selection) -> None:
        provider, model = selection.provider, selection.model
        if not provider.local:
            if not selection.api_key:
                raise ProviderSelectionError(
                    f"API key {KEY_PROVIDERS[provider.key_id][0]} belum diisi. Masukkan di Pengaturan "
                    f"agar {provider.kind.upper()} '{provider.id}' bisa dipakai (belum dikonfigurasi)."
                )
            if not self.key_ok(provider):
                raise ProviderSelectionError(
                    f"API key {KEY_PROVIDERS[provider.key_id][0]} ditolak provider. Periksa atau ganti key di Pengaturan."
                )
            return
        if provider.kind == "llm" and not self.installed("llm") and local_models.ollama_models() is None:
            raise ProviderSelectionError("Ollama belum berjalan di server, jadi LLM lokal belum bisa dipakai.")
        if not self.model_ready(provider, model):
            raise ProviderSelectionError(
                f"Model lokal '{model}' belum diunduh. Unduh di Pengaturan > Model lokal."
            )


def _primary(kind: Kind) -> str:
    return settings.PRIMARY_STT if kind == "stt" else settings.PRIMARY_LLM


def default_provider(kind: Kind, availability: Availability) -> Tuple[Provider, Optional[str]]:
    """PRIMARY_* bila siap, selain itu provider pertama yang siap."""
    try:
        primary, embedded = parse_choice(kind, _primary(kind))
        if availability.ready(primary):
            if embedded and not availability.model_ready(primary, embedded):
                embedded = None
            return primary, embedded
    except ProviderSelectionError:
        pass
    for provider in providers(kind):
        if availability.ready(provider):
            return provider, None
    raise ProviderSelectionError(setup_message(kind))


def resolve(kind: Kind, provider: Optional[str] = None, model: Optional[str] = None,
            require_configured: bool = False, keys: Optional[Keys] = None,
            availability: Optional[Availability] = None) -> Selection:
    """
    Tentukan provider dan model untuk satu job.

    - `provider` kosong: PRIMARY_STT/PRIMARY_LLM; dengan `require_configured`,
      provider pertama yang siap bila PRIMARY belum siap.
    - `model` kosong: pakai model yang tertulis di `provider` ("provider/model"),
      atau model default provider tersebut.
    - `require_configured`: tolak provider cloud tanpa API key dan model lokal
      yang belum diunduh.
    - `keys`: API key pengguna {gemini: ..., openai: ...}; key server dipakai bila kosong.
    """
    avail = availability or Availability(keys)
    explicit = bool(provider and provider.strip())

    if explicit:
        chosen, embedded = parse_choice(kind, provider)
    elif require_configured:
        chosen, embedded = default_provider(kind, avail)
    else:
        chosen, embedded = parse_choice(kind, _primary(kind))

    fallback_model = avail.default_model(chosen) if require_configured else chosen.default_model
    selection = avail.selection(chosen, (model or "").strip() or embedded or fallback_model)
    if require_configured:
        avail.check(selection)
    return selection


def fallback(kind: Kind, keys: Optional[Keys] = None, availability: Optional[Availability] = None,
             only_ready: bool = False) -> Optional[Selection]:
    """
    Provider cadangan dari FALLBACK_STT/FALLBACK_LLM, atau None bila dimatikan.
    `only_ready`: None juga bila cadangan belum siap (tanpa key / model lokal belum diunduh).
    """
    value = settings.FALLBACK_STT if kind == "stt" else settings.FALLBACK_LLM
    if not value or value.strip().lower() in ("none", "off", "-"):
        return None
    provider, model = parse_choice(kind, value)
    if not only_ready:
        return Selection(provider, _validate_model(provider, model or provider.default_model), provider.key_for(keys))
    avail = availability or Availability(keys)
    if not avail.ready(provider):
        return None
    selection = avail.selection(provider, model or avail.default_model(provider))
    return selection if avail.model_ready(provider, selection.model) else None


# --------------------------------------------------------------------- katalog

def _ordered(models, provider: Provider) -> List[str]:
    """Default dan saran provider lebih dulu (bila tersedia), lalu sisanya urut abjad."""
    available = list(dict.fromkeys(models))
    preferred = [m for m in provider.models() if m in available]
    return list(dict.fromkeys([*preferred, *sorted(available, key=str.lower)]))


def _pick_default(provider: Provider, models: List[str], kind: Kind) -> str:
    """Model default provider bila disediakan, lalu saran lain, lalu model pertama."""
    if not models:
        return provider.default_model
    for candidate in provider.models():
        if not provider.local:
            if candidate in models:
                return candidate
            continue
        # Lokal: "qwen3" cocok dengan "qwen3:latest"; kembalikan nama yang terpasang.
        match = next((m for m in models if local_models.has_model(kind, [m], candidate)), None)
        if match:
            return match
    return models[0]


def _live_lists(keys: Keys, live: bool) -> Dict[str, dict]:
    """Status tiap API key (pengguna atau server) dan daftar modelnya."""
    status: Dict[str, dict] = {}
    jobs = {}
    for key_id, (label, setting) in KEY_PROVIDERS.items():
        key = keys.get(key_id) or getattr(settings, setting) or None
        source = "user" if keys.get(key_id) else ("server" if key else None)
        status[key_id] = {"id": key_id, "label": label, "source": source, "valid": None, "error": None, "models": None}
        if key and live:
            jobs[key_id] = key
    if jobs:
        with ThreadPoolExecutor(max_workers=len(jobs)) as pool:
            futures = {key_id: pool.submit(model_catalog.fetch_models, key_id, key) for key_id, key in jobs.items()}
        for key_id, future in futures.items():
            try:
                status[key_id].update(valid=True, models=future.result())
            except model_catalog.InvalidKeyError as e:
                status[key_id].update(valid=False, error=f"API key ditolak {status[key_id]['label']}: {e}")
            except Exception as e:  # provider tidak terjangkau: pakai daftar saran
                status[key_id]["error"] = f"Daftar model {status[key_id]['label']} belum bisa diambil: {e}"
    return status


def _group(kind: Kind, avail: Availability, key_status: Dict[str, dict]) -> dict:
    entries = []
    for p in providers(kind):
        entry = {"id": p.id, "label": p.label, "local": p.local, "key_id": p.key_id,
                 "key_source": p.key_source(avail.keys), "error": None}
        if p.local:
            models = _ordered(avail.installed(kind), p)
            ollama_down = kind == "llm" and not models and local_models.ollama_models() is None
            entry.update(configured=True, available=bool(models), models=models,
                         models_source="installed", custom_model_allowed=False,
                         error="Ollama belum berjalan di server." if ollama_down else None)
        else:
            status = key_status[p.key_id]
            live = getattr(status["models"], kind) if status["models"] is not None else None
            models = _ordered(live, p) if live is not None else p.models()
            configured = status["source"] is not None
            entry.update(
                configured=configured,
                available=configured and status["valid"] is not False and bool(models),
                models=models if configured else p.models(),
                models_source="live" if live is not None else "suggested",
                custom_model_allowed=not p.restrict_to_suggested,
                error=status["error"] if configured else None,
            )
            if configured and live is not None and not live:
                entry["error"] = f"API key {status['label']} tidak menyediakan model {kind.upper()}."
        entry["default_model"] = _pick_default(p, entry["models"], kind) if entry["available"] else p.default_model
        entries.append(entry)

    by_id = {e["id"]: e for e in entries}

    def default() -> Optional[dict]:
        try:
            primary, embedded = parse_choice(kind, _primary(kind))
        except ProviderSelectionError:
            primary, embedded = None, None
        entry = by_id.get(primary.id) if primary else None
        if entry is None or not entry["available"]:
            entry, embedded = next((e for e in entries if e["available"]), None), None
        if entry is None:
            return None
        model = embedded if embedded and (embedded in entry["models"] or entry["models_source"] == "suggested") \
            else entry["default_model"]
        return {"provider": entry["id"], "model": model}

    def backup() -> Optional[dict]:
        value = settings.FALLBACK_STT if kind == "stt" else settings.FALLBACK_LLM
        if not value or value.strip().lower() in ("none", "off", "-"):
            return None
        try:
            provider, model = parse_choice(kind, value)
        except ProviderSelectionError:
            return None
        entry = by_id[provider.id]
        if not entry["available"]:
            return None
        if model and provider.local and not local_models.has_model(kind, entry["models"], model):
            model = None
        return {"provider": provider.id, "model": model or entry["default_model"]}

    chosen = default()
    return {
        "default": chosen,
        "fallback": backup(),
        "ready": chosen is not None,
        "message": None if chosen else setup_message(kind),
        "providers": entries,
    }


def catalog(keys: Optional[Keys] = None, live: bool = True) -> dict:
    """
    Provider STT dan LLM untuk satu pengguna: kesiapan, default, dan model yang
    disediakan API key-nya (diambil dari API provider bila `live`).
    """
    avail = Availability(keys)
    key_status = _live_lists(avail.keys, live)
    result = {kind: _group(kind, avail, key_status) for kind in ("stt", "llm")}
    result["keys"] = [
        {"id": s["id"], "label": s["label"], "source": s["source"], "valid": s["valid"], "error": s["error"],
         "stt_models": len(s["models"].stt) if s["models"] else None,
         "llm_models": len(s["models"].llm) if s["models"] else None}
        for s in key_status.values()
    ]
    return result


def describe(kind: Kind, keys: Optional[Keys] = None) -> dict:
    """Ringkasan satu kind tanpa memanggil API provider (daftar model = saran)."""
    return catalog(keys, live=False)[kind]
