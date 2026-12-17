{{-- Pilihan model STT dan LLM untuk unggahan audio berikutnya. Default terpilih otomatis; hanya model dari API key pengguna dan model lokal terpasang yang muncul. --}}
<details x-data="nomeAiPicker" :open="Boolean(notice)" class="rounded-2xl border border-[#d9d9d9] px-5 py-4 text-sm" data-testid="ai-options">
    <summary class="cursor-pointer font-semibold text-black/80">
        Pengaturan AI (opsional)
        <span x-show="isCustomized" class="font-normal text-[#ff5347]">· disesuaikan</span>
        <span x-show="notice" class="font-normal text-amber-700">· perlu disiapkan</span>
    </summary>
    <div class="pt-4 space-y-5">
        <p class="text-xs text-black/55">Model default sudah dipilih. Daftar hanya berisi model dari API key Anda dan model lokal yang sudah diunduh; ketik untuk mencari.</p>
        <p x-show="loading" class="text-xs text-black/45">Memuat daftar model...</p>
        <p x-show="error" x-text="error" role="alert" class="text-xs text-red-700"></p>
        <div x-show="notice" x-cloak role="alert" data-testid="ai-setup-notice" class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-xs text-amber-900 space-y-1">
            <p x-text="notice"></p>
            <a href="{{ route('settings') }}#ai" class="font-semibold underline">Buka Pengaturan AI</a>
        </div>
        <template x-for="warning in warnings" :key="warning">
            <p class="text-xs text-amber-800" x-text="warning"></p>
        </template>
        @foreach (['stt' => 'Transkripsi (STT)', 'llm' => 'Pembuat notulen (LLM)'] as $kind => $title)
            <div x-data="nomeModelPicker('{{ $kind }}')" class="relative space-y-1" @click.outside="close()" @keydown.escape.stop="close()" data-testid="ai-picker-{{ $kind }}">
                <span id="nome-ai-{{ $kind }}-label" class="block text-[12px] font-bold text-black/45 uppercase tracking-wider">{{ $title }}</span>
                <button type="button" x-ref="button" @click="toggle()" :disabled="!entries.length"
                        aria-haspopup="listbox" :aria-expanded="open" aria-labelledby="nome-ai-{{ $kind }}-label"
                        class="flex w-full items-center justify-between gap-3 border-b border-[#d9d9d9] bg-transparent py-2 text-left focus:border-black focus:outline-none disabled:cursor-not-allowed disabled:text-black/40">
                    <span class="truncate">
                        <span x-text="label"></span>
                        <span x-show="isDefault" class="text-xs text-black/45">(default)</span>
                    </span>
                    <span aria-hidden="true" class="text-black/40">▾</span>
                </button>
                <div x-show="open" x-cloak x-transition.opacity class="absolute z-30 mt-1 w-full rounded-xl border border-[#d9d9d9] bg-white shadow-lg">
                    <div class="border-b border-[#d9d9d9]/70 p-2">
                        <input type="search" x-ref="search" x-model="query" @input="active = 0"
                               @keydown.arrow-down.prevent="move(1)" @keydown.arrow-up.prevent="move(-1)" @keydown.enter.prevent="pickActive()"
                               placeholder="Cari model atau provider..." autocomplete="off" aria-label="Cari model {{ $title }}"
                               class="block w-full rounded-lg bg-[#F8F7F3] px-3 py-2 text-sm focus:outline-none">
                    </div>
                    <ul x-ref="list" role="listbox" aria-labelledby="nome-ai-{{ $kind }}-label" class="max-h-72 overflow-y-auto py-1">
                        <template x-for="(entry, index) in results.items" :key="entry.key">
                            <li>
                                <p x-show="showHeader(index)" class="px-3 pt-2 pb-1 text-[11px] font-bold uppercase tracking-wider text-black/40"
                                   x-text="entry.providerLabel + (entry.local ? ' · lokal' : '')"></p>
                                <button type="button" role="option" @click="pick(entry)" @mouseenter="active = index"
                                        :aria-selected="isSelected(entry)" :data-active="active === index"
                                        :class="active === index ? 'bg-[#F8F7F3]' : ''"
                                        class="flex w-full items-center justify-between gap-3 px-3 py-1.5 text-left">
                                    <span class="truncate" :class="isSelected(entry) ? 'font-semibold' : ''" x-text="entry.model"></span>
                                    <span class="shrink-0 text-[11px] text-black/45">
                                        <span x-show="entry.isDefault">default</span>
                                        <span x-show="isSelected(entry)" aria-hidden="true">✓</span>
                                    </span>
                                </button>
                            </li>
                        </template>
                    </ul>
                    <p x-show="!results.items.length" class="px-3 py-3 text-xs text-black/50">Tidak ada model yang cocok.</p>
                    <p x-show="results.total > results.items.length" class="border-t border-[#d9d9d9]/70 px-3 py-2 text-[11px] text-black/45"
                       x-text="'Menampilkan ' + results.items.length + ' dari ' + results.total + ' model. Ketik untuk mempersempit.'"></p>
                </div>
                <p x-show="group && !entries.length" x-text="group?.message" class="text-xs text-amber-800"></p>
                <p x-show="fallbackText('{{ $kind }}')" x-text="fallbackText('{{ $kind }}')" class="text-xs text-black/45"></p>
            </div>
        @endforeach
        <button type="button" x-show="isCustomized" @click="reset()" class="text-xs underline text-black/60 hover:text-black">Kembali ke model default</button>
    </div>
</details>
