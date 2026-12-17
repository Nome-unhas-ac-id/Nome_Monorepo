"""
Tahap kedua: LLM merapikan transkrip ke bahasa Indonesia baku dan mengekstrak
nama orang, tempat, organisasi, dan istilah.

Transkrip dipotong per kalimat (CLEANUP_CHUNK_CHARS) agar muat di konteks model
lokal. Entitas dari potongan sebelumnya ikut dikirim agar ejaannya konsisten.

Aturan "jangan menebak" tidak hanya diserahkan ke LLM; kode ini juga memaksa:
- entitas yang memuat kata ber-keyakinan STT rendah ({? ... ?}) -> uncertain
- entitas kosong/tak terbaca -> "[tidak jelas]" dan uncertain
- saat digabung, entitas dianggap pasti hanya bila ada potongan yang yakin

JSON rusak dari LLM tidak menggagalkan job: dicoba sekali lagi, lalu potongan
itu memakai teks mentah. Error jaringan/provider diteruskan agar fallback LLM jalan.
"""
import json
import logging
import re
from dataclasses import dataclass, field
from typing import Callable, List, Optional, Sequence

from app.services.stt_factory import low_spans, strip_marks

logger = logging.getLogger(__name__)

UNCLEAR = "[tidak jelas]"
ENTITY_TYPES = ("person", "place", "organization", "term")
MAX_KNOWN_ENTITIES = 60

# complete(messages, json_mode) -> teks balasan LLM
Complete = Callable[[list, bool], str]

_SENTENCE_END = re.compile(r"(?<=[.!?])\s+")
_THINK = re.compile(r"<think>.*?</think>", re.DOTALL | re.IGNORECASE)
_FENCE = re.compile(r"^```(?:json)?\s*|\s*```$", re.IGNORECASE)
_UNCLEAR_TEXT = {"", "?", "??", "???", "...", "-", "tidak jelas", "[tidak jelas]", "(tidak jelas)", "unknown", "unclear"}

SYSTEM_PROMPT = f"""Anda merapikan transkrip rapat berbahasa Indonesia. Banyak pembicara berlogat Makassar/Sulawesi Selatan.

Tugas untuk potongan transkrip yang diberikan:
1. Tulis ulang ke bahasa Indonesia baku dengan ejaan yang konsisten (EYD). Pertahankan makna, urutan, dan seluruh informasi. Jangan meringkas, jangan menambah isi.
2. Ubah partikel dan kata dialek ke padanan baku menurut kamus, atau hapus bila hanya penegas.
3. Ekstrak nama orang (person), tempat (place), organisasi/instansi (organization), dan istilah khusus (term).

Aturan ketat:
- DILARANG MENEBAK. Jangan mengganti nama yang terdengar asing dengan nama lain yang lebih dikenal, dan jangan melengkapi nama yang terpotong.
- Bila ragu dengan ejaan atau kebenaran suatu entitas, tulis sesuai yang terdengar dan beri "uncertain": true.
- Teks di antara {{? dan ?}} didengar mesin dengan keyakinan rendah. Entitas dari bagian itu wajib "uncertain": true. Hapus tanda {{? ?}} dari clean_text.
- Bagian yang sama sekali tidak bisa dipahami ditulis {UNCLEAR} di clean_text. Entitas yang tidak terbaca ditulis "text": "{UNCLEAR}" dengan "uncertain": true.
- Bila entitas sama dengan yang ada di "Entitas yang sudah ditemukan" atau glosarium, pakai ejaan yang sama persis.

Balas HANYA dengan satu objek JSON, tanpa teks lain:
{{"clean_text": "...", "entities": [{{"text": "...", "type": "person|place|organization|term", "uncertain": false}}]}}"""


@dataclass
class CleanupResult:
    text: str
    entities: List[dict] = field(default_factory=list)
    degraded_chunks: int = 0   # potongan yang gagal dirapikan dan memakai teks mentah


def split_chunks(text: str, max_chars: int) -> List[str]:
    """Potong di batas kalimat; kalimat yang lebih panjang dari batas dipotong per kata."""
    max_chars = max(200, max_chars)
    chunks, current = [], ""
    for sentence in _SENTENCE_END.split(" ".join(text.split())):
        pieces = [sentence]
        if len(sentence) > max_chars:
            pieces, buf = [], ""
            for word in sentence.split(" "):
                if buf and len(buf) + 1 + len(word) > max_chars:
                    pieces.append(buf)
                    buf = word
                else:
                    buf = f"{buf} {word}".strip()
            if buf:
                pieces.append(buf)
        for piece in pieces:
            if current and len(current) + 1 + len(piece) > max_chars:
                chunks.append(current)
                current = piece
            else:
                current = f"{current} {piece}".strip()
    if current:
        chunks.append(current)
    return chunks


