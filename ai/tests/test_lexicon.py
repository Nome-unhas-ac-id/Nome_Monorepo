import pytest

from app.services import lexicon
from app.services.lexicon import GlossaryError, llm_reference, parse_glossary, stt_prompt


def test_prompt_bawaan_berisi_partikel_makassar_dan_muat_batas_whisper():
    prompt = stt_prompt()
    assert len(prompt) <= lexicon.MAX_STT_PROMPT_CHARS
    for particle in ("ji", "mi", "ki", "pale", "di'", "Daeng"):
        assert particle in prompt
    assert "Makassar" in prompt and "Sungguminasa" in prompt


def test_glosarium_pengguna_diutamakan_dan_tanpa_duplikat():
    prompt = stt_prompt(["Bappelitbangda", "Makassar", "Pak Syamsul"])
    assert prompt.startswith("Bappelitbangda, Makassar, Pak Syamsul.")
    items = [i.strip(" .") for i in prompt.replace(lexicon.load().example, ",").split(",")]
    assert items.count("Makassar") == 1  # kamus bawaan tidak mengulang istilah glosarium
    assert len(prompt) <= lexicon.MAX_STT_PROMPT_CHARS


def test_glosarium_panjang_dipangkas_utuh_per_istilah():
    terms = [f"Istilah Nomor {i:02d}" for i in range(50)]
    prompt = stt_prompt(terms)
    assert len(prompt) <= lexicon.MAX_STT_PROMPT_CHARS
    assert prompt.startswith("Istilah Nomor 00, Istilah Nomor 01")
    assert "Istilah Nomor 49" not in prompt  # tidak muat, tidak dipotong di tengah


def test_kamus_bawaan_bisa_dimatikan_glosarium_tetap_dikirim(monkeypatch):
    monkeypatch.setattr(lexicon.settings, "STT_DIALECT_PROMPT", False)
    assert stt_prompt() == ""
    assert stt_prompt(["Unhas"]) == "Unhas."


def test_rujukan_llm_berisi_padanan_baku_dan_glosarium():
    ref = llm_reference(["Karaeng Pattingalloang"])
    assert "- ji:" in ref and "- pale:" in ref
    assert "Karaeng Pattingalloang" in ref
    assert "Glosarium" not in llm_reference()


@pytest.mark.parametrize("raw, expected", [
    (None, []),
    ("", []),
    ("   \n ", []),
    ("Unhas, Bappelitbangda; Pak  Syamsul\nunhas", ["Unhas", "Bappelitbangda", "Pak Syamsul"]),
    ("Andi\tBaso\r\nLosari", ["Andi Baso", "Losari"]),
])
def test_parse_glossary(raw, expected):
    assert parse_glossary(raw) == expected


@pytest.mark.parametrize("raw", [
    "a" * (lexicon.MAX_GLOSSARY_CHARS + 1),
    "x" * (lexicon.MAX_TERM_CHARS + 1),
    ",".join(f"t{i}" for i in range(lexicon.MAX_GLOSSARY_TERMS + 1)),
])
def test_glosarium_tidak_valid(raw):
    with pytest.raises(GlossaryError):
        parse_glossary(raw)
