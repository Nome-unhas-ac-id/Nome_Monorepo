import math
from types import SimpleNamespace

import httpx
import openai
import pytest

from app.services import stt_factory
from app.services.stt_factory import (
    GroqSTT, LocalWhisperSTT, OpenAISTT, TranscriptResult, assemble, is_prompt_echo,
    low_spans, strip_marks, token_pieces,
)

PROMPT = "Iye', Daeng. Tidak apa-apa ji, nanti kita bahas lagi pale."


class FakeTranscriptions:
    def __init__(self, *replies):
        self.replies = list(replies)
        self.calls = []

    def create(self, **kwargs):
        kwargs.pop("file")
        self.calls.append(kwargs)
        reply = self.replies.pop(0)
        if isinstance(reply, Exception):
            raise reply
        return reply


def make(cls, model, *replies):
    stt = cls.__new__(cls)
    stt.model = model
    stt.client = SimpleNamespace(audio=SimpleNamespace(transcriptions=FakeTranscriptions(*replies)))
    return stt, stt.client.audio.transcriptions


@pytest.fixture
def chunk(tmp_path):
    path = tmp_path / "chunk_000.mp3"
    path.write_bytes(b"fake")
    return str(path)


def test_assemble_membungkus_kata_ragu_berurutan():
    result = assemble([(" Rapat", 0.9), (" dengan", 0.95), (" Andi", 0.2), (" Baso", 0.3), (" tadi", None)], 0.4)
    assert result.text == "Rapat dengan Andi Baso tadi"
    assert result.marked_text == "Rapat dengan {?Andi Baso?} tadi"
    assert result.has_confidence
    assert low_spans(result.marked_text) == ["Andi Baso"]
    assert strip_marks(result.marked_text) == result.text


def test_tanpa_skor_tidak_ada_penanda():
    result = assemble([("halo", None), ("semua", None)], 0.4)
    assert (result.marked_text, result.has_confidence) == ("halo semua", False)


def test_token_logprob_digabung_per_kata_dengan_token_terlemah():
    tokens = [{"token": " And", "logprob": -0.01}, {"token": "i", "logprob": -2.0},
              {"token": " Bas", "logprob": -0.01}, {"token": "o.", "logprob": -0.02}]
    pieces = token_pieces(tokens)
    assert [p[0] for p in pieces] == [" Andi", " Baso."]
    assert pieces[0][1] == pytest.approx(math.exp(-2.0))
    assert pieces[1][1] == pytest.approx(math.exp(-0.02))


def test_groq_mengirim_prompt_bahasa_dan_membaca_skor_segmen(chunk):
    reply = {"text": "x", "segments": [
        {"text": " Sudah mi dikirim.", "avg_logprob": -0.1},
        {"text": " Ke Pak Syamsul.", "avg_logprob": -1.5},
    ]}
    stt, api = make(GroqSTT, "whisper-large-v3-turbo", reply)

    result = stt.transcribe([chunk], prompt=PROMPT, language="id")

    assert api.calls == [{"model": "whisper-large-v3-turbo", "prompt": PROMPT, "language": "id",
                          "response_format": "verbose_json"}]
    assert result.text == "Sudah mi dikirim. Ke Pak Syamsul."
    assert result.marked_text == "Sudah mi dikirim. {?Ke Pak Syamsul.?}"


def test_groq_tanpa_prompt_dan_bahasa_otomatis(chunk):
    stt, api = make(GroqSTT, "whisper-large-v3", SimpleNamespace(text="halo", segments=None))
    result = stt.transcribe([chunk])
    assert api.calls == [{"model": "whisper-large-v3", "response_format": "verbose_json"}]
    assert result == TranscriptResult("halo", "halo", False)


def test_openai_whisper_memakai_verbose_json(chunk):
    reply = SimpleNamespace(text="x", segments=[SimpleNamespace(text="Rapat dimulai.", avg_logprob=-0.05)])
    stt, api = make(OpenAISTT, "whisper-1", reply)
    result = stt.transcribe([chunk], prompt=PROMPT, language="id")
    assert api.calls[0]["response_format"] == "verbose_json" and api.calls[0]["prompt"] == PROMPT
    assert result.has_confidence and result.text == "Rapat dimulai."


