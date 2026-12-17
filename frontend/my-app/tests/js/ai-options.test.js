import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    aiChoiceSummary, appendAiChoice, choiceLabel, effectiveChoice, emptyAiChoice, formatSize,
    keyStatus, modelEntries, providerWarnings, searchEntries, setupNotice,
} from '../../public/js/ai-options.js';

// Pengguna hanya punya key Gemini; Whisper lokal belum diunduh, Ollama mati.
const stt = {
    default: { provider: 'gemini', model: 'gemini-3.8-flash' },
    fallback: null,
    ready: true,
    message: null,
    providers: [
        { id: 'groq', label: 'Groq Whisper', local: false, available: false, default_model: 'whisper-large-v3-turbo', models: ['whisper-large-v3-turbo'], key_source: null, error: null },
        { id: 'gemini', label: 'Google Gemini', local: false, available: true, default_model: 'gemini-3.8-flash', models: ['gemini-3.8-flash', 'gemini-3.6-flash', 'gemini-4-pro'], key_source: 'user', error: null },
        { id: 'local', label: 'Whisper lokal', local: true, available: false, default_model: 'small', models: [], key_source: null, error: null },
    ],
};
const llm = {
    default: { provider: 'gemini', model: 'gemini-3.8-flash' },
    fallback: null,
    ready: true,
    message: null,
    providers: [
        { id: 'gemini', label: 'Google Gemini', local: false, available: true, default_model: 'gemini-3.8-flash', models: ['gemini-3.8-flash', 'gemini-4-pro'], key_source: 'user', error: null },
        { id: 'openai', label: 'OpenAI', local: false, available: true, default_model: 'gpt-5.4-mini', models: ['gpt-5.4-mini', 'gpt-4.1'], key_source: 'user', error: null },
        { id: 'ollama', label: 'Ollama (lokal)', local: true, available: false, default_model: 'qwen3:4b', models: [], key_source: null, error: 'Ollama belum berjalan di server.' },
    ],
};
const groups = { stt, llm };

test('only models from available providers are offered, with the default marked', () => {
    const entries = modelEntries(stt);
    assert.deepEqual(entries.map(entry => entry.provider + '/' + entry.model), [
        'gemini/gemini-3.8-flash', 'gemini/gemini-3.6-flash', 'gemini/gemini-4-pro',
    ]);
    assert.equal(entries[0].isDefault, true);
    assert.equal(entries[1].isDefault, false);
    assert.deepEqual(modelEntries(null), []);
    // Kunci OpenAI ditambahkan: modelnya ikut muncul.
    assert.deepEqual(modelEntries(llm).map(entry => entry.provider), ['gemini', 'gemini', 'openai', 'openai']);
});

test('search matches every word against model and provider names', () => {
    const entries = modelEntries(llm);
    assert.deepEqual(searchEntries(entries, 'pro').items.map(entry => entry.model), ['gemini-4-pro']);
    assert.deepEqual(searchEntries(entries, 'OPENAI 4.1').items.map(entry => entry.model), ['gpt-4.1']);
    assert.deepEqual(searchEntries(entries, 'google').items.length, 2);
    assert.deepEqual(searchEntries(entries, 'claude'), { items: [], total: 0 });
    const limited = searchEntries(entries, '', 3);
    assert.equal(limited.items.length, 3);
    assert.equal(limited.total, 4);
});

test('the effective choice is the user choice or the group default', () => {
    assert.deepEqual(effectiveChoice(llm, emptyAiChoice(), 'llm'), { provider: 'gemini', model: 'gemini-3.8-flash' });
    assert.deepEqual(effectiveChoice(llm, { ...emptyAiChoice(), llm_provider: 'openai', llm_model: 'gpt-4.1' }, 'llm'), { provider: 'openai', model: 'gpt-4.1' });
    assert.deepEqual(effectiveChoice(llm, { ...emptyAiChoice(), llm_provider: 'openai' }, 'llm'), { provider: 'openai', model: 'gpt-5.4-mini' });
    assert.equal(effectiveChoice({ default: null, providers: [] }, emptyAiChoice(), 'stt'), null);
    assert.equal(choiceLabel(llm, { provider: 'openai', model: 'gpt-4.1' }), 'OpenAI · gpt-4.1');
});

