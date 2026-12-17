{{-- Pilihan provider/model STT dan LLM untuk unggahan audio berikutnya. Kosong = pengaturan server. --}}
<details x-data="nomeAiPicker" class="rounded-2xl border border-[#d9d9d9] px-5 py-4 text-sm" data-testid="ai-options">
    <summary class="cursor-pointer font-semibold text-black/80">
        Pengaturan AI (opsional)
        <span x-show="isCustomized" class="font-normal text-[#ff5347]">· disesuaikan</span>
    </summary>
    <div class="pt-4 space-y-5">
        <p class="text-xs text-black/55">Biarkan kosong untuk memakai pengaturan server. Nama model boleh diketik sendiri bila tidak ada di daftar.</p>
        <p x-show="loading" class="text-xs text-black/45">Memuat daftar model...</p>
        <p x-show="error" x-text="error" role="alert" class="text-xs text-red-700"></p>
        @foreach (['stt' => 'Transkripsi (STT)', 'llm' => 'Pembuat notulen (LLM)'] as $kind => $title)
            <fieldset class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <legend class="text-[12px] font-bold text-black/45 uppercase tracking-wider mb-2">{{ $title }}</legend>
                <label class="block space-y-1">
                    <span class="text-black/70">Provider</span>
                    <select x-model="choice.{{ $kind }}_provider" @change="providerChanged('{{ $kind }}')" name="{{ $kind }}_provider"
                            class="block w-full border-b border-[#d9d9d9] bg-transparent py-2 focus:border-black focus:outline-none">
                        <template x-for="option in options('{{ $kind }}')" :key="option.value">
                            <option :value="option.value" :disabled="option.disabled" x-text="option.label"></option>
                        </template>
                    </select>
                </label>
                <label class="block space-y-1">
                    <span class="text-black/70">Model</span>
                    <template x-if="customAllowed('{{ $kind }}')">
                        <input type="text" x-model.trim="choice.{{ $kind }}_model" name="{{ $kind }}_model" list="nome-ai-{{ $kind }}-models"
                               :placeholder="placeholder('{{ $kind }}')" maxlength="200" autocomplete="off"
                               class="block w-full border-b border-[#d9d9d9] bg-transparent py-2 focus:border-black focus:outline-none">
                    </template>
                    <template x-if="!customAllowed('{{ $kind }}')">
                        <select x-model="choice.{{ $kind }}_model" name="{{ $kind }}_model"
                                class="block w-full border-b border-[#d9d9d9] bg-transparent py-2 focus:border-black focus:outline-none">
                            <option value="" x-text="placeholder('{{ $kind }}')"></option>
                            <template x-for="model in models('{{ $kind }}')" :key="model">
                                <option :value="model" x-text="model"></option>
                            </template>
                        </select>
                    </template>
                    <datalist id="nome-ai-{{ $kind }}-models">
                        <template x-for="model in models('{{ $kind }}')" :key="model">
                            <option :value="model"></option>
                        </template>
                    </datalist>
                </label>
                <p x-show="fallbackText('{{ $kind }}')" x-text="fallbackText('{{ $kind }}')" class="sm:col-span-2 text-xs text-black/45"></p>
            </fieldset>
        @endforeach
        <button type="button" x-show="isCustomized" @click="reset()" class="text-xs underline text-black/60 hover:text-black">Kembali ke pengaturan server</button>
    </div>
</details>