def parse_json_reply(reply: str) -> Optional[dict]:
    """Ambil objek JSON dari balasan LLM (abaikan <think>, pagar ```json, teks di sekitarnya)."""
    if not reply:
        return None
    text = _FENCE.sub("", _THINK.sub("", reply).strip()).strip()
    start, end = text.find("{"), text.rfind("}")
    if start < 0 or end <= start:
        return None
    try:
        data = json.loads(text[start:end + 1])
    except json.JSONDecodeError:
        return None
    if not isinstance(data, dict) or not isinstance(data.get("clean_text"), str):
        return None
    return data


def unmark(text: str) -> str:
    """Hapus penanda {? ?}, termasuk yang tidak berpasangan, dan rapikan spasi."""
    return " ".join(strip_marks(text).replace("{?", " ").replace("?}", " ").split())


def _tokens(text: str) -> set:
    return {t for t in re.findall(r"\w+", text.casefold()) if len(t) >= 3}


def _truthy(value) -> bool:
    return value is True or (isinstance(value, str) and value.strip().lower() in ("true", "ya", "yes"))


def normalize_entity(raw, low_tokens: set) -> Optional[dict]:
    if isinstance(raw, str):
        raw = {"text": raw}
    if not isinstance(raw, dict):
        return None
    text = " ".join(str(raw.get("text") or "").split())
    uncertain = _truthy(raw.get("uncertain"))
    if "{?" in text or "?}" in text:
        text, uncertain = unmark(text), True
    if text.casefold() in _UNCLEAR_TEXT or UNCLEAR in text.casefold():
        text, uncertain = UNCLEAR, True
    if _tokens(text) & low_tokens:
        uncertain = True
    entity_type = str(raw.get("type") or "").strip().lower()
    if entity_type not in ENTITY_TYPES:
        entity_type = "term"
    return {"text": text, "type": entity_type, "uncertain": uncertain}


def merge_entities(groups: Sequence[Sequence[dict]]) -> List[dict]:
    """Gabungkan entitas antarpotongan; pasti bila setidaknya satu potongan yakin."""
    merged = {}
    for group in groups:
        for entity in group:
            key = (UNCLEAR, entity["type"]) if entity["text"] == UNCLEAR else entity["text"].casefold()
            if key not in merged:
                merged[key] = dict(entity)
            elif not entity["uncertain"]:
                merged[key]["uncertain"] = False
    return list(merged.values())


def _known_entities_block(entities: Sequence[dict]) -> str:
    known = [e for e in entities if e["text"] != UNCLEAR][-MAX_KNOWN_ENTITIES:]
    if not known:
        return "Entitas yang sudah ditemukan: (belum ada)"
    lines = ["Entitas yang sudah ditemukan (pakai ejaan yang sama; yang ditandai ragu jangan dijadikan acuan koreksi):"]
    lines += [f"- {e['text']} ({e['type']}{', ragu' if e['uncertain'] else ''})" for e in known]
    return "\n".join(lines)


class TranscriptCleaner:
    def __init__(self, complete: Complete, reference: str, chunk_chars: int):
        self.complete = complete
        self.reference = reference
        self.chunk_chars = chunk_chars

    def _messages(self, chunk: str, known: Sequence[dict], index: int, total: int) -> list:
        user = (
            f"{self.reference}\n\n{_known_entities_block(known)}\n\n"
            f"Potongan transkrip {index} dari {total}:\n<<<\n{chunk}\n>>>"
        )
        return [{"role": "system", "content": SYSTEM_PROMPT}, {"role": "user", "content": user}]

    def _clean_chunk(self, chunk: str, known: Sequence[dict], index: int, total: int) -> Optional[dict]:
        messages = self._messages(chunk, known, index, total)
        for attempt in (1, 2):
            data = parse_json_reply(self.complete(messages, True))
            if data is not None:
                return data
            logger.warning(f"Cleanup chunk {index}/{total}: invalid JSON from LLM (attempt {attempt})")
        return None

    def clean(self, marked_text: str) -> CleanupResult:
        chunks = split_chunks(marked_text, self.chunk_chars)
        texts, groups, degraded = [], [], 0
        for index, chunk in enumerate(chunks, start=1):
            low_tokens = set().union(*(_tokens(span) for span in low_spans(chunk)))
            data = self._clean_chunk(chunk, merge_entities(groups), index, len(chunks))
            if data is None:
                degraded += 1
                texts.append(unmark(chunk))
                continue
            texts.append(unmark(data["clean_text"]))
            raw_entities = data.get("entities") if isinstance(data.get("entities"), list) else []
            groups.append([e for e in (normalize_entity(r, low_tokens) for r in raw_entities) if e])
        return CleanupResult(
            text="\n\n".join(t for t in texts if t),
            entities=merge_entities(groups),
            degraded_chunks=degraded,
        )