test('uploads send the selection shown on screen, including the default', () => {
    const body = appendAiChoice(new FormData(), { ...emptyAiChoice(), llm_provider: 'openai', llm_model: 'gpt-4.1' }, groups);
    assert.deepEqual([...body.entries()], [
        ['stt_provider', 'gemini'], ['stt_model', 'gemini-3.8-flash'],
        ['llm_provider', 'openai'], ['llm_model', 'gpt-4.1'],
    ]);
    // Tanpa daftar provider (gagal dimuat): hanya isian pengguna, sisanya default server.
    const fallback = appendAiChoice(new FormData(), { ...emptyAiChoice(), stt_provider: 'local', stt_model: ' medium ', llm_model: 'x' });
    assert.deepEqual([...fallback.entries()], [['stt_provider', 'local'], ['stt_model', 'medium']]);
    assert.deepEqual([...appendAiChoice(new FormData(), undefined).entries()], []);
    // Belum ada model STT sama sekali: tidak ada field STT, layanan AI yang memberi tahu.
    const none = appendAiChoice(new FormData(), emptyAiChoice(), { stt: { default: null, ready: false, providers: [] }, llm });
    assert.deepEqual([...none.entries()].map(([name]) => name), ['llm_provider', 'llm_model']);
});

test('users are told to add an API key or download local models when nothing is ready', () => {
    assert.equal(setupNotice(groups), '');
    assert.equal(setupNotice(null), '');
    const notice = setupNotice({ stt: { ...stt, ready: false, default: null }, llm: { ...llm, ready: false, default: null } });
    assert.match(notice, /transkripsi \(STT\) dan pembuat notulen \(LLM\)/);
    assert.match(notice, /minimal 1 API key/);
    assert.match(notice, /unduh model STT dan LLM lokal/);
    assert.match(setupNotice({ stt: { ...stt, ready: false }, llm }), /^Belum ada model transkripsi \(STT\) yang/);
});

test('warnings only mention keys the user saved', () => {
    assert.deepEqual(providerWarnings(llm), []);
    const rejected = { providers: [
        { label: 'OpenAI', key_source: 'user', error: 'API key ditolak OpenAI' },
        { label: 'Groq', key_source: 'server', error: 'API key ditolak Groq' },
        { label: 'Claude', key_source: null, error: 'x' },
    ] };
    assert.deepEqual(providerWarnings(rejected), ['OpenAI: API key ditolak OpenAI']);
});

test('key status shows only the hint and whether the provider accepted it', () => {
    assert.deepEqual(keyStatus({ has_key: true, hint: 'ab12' }, { valid: true }), { tone: 'ok', text: 'Tersimpan ••••ab12 · aktif' });
    assert.deepEqual(keyStatus({ has_key: true, hint: 'ab12' }, { valid: false }), { tone: 'error', text: 'Tersimpan ••••ab12 · ditolak provider' });
    assert.deepEqual(keyStatus({ has_key: false }, { source: 'server' }), { tone: 'muted', text: 'Belum diisi · memakai key server' });
    assert.deepEqual(keyStatus({ has_key: false }, undefined), { tone: 'muted', text: 'Belum diisi' });
    assert.equal(formatSize(485), '485 MB');
    assert.equal(formatSize(1620), '1,6 GB');
    assert.equal(formatSize(null), '');
});

test('summary describes the provider and model used for a job', () => {
    assert.equal(
        aiChoiceSummary({ stt: { provider: 'groq', model: 'whisper-large-v3-turbo' }, llm: { provider: 'ollama', model: null } }),
        'STT: groq · whisper-large-v3-turbo, LLM: ollama',
    );
    assert.equal(aiChoiceSummary(null), '');
});
