/**
 * Pilihan provider/model STT dan LLM per unggahan audio.
 * Data berasal dari GET /api/ai/providers di backend: {stt, llm, keys}. Tiap
 * kelompok: {default: {provider, model} | null, fallback, ready, message,
 * providers: [{id, label, local, available, default_model, models,
 * key_source, models_source, error}]}. Hanya provider `available` (punya API
 * key yang diterima, atau model lokal terpasang) yang muncul di pilihan.
 */

export const AI_CHOICE_FIELDS = ['stt_provider', 'stt_model', 'llm_provider', 'llm_model'];
export const AI_KINDS = ['stt', 'llm'];

export const emptyAiChoice = () => Object.fromEntries(AI_CHOICE_FIELDS.map(field => [field, '']));

const findProvider = (group, id) => group?.providers?.find(provider => provider.id === id) ?? null;
const sameSelection = (a, b) => Boolean(a && b) && a.provider === b.provider && a.model === b.model;

/**
 * Semua model yang bisa dipilih, dikelompokkan per provider yang tersedia.
 * Model default grup (bila ada) ditandai `isDefault`.
 */
export function modelEntries(group) {
    const entries = [];
    for (const provider of group?.providers ?? []) {
        if (!provider.available) continue;
        for (const model of provider.models ?? []) {
            entries.push({
                key: provider.id + '\u0000' + model,
                provider: provider.id,
                providerLabel: provider.label ?? provider.id,
                model,
                local: Boolean(provider.local),
                isDefault: sameSelection(group?.default, { provider: provider.id, model }),
                isProviderDefault: provider.default_model === model,
            });
        }
    }
    return entries;
}

/**
 * Cari model: setiap kata kueri harus muncul di nama model atau nama provider.
 * Hasil dibatasi `limit` agar daftar panjang (mis. OpenRouter) tetap ringan.
 */
export function searchEntries(entries, query = '', limit = 150) {
    const words = String(query).toLowerCase().split(/\s+/).filter(Boolean);
    const matches = words.length
        ? entries.filter(entry => {
            const haystack = (entry.model + ' ' + entry.providerLabel + ' ' + entry.provider).toLowerCase();
            return words.every(word => haystack.includes(word));
        })
        : entries;
    return { items: matches.slice(0, limit), total: matches.length };
}

/** Pilihan yang berlaku untuk satu kind: pilihan pengguna, atau default grup. */
export function effectiveChoice(group, choice, kind) {
    const provider = choice?.[kind + '_provider'] ?? '';
    const model = choice?.[kind + '_model'] ?? '';
    if (provider) return { provider, model: model || findProvider(group, provider)?.default_model || '' };
    return group?.default ? { ...group.default } : null;
}

/** Teks tombol pilihan: "Google Gemini · gemini-3.8-flash". */
export function choiceLabel(group, selection) {
    if (!selection) return '';
    const provider = findProvider(group, selection.provider);
    return (provider?.label ?? selection.provider) + ' · ' + selection.model;
}

/**
 * Isi FormData unggahan. Bila daftar provider sudah dimuat, provider/model yang
 * berlaku (termasuk default yang tampil di layar) dikirim eksplisit agar yang
 * diproses sama dengan yang dilihat pengguna. Tanpa daftar, hanya isian pengguna.
 */
export function appendAiChoice(body, choice, groups = null) {
    for (const kind of AI_KINDS) {
        const selection = groups?.[kind] ? effectiveChoice(groups[kind], choice, kind) : {
            provider: String(choice?.[kind + '_provider'] ?? '').trim(),
            model: String(choice?.[kind + '_model'] ?? '').trim(),
        };
        if (selection?.provider) body.append(kind + '_provider', selection.provider);
        if (selection?.provider && selection.model) body.append(kind + '_model', selection.model);
    }
    return body;
}

/**
 * Pesan bila STT atau LLM belum punya model yang bisa dipakai (belum ada API key
 * dan belum ada model lokal). Kosong bila keduanya siap atau data belum dimuat.
 */
export function setupNotice(groups) {
    if (!groups) return '';
    const missing = AI_KINDS.filter(kind => groups[kind] && !(groups[kind].ready ?? groups[kind].default));
    if (!missing.length) return '';
    const names = missing.map(kind => (kind === 'stt' ? 'transkripsi (STT)' : 'pembuat notulen (LLM)')).join(' dan ');
    return 'Belum ada model ' + names + ' yang bisa dipakai. Masukkan minimal 1 API key '
        + '(Gemini, OpenAI, Claude, Groq, atau OpenRouter) atau unduh model STT dan LLM lokal di Pengaturan.';
}

/**
 * Peringatan untuk key milik pengguna yang bermasalah (ditolak, daftar model gagal
 * diambil). Masalah key server tidak ditampilkan karena pengguna tidak bisa memperbaikinya.
 */
export function providerWarnings(group) {
    return (group?.providers ?? []).filter(provider => provider.error && provider.key_source === 'user')
        .map(provider => provider.label + ': ' + provider.error);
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

/** Status API key untuk halaman Pengaturan. */
export function keyStatus(key, catalogKey) {
    if (key?.has_key) {
        if (catalogKey?.valid === false) return { tone: 'error', text: 'Tersimpan ••••' + key.hint + ' · ditolak provider' };
        return { tone: 'ok', text: 'Tersimpan ••••' + key.hint + (catalogKey?.valid ? ' · aktif' : '') };
    }
    if (catalogKey?.source === 'server') return { tone: 'muted', text: 'Belum diisi · memakai key server' };
    return { tone: 'muted', text: 'Belum diisi' };
}

/** "1,6 GB" / "485 MB". */
export function formatSize(mb) {
    if (!mb) return '';
    return mb >= 1000 ? (mb / 1000).toFixed(1).replace('.', ',') + ' GB' : mb + ' MB';
}
