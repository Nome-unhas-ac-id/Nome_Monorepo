import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    aiChoiceSummary, appendAiChoice, customModelAllowed, emptyAiChoice,
    modelPlaceholder, modelSuggestions, providerOptions,
} from '../../public/js/ai-options.js';

const stt = {
    default: { provider: 'groq', model: 'whisper-large-v3-turbo' },
    fallback: { provider: 'local', model: 'small' },
    providers: [
        { id: 'groq', label: 'Groq Whisper', local: false, available: true, default_model: 'whisper-large-v3-turbo', models: ['whisper-large-v3-turbo', 'whisper-large-v3'], custom_model_allowed: true },
        { id: 'openai', label: 'OpenAI', local: false, available: false, default_model: 'gpt-transcribe', models: ['gpt-transcribe'], custom_model_allowed: true },
        { id: 'local', label: 'Whisper lokal', local: true, available: true, default_model: 'small', models: ['small', 'medium'], custom_model_allowed: false },
    ],
};

test('provider options start with the server default and disable providers that are not ready', () => {
    assert.deepEqual(providerOptions(stt), [
        { value: '', label: 'Default server (Groq Whisper · whisper-large-v3-turbo)', disabled: false },
        { value: 'groq', label: 'Groq Whisper', disabled: false },
        { value: 'openai', label: 'OpenAI (belum siap)', disabled: true },
        { value: 'local', label: 'Whisper lokal (lokal)', disabled: false },
    ]);
});

test('without provider data only the server default is offered', () => {
    assert.deepEqual(providerOptions(null), [{ value: '', label: 'Default server', disabled: false }]);
});

test('model suggestions and placeholder follow the chosen provider or the server default', () => {
    assert.deepEqual(modelSuggestions(stt, ''), ['whisper-large-v3-turbo', 'whisper-large-v3']);
    assert.deepEqual(modelSuggestions(stt, 'local'), ['small', 'medium']);
    assert.deepEqual(modelSuggestions(stt, 'unknown'), []);
    assert.equal(modelPlaceholder(stt, ''), 'Default: whisper-large-v3-turbo');
    assert.equal(modelPlaceholder(stt, 'openai'), 'Default: gpt-transcribe');
    assert.equal(customModelAllowed(stt, 'local'), false);
    assert.equal(customModelAllowed(stt, ''), true);
});

test('only filled choices are appended to the upload', () => {
    const body = appendAiChoice(new FormData(), { ...emptyAiChoice(), stt_provider: 'local', stt_model: ' medium ', llm_model: '   ' });
    assert.deepEqual([...body.entries()], [['stt_provider', 'local'], ['stt_model', 'medium']]);
    assert.deepEqual([...appendAiChoice(new FormData(), undefined).entries()], []);
});

test('summary describes the provider and model used for a job', () => {
    assert.equal(
        aiChoiceSummary({ stt: { provider: 'groq', model: 'whisper-large-v3-turbo' }, llm: { provider: 'ollama', model: null } }),
        'STT: groq · whisper-large-v3-turbo, LLM: ollama',
    );
    assert.equal(aiChoiceSummary(null), '');
});
