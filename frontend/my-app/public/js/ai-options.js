/**
 * Pilihan provider/model STT dan LLM per unggahan audio.
 * Data berasal dari GET /api/ai/providers di backend: {stt, llm}, masing-masing
 * {default: {provider, model} | null, fallback, providers: [{id, label, local,
 * available, default_model, models, custom_model_allowed}]}.
 */

export const AI_CHOICE_FIELDS = ['stt_provider', 'stt_model', 'llm_provider', 'llm_model'];

export const emptyAiChoice = () => Object.fromEntries(AI_CHOICE_FIELDS.map(field => [field, '']));

const findProvider = (group, id) => group?.providers?.find(provider => provider.id === id) ?? null;

/** Teks singkat "Label · model". */
function describe(group, selection) {
    if (!selection) return null;
    const provider = findProvider(group, selection.provider);
    return (provider?.label ?? selection.provider) + ' · ' + selection.model;
}

/**
 * Opsi <select> provider. Opsi pertama (nilai kosong) = default server.
 * Provider yang belum siap (API key kosong, Ollama mati) tampil tetapi tidak bisa dipilih.
 */
export function providerOptions(group) {
    const fallback = describe(group, group?.default);
    const options = [{ value: '', label: fallback ? 'Default server (' + fallback + ')' : 'Default server', disabled: false }];
    for (const provider of group?.providers ?? []) {
        const notes = [provider.local ? 'lokal' : null, provider.available ? null : 'belum siap'].filter(Boolean);
        options.push({
            value: provider.id,
            label: provider.label + (notes.length ? ' (' + notes.join(', ') + ')' : ''),
            disabled: !provider.available,
        });
    }
    return options;
}

/** Saran model untuk provider terpilih (atau provider default bila kosong). */
export function modelSuggestions(group, providerId) {
    const provider = findProvider(group, providerId || group?.default?.provider);
    return provider?.models ?? [];
}

/** Provider ini menerima nama model bebas (true) atau hanya dari daftar (false). */
export function customModelAllowed(group, providerId) {
    const provider = findProvider(group, providerId || group?.default?.provider);
    return provider?.custom_model_allowed ?? true;
}

/** Placeholder kolom model: model yang dipakai bila kolom dikosongkan. */
export function modelPlaceholder(group, providerId) {
    if (!providerId) return group?.default ? 'Default: ' + group.default.model : 'Default server';
    const provider = findProvider(group, providerId);
    return provider?.default_model ? 'Default: ' + provider.default_model : 'Default provider';
}

/** Isi FormData unggahan dengan pilihan yang terisi saja; kosong = default layanan AI. */
export function appendAiChoice(body, choice) {
    for (const field of AI_CHOICE_FIELDS) {
        const value = String(choice?.[field] ?? '').trim();
        if (value) body.append(field, value);
    }
    return body;
}

/** Ringkasan "STT: groq · whisper-large-v3-turbo, LLM: ollama · qwen3:4b" dari audio_job.ai. */
export function aiChoiceSummary(ai) {
    const parts = [];
    for (const [kind, label] of [['stt', 'STT'], ['llm', 'LLM']]) {
        const selection = ai?.[kind];
        if (selection?.provider) parts.push(label + ': ' + selection.provider + (selection.model ? ' · ' + selection.model : ''));
    }
    return parts.join(', ');
}
