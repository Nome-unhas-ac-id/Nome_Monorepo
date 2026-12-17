@extends('layouts.app')
@section('content')
<div class="max-w-3xl mx-auto space-y-8 pt-6 pb-20">
    <h1 class="text-4xl sm:text-5xl font-black tracking-tighter">Pengaturan Akun.</h1>
    <div x-show="isLoggedIn" x-cloak class="bg-white border border-[#d9d9d9] rounded-3xl p-8 space-y-6">
        <h2 class="font-bold text-xl">Profil Pengguna</h2>
        <dl class="grid grid-cols-3 gap-4 text-sm"><dt>Nama</dt><dd class="col-span-2" x-text="user?.name"></dd><dt>Email</dt><dd class="col-span-2" x-text="user?.email"></dd></dl>
        <p class="text-sm text-black/55">Untuk memperbarui identitas atau kata sandi, hubungi pengelola akun.</p>
        <p class="text-sm text-black/55">Memo tersimpan di akun Anda. Sesi login disimpan pada tab ini dan berakhir paling lambat setelah tujuh hari.</p>
        <button type="button" @click="logout()" class="rounded-full border border-red-200 px-6 py-2.5 text-red-700 text-sm">Keluar dari Akun</button>
    </div>
    <section id="ai" x-show="isLoggedIn" x-cloak x-data="nomeAiSettings" data-testid="ai-settings" class="bg-white border border-[#d9d9d9] rounded-3xl p-8 space-y-8">
        <div class="space-y-2">
            <h2 class="font-bold text-xl">Model AI</h2>
            <p class="text-sm text-black/55">Isi minimal 1 API key atau unduh model lokal agar audio bisa ditranskripsi (STT) dan dibuatkan notulen (LLM). Model yang muncul saat mengunggah audio hanya model dari key Anda dan model lokal yang sudah terpasang.</p>
        </div>
        <p x-show="loading" class="text-sm text-black/45">Memuat pengaturan AI...</p>
        <p x-show="error" x-text="error" role="alert" class="text-sm text-red-700"></p>
        <div x-show="notice" role="alert" data-testid="ai-setup-notice" class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900" x-text="notice"></div>

        <div class="space-y-4">
            <h3 class="text-[12px] font-bold text-black/45 uppercase tracking-wider">API key</h3>
            <p class="text-xs text-black/55">Key disimpan terenkripsi di server dan tidak pernah ditampilkan lagi; hanya 4 karakter terakhir yang terlihat. Key diperiksa ke provider sebelum disimpan.</p>
            <template x-for="key in keys" :key="key.provider">
                <div class="border-t border-[#d9d9d9]/70 pt-4 space-y-2">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <div>
                            <p class="font-semibold" x-text="key.label"></p>
                            <p class="text-xs text-black/45" x-text="kindsLabel(key)"></p>
                        </div>
                        <p class="text-xs" :class="{ 'text-green-700': status(key).tone === 'ok', 'text-red-700': status(key).tone === 'error', 'text-black/45': status(key).tone === 'muted' }" x-text="status(key).text"></p>
                    </div>
                    <form class="flex flex-wrap gap-2" @submit.prevent="saveKey(key.provider)">
                        <input type="password" x-model="drafts[key.provider]" autocomplete="off" spellcheck="false" maxlength="500"
                               :placeholder="key.has_key ? 'Ganti API key ' + key.label : 'Tempel API key ' + key.label"
                               :aria-label="'API key ' + key.label"
                               class="min-w-0 flex-1 border-b border-[#d9d9d9] bg-transparent py-2 text-sm focus:border-black focus:outline-none">
                        <button type="submit" :disabled="busy[key.provider] || !String(drafts[key.provider] ?? '').trim()"
                                class="rounded-full bg-black px-5 py-2 text-sm text-white disabled:opacity-40"
                                x-text="busy[key.provider] ? 'Memeriksa...' : 'Simpan'"></button>
                        <button type="button" x-show="key.has_key" @click="removeKey(key.provider)" :disabled="busy[key.provider]"
                                class="rounded-full border border-red-200 px-5 py-2 text-sm text-red-700 disabled:opacity-40">Hapus</button>
                    </form>
                    <p x-show="messages[key.provider]" x-text="messages[key.provider]?.text" role="status"
                       :class="{ 'text-green-700': messages[key.provider]?.tone === 'ok', 'text-amber-800': messages[key.provider]?.tone === 'warn', 'text-red-700': messages[key.provider]?.tone === 'error' }"
                       class="text-xs"></p>
                </div>
            </template>
        </div>

        <div class="space-y-4">
            <h3 class="text-[12px] font-bold text-black/45 uppercase tracking-wider">Model lokal (di server, tanpa API key)</h3>
            <p class="text-xs text-black/55">Model lokal berjalan di server AI tanpa biaya API, tetapi lebih lambat. Unduhan berjalan di latar belakang dan bisa memakan waktu beberapa menit.</p>
            <p x-show="localError" x-text="localError" role="alert" class="text-sm text-red-700"></p>
            @foreach (['stt' => 'Transkripsi (Whisper)', 'llm' => 'Pembuat notulen (Ollama)'] as $kind => $title)
                <div class="space-y-2" data-testid="local-models-{{ $kind }}">
                    <p class="font-semibold">{{ $title }}</p>
                    @if ($kind === 'llm')
                        <p x-show="local && !local.llm.online" class="text-xs text-amber-800">Ollama belum berjalan di server AI, jadi model LLM lokal belum bisa diunduh. Minta pengelola server menjalankannya (docker compose --profile local up -d).</p>
                    @endif
                    <ul class="divide-y divide-[#d9d9d9]/60 text-sm">
                        <template x-for="model in local?.{{ $kind }}.models ?? []" :key="model.id">
                            <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                                <span>
                                    <span class="font-mono" x-text="model.id"></span>
                                    <span x-show="model.size_mb" class="text-xs text-black/45" x-text="'± ' + size(model.size_mb)"></span>
                                </span>
                                <span class="text-xs">
                                    <span x-show="model.status === 'installed'" class="text-green-700">Terpasang</span>
                                    <span x-show="model.status === 'downloading'" class="text-black/60"
                                          x-text="'Mengunduh' + (model.progress !== null ? ' ' + Math.round(model.progress * 100) + '%' : '...')"></span>
                                    <span x-show="model.status === 'failed'" class="text-red-700" x-text="'Gagal: ' + model.error"></span>
                                    <button type="button" x-show="['not_installed', 'failed'].includes(model.status) && model.downloadable"
                                            @click="download('{{ $kind }}', model.id)"
                                            :disabled="busy['{{ $kind }}:' + model.id]{{ $kind === 'llm' ? ' || !local.llm.online' : '' }}"
                                            class="ml-2 rounded-full border border-black/20 px-4 py-1.5 disabled:opacity-40"
                                            x-text="model.status === 'failed' ? 'Coba lagi' : 'Unduh'"></button>
                                </span>
                            </li>
                        </template>
                    </ul>
                </div>
            @endforeach
        </div>
    </section>
    <p x-show="!isLoggedIn && !authLoading">Masuk untuk melihat akun. <a href="{{ route('login') }}" class="underline">Masuk ke Akun</a></p>
</div>
@endsection
