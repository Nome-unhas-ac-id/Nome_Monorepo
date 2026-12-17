"""
Kamus bawaan dialek Makassar/Sulsel dan glosarium opsional dari pengguna.

- `stt_prompt()` menyusun prompt pendek untuk STT (Whisper hanya membaca
  ±224 token terakhir prompt, jadi dibatasi `MAX_STT_PROMPT_CHARS`).
- `llm_reference()` menyusun rujukan padanan baku dan ejaan untuk LLM.
- `parse_glossary()` memvalidasi glosarium yang dikirim pengguna.

Pengguna tidak wajib mengirim apa pun: tanpa glosarium, kamus bawaan tetap dipakai.
"""
import json
import os
import re
from dataclasses import dataclass
from functools import lru_cache
from typing import Iterable, Optional, Sequence

from app.core.config import settings

KAMUS_PATH = os.path.join(os.path.dirname(os.path.dirname(__file__)), "resources", "kamus_makassar.json")

# ±200 token Whisper untuk teks Indonesia (kira-kira 3 karakter per token).
MAX_STT_PROMPT_CHARS = 600
MAX_GLOSSARY_CHARS = 1000
MAX_GLOSSARY_TERMS = 50
MAX_TERM_CHARS = 80

_SEPARATORS = re.compile(r"[\n\r,;]+")
_CONTROL = re.compile(r"[\x00-\x1f\x7f]")


class GlossaryError(ValueError):
    """Glosarium dari pengguna tidak valid."""


@dataclass(frozen=True)
class Lexicon:
    example: str
    particles: dict
    words: dict
    terms: tuple
    places: tuple


@lru_cache(maxsize=1)
def load(path: str = KAMUS_PATH) -> Lexicon:
    with open(path, encoding="utf-8") as f:
        data = json.load(f)
    return Lexicon(
        example=data.get("contoh_stt", "").strip(),
        particles=dict(data.get("partikel", {})),
        words=dict(data.get("kata", {})),
        terms=tuple(data.get("istilah", ())),
        places=tuple(data.get("tempat", ())),
    )


def _dedupe(items: Iterable[str]) -> list:
    seen, result = set(), []
    for item in items:
        key = item.casefold()
        if item and key not in seen:
            seen.add(key)
            result.append(item)
    return result


def parse_glossary(raw: Optional[str]) -> list:
    """
    Urai glosarium (dipisah baris baru, koma, atau titik koma) menjadi daftar istilah.
    Kosong/None -> []. Melempar GlossaryError bila terlalu panjang.
    """
    if raw is None or not raw.strip():
        return []
    if len(raw) > MAX_GLOSSARY_CHARS:
        raise GlossaryError(f"Glosarium terlalu panjang (maks {MAX_GLOSSARY_CHARS} karakter).")
    terms = []
    for part in _SEPARATORS.split(raw):
        term = " ".join(_CONTROL.sub(" ", part).split())
        if not term:
            continue
        if len(term) > MAX_TERM_CHARS:
            raise GlossaryError(f"Istilah glosarium terlalu panjang (maks {MAX_TERM_CHARS} karakter): '{term[:30]}...'.")
        terms.append(term)
    terms = _dedupe(terms)
    if len(terms) > MAX_GLOSSARY_TERMS:
        raise GlossaryError(f"Glosarium berisi {len(terms)} istilah (maks {MAX_GLOSSARY_TERMS}).")
    return terms


def stt_prompt(glossary: Sequence[str] = (), lexicon: Optional[Lexicon] = None,
               max_chars: int = MAX_STT_PROMPT_CHARS) -> str:
    """
    Prompt STT: istilah glosarium pengguna lebih dulu, lalu contoh kalimat berlogat
    Makassar, lalu istilah dan nama tempat bawaan sampai batas panjang.
    """
    use_builtin = settings.STT_DIALECT_PROMPT
    lexicon = lexicon or load()

    def fit(items, budget):
        chosen, used = [], 0
        for item in items:
            cost = len(item) + 2  # ", "
            if used + cost > budget:
                break
            chosen.append(item)
            used += cost
        return chosen

    parts, used = [], 0
    user_terms = fit(_dedupe(glossary), max_chars)
    if user_terms:
        parts.append(", ".join(user_terms) + ".")
        used += len(parts[-1]) + 1

    if use_builtin:
        if lexicon.example and used + len(lexicon.example) + 1 <= max_chars:
            parts.append(lexicon.example)
            used += len(lexicon.example) + 1
        seen = {t.casefold() for t in user_terms}
        extra = [t for t in _dedupe((*lexicon.terms, *lexicon.places)) if t.casefold() not in seen]
        extra = fit(extra, max_chars - used - 1)
        if extra:
            parts.append(", ".join(extra) + ".")

    return " ".join(parts)


def llm_reference(glossary: Sequence[str] = (), lexicon: Optional[Lexicon] = None) -> str:
    """Rujukan untuk LLM: padanan baku partikel/kata dialek dan ejaan nama."""
    lexicon = lexicon or load()
    lines = ["Kamus dialek Makassar/Sulawesi Selatan (padanan bahasa Indonesia baku):"]
    for word, meaning in {**lexicon.particles, **lexicon.words}.items():
        lines.append(f"- {word}: {meaning}")
    lines.append("Ejaan nama tempat di Sulawesi Selatan: " + ", ".join(lexicon.places) + ".")
    lines.append("Ejaan istilah lokal: " + ", ".join(lexicon.terms) + ".")
    if glossary:
        lines.append("Glosarium dari pengguna (ejaan resmi, utamakan bila merujuk hal yang sama): "
                     + "; ".join(glossary) + ".")
    return "\n".join(lines)
