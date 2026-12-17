import json

import pytest

from app.services.transcript_cleaner import (
    SYSTEM_PROMPT, UNCLEAR, TranscriptCleaner, merge_entities, normalize_entity,
    parse_json_reply, split_chunks,
)


def reply(clean_text, *entities):
    return json.dumps({"clean_text": clean_text, "entities": list(entities)})


class ScriptedLLM:
    """complete(messages, json_mode) palsu yang membalas sesuai urutan."""

    def __init__(self, *replies):
        self.replies = list(replies)
        self.messages = []

    def __call__(self, messages, json_mode):
        assert json_mode is True
        self.messages.append(messages)
        return self.replies.pop(0)


def cleaner(llm, chunk_chars=3000):
    return TranscriptCleaner(complete=llm, reference="KAMUS", chunk_chars=chunk_chars)


def test_prompt_melarang_menebak_dan_menjelaskan_penanda():
    assert "DILARANG MENEBAK" in SYSTEM_PROMPT
    assert '"uncertain": true' in SYSTEM_PROMPT
    assert UNCLEAR in SYSTEM_PROMPT
    assert "{?" in SYSTEM_PROMPT and "?}" in SYSTEM_PROMPT


@pytest.mark.parametrize("raw", [
    '{"clean_text": "a", "entities": []}',
    '```json\n{"clean_text": "a", "entities": []}\n```',
    '<think>hmm {bukan json}</think>\n{"clean_text": "a", "entities": []}',
    'Berikut hasilnya:\n{"clean_text": "a", "entities": []}\nSemoga membantu.',
])
def test_parse_json_reply_toleran(raw):
    assert parse_json_reply(raw)["clean_text"] == "a"


@pytest.mark.parametrize("raw", ["", "tidak ada json", '{"entities": []}', '{"clean_text": 1}', "[1, 2]", "{rusak"])
def test_parse_json_reply_tidak_valid(raw):
    assert parse_json_reply(raw) is None


def test_split_chunks_di_batas_kalimat():
    text = " ".join(f"Kalimat nomor {i} tentang anggaran daerah." for i in range(40))
    chunks = split_chunks(text, 300)
    assert all(len(c) <= 300 for c in chunks)
    assert all(c.endswith(".") for c in chunks)
    assert " ".join(chunks) == text


def test_split_chunks_kalimat_sangat_panjang_dipotong_per_kata():
    text = " ".join(["kata"] * 200)
    chunks = split_chunks(text, 200)
    assert all(len(c) <= 200 for c in chunks)
    assert " ".join(chunks) == text


@pytest.mark.parametrize("raw, low, expected", [
    ({"text": "Andi Baso", "type": "person", "uncertain": False}, set(),
     {"text": "Andi Baso", "type": "person", "uncertain": False}),
    # STT ragu pada "baso" -> dipaksa uncertain walau LLM bilang yakin
    ({"text": "Andi Baso", "type": "person", "uncertain": False}, {"baso"},
     {"text": "Andi Baso", "type": "person", "uncertain": True}),
    ({"text": "{?Pattallassang?}", "type": "place"}, set(),
     {"text": "Pattallassang", "type": "place", "uncertain": True}),
    ({"text": "", "type": "person", "uncertain": False}, set(),
     {"text": UNCLEAR, "type": "person", "uncertain": True}),
    ({"text": "???", "type": "person"}, set(),
     {"text": UNCLEAR, "type": "person", "uncertain": True}),
    ({"text": "Pak [tidak jelas]", "type": "person", "uncertain": False}, set(),
     {"text": UNCLEAR, "type": "person", "uncertain": True}),
    ({"text": "Unhas", "type": "kampus", "uncertain": "true"}, set(),
     {"text": "Unhas", "type": "term", "uncertain": True}),
    ("Losari", set(), {"text": "Losari", "type": "term", "uncertain": False}),
])
def test_normalize_entity(raw, low, expected):
    assert normalize_entity(raw, low) == expected


def test_normalize_entity_bukan_objek():
    assert normalize_entity(42, set()) is None


def test_merge_entitas_pasti_bila_ada_potongan_yang_yakin():
    merged = merge_entities([
        [{"text": "Andi Baso", "type": "person", "uncertain": True},
         {"text": UNCLEAR, "type": "person", "uncertain": True}],
        [{"text": "andi baso", "type": "person", "uncertain": False},
         {"text": "Daeng Nai", "type": "person", "uncertain": True},
         {"text": UNCLEAR, "type": "place", "uncertain": True}],
    ])
    assert merged == [
        {"text": "Andi Baso", "type": "person", "uncertain": False},
        {"text": UNCLEAR, "type": "person", "uncertain": True},
        {"text": "Daeng Nai", "type": "person", "uncertain": True},
        {"text": UNCLEAR, "type": "place", "uncertain": True},
    ]


def test_clean_beberapa_potongan_ejaan_entitas_diteruskan():
    text = "Sudah mi dikirim ke Andi Baso. " * 8 + "Nanti {?Daeng Nai?} yang bawa pale."
    llm = ScriptedLLM(
        reply("Bagian satu.", {"text": "Andi Baso", "type": "person", "uncertain": False}),
        reply("Bagian dua.", {"text": "Daeng Nai", "type": "person", "uncertain": False}),
    )

    result = cleaner(llm, chunk_chars=250).clean(text)

    assert result.text == "Bagian satu.\n\nBagian dua."
    assert result.entities == [
        {"text": "Andi Baso", "type": "person", "uncertain": False},
        {"text": "Daeng Nai", "type": "person", "uncertain": True},  # dari {? ?}
    ]
    assert result.degraded_chunks == 0
    system, user = llm.messages[1]
    assert system["content"] == SYSTEM_PROMPT
    assert "KAMUS" in user["content"]
    assert "- Andi Baso (person)" in user["content"]       # ejaan potongan 1 dikirim ke potongan 2
    assert "Potongan transkrip 2 dari 2" in user["content"]
    assert "{?Daeng Nai?}" in user["content"]              # penanda STT sampai ke LLM


def test_json_rusak_dicoba_ulang_lalu_pakai_teks_mentah():
    llm = ScriptedLLM("bukan json", "masih bukan json")
    result = cleaner(llm).clean("Rapat dengan {?Karaeng?} dimulai.")
    assert result.text == "Rapat dengan Karaeng dimulai."
    assert result.entities == []
    assert result.degraded_chunks == 1
    assert len(llm.messages) == 2


def test_json_rusak_sekali_lalu_berhasil():
    llm = ScriptedLLM("{rusak", reply("Rapat dimulai."))
    result = cleaner(llm).clean("Rapat dimulai mi.")
    assert (result.text, result.degraded_chunks) == ("Rapat dimulai.", 0)


def test_penanda_tersisa_di_clean_text_dibuang():
    llm = ScriptedLLM(reply("Rapat dengan {?Karaeng?} dan Daeng ?} selesai."))
    assert cleaner(llm).clean("x").text == "Rapat dengan Karaeng dan Daeng selesai."


def test_entities_bukan_daftar_diabaikan():
    llm = ScriptedLLM(json.dumps({"clean_text": "a", "entities": "Andi"}))
    assert cleaner(llm).clean("a").entities == []


def test_error_provider_diteruskan_agar_fallback_jalan():
    def down(messages, json_mode):
        raise ConnectionError("ollama mati")

    with pytest.raises(ConnectionError):
        cleaner(down).clean("Rapat dimulai.")