def test_openai_gpt_transcribe_memakai_logprobs(chunk):
    reply = SimpleNamespace(text=" Andi Baso", logprobs=[
        SimpleNamespace(token=" Andi", logprob=-0.01), SimpleNamespace(token=" Baso", logprob=-3.0)])
    stt, api = make(OpenAISTT, "gpt-transcribe", reply)
    result = stt.transcribe([chunk], prompt=PROMPT, language="id")
    assert api.calls[0]["include"] == ["logprobs"] and api.calls[0]["response_format"] == "json"
    assert result.marked_text == "Andi {?Baso?}"


def test_openai_model_tanpa_logprobs_dicoba_ulang_tanpa_skor(chunk):
    rejected = openai.BadRequestError(
        "logprobs not supported",
        response=httpx.Response(400, request=httpx.Request("POST", "https://api.openai.com")),
        body=None,
    )
    stt, api = make(OpenAISTT, "gpt-4o-transcribe", rejected, SimpleNamespace(text="Rapat selesai."))
    result = stt.transcribe([chunk], prompt=PROMPT)
    assert "include" in api.calls[0] and "include" not in api.calls[1]
    assert result == TranscriptResult("Rapat selesai.", "Rapat selesai.", False)


def test_whisper_lokal_mengirim_initial_prompt_dan_skor_per_kata(chunk):
    calls = []

    class FakeWhisper:
        def transcribe(self, path, **kwargs):
            calls.append(kwargs)
            words = [SimpleNamespace(word=" Iye'", probability=0.9), SimpleNamespace(word=" Daeng", probability=0.2)]
            segments = iter([
                SimpleNamespace(text=" Iye' Daeng", words=words, avg_logprob=-0.3),
                SimpleNamespace(text=" pale", words=None, avg_logprob=-0.1),
            ])
            return segments, None

    stt = LocalWhisperSTT.__new__(LocalWhisperSTT)
    stt.model, stt.whisper = "small", FakeWhisper()

    result = stt.transcribe([chunk], prompt=PROMPT, language="id")

    assert calls[0]["initial_prompt"] == PROMPT and calls[0]["language"] == "id"
    assert calls[0]["word_timestamps"] is True
    assert result.marked_text == "Iye' {?Daeng?} pale"


def test_whisper_lokal_tanpa_prompt_mengirim_none(chunk):
    calls = []

    class FakeWhisper:
        def transcribe(self, path, **kwargs):
            calls.append(kwargs)
            return iter([]), None

    stt = LocalWhisperSTT.__new__(LocalWhisperSTT)
    stt.model, stt.whisper = "small", FakeWhisper()
    assert stt.transcribe([chunk]).text == ""
    assert calls[0]["initial_prompt"] is None and calls[0]["language"] is None


def test_potongan_yang_hanya_mengulang_prompt_dibuang(chunk, tmp_path):
    second = tmp_path / "chunk_001.mp3"
    second.write_bytes(b"fake")
    stt, _ = make(GroqSTT, "whisper-large-v3",
                  {"text": "x", "segments": [{"text": "Tidak apa-apa ji, nanti kita bahas lagi pale.", "avg_logprob": -0.2}]},
                  {"text": "x", "segments": [{"text": "Anggaran disetujui.", "avg_logprob": -0.2}]})
    result = stt.transcribe([chunk, str(second)], prompt=PROMPT)
    assert result.text == "Anggaran disetujui."


@pytest.mark.parametrize("text, echo", [
    ("tidak apa apa JI nanti kita bahas lagi pale", True),
    ("ji", False),                                  # terlalu pendek untuk disimpulkan
    ("Anggaran tahun ini naik", False),
])
def test_is_prompt_echo(text, echo):
    assert is_prompt_echo(text, PROMPT) is echo


def test_fallback_meneruskan_prompt_dan_provider_lama_berupa_teks(monkeypatch):
    seen = []

    class Old:
        def __init__(self, model):
            pass

        def transcribe(self, chunks, prompt="", language=""):
            seen.append((prompt, language))
            return "teks lama"

    monkeypatch.setattr(stt_factory.STTFactory, "_providers", {"groq": Old})
    from app.services.providers import resolve
    result, used = stt_factory.STTFactory.transcribe_with_fallback(
        ["a.mp3"], resolve("stt", "groq"), None, prompt="p", language="id")
    assert seen == [("p", "id")]
    assert result == TranscriptResult.plain("teks lama")
