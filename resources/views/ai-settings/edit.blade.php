@extends('layouts.app')

@section('title', 'Pengaturan AI')

@section('content')
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-[hsl(var(--foreground))]">Pengaturan AI</h1>
        <p class="text-sm text-[hsl(var(--muted-foreground))] mt-1">Provider AI yang membaca foto/PDF rekap absensi. Berlaku untuk semua unit.</p>
    </div>

    <x-ui.card class="max-w-2xl">
        <form method="POST" action="{{ route('ai-settings.update') }}" x-data="{ provider: @js(old('provider', $setting->provider)) }">
            @csrf
            @method('PATCH')

            <div class="space-y-5">
                <div class="space-y-2">
                    <label for="provider" class="text-sm font-medium text-[hsl(var(--foreground))]">Provider</label>
                    <select id="provider" name="provider" x-model="provider" class="input cursor-pointer" required>
                        @foreach (\App\Models\AiSetting::PROVIDERS as $value => $label)
                            <option value="{{ $value }}" @selected(old('provider', $setting->provider) === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <p class="text-xs text-[hsl(var(--muted-foreground))]" x-show="provider === 'custom'" x-cloak>
                        Untuk layanan dengan API gaya OpenAI (OpenAI, OpenRouter, Gemini, dan sejenisnya).
                        Pakai model yang bisa membaca gambar; upload PDF tidak didukung semua provider.
                    </p>
                </div>

                <div x-show="provider === 'custom'" x-cloak>
                    <x-ui.input id="base_url" name="base_url" type="url" label="Base URL"
                        :value="old('base_url', $setting->base_url)" :error="$errors->first('base_url')"
                        placeholder="https://openrouter.ai/api/v1" />
                    <p class="text-xs text-[hsl(var(--muted-foreground))] mt-1">
                        Alamat sebelum <code>/chat/completions</code>, wajib https. Contoh: <code>https://api.openai.com/v1</code>,
                        <code>https://openrouter.ai/api/v1</code>, <code>https://generativelanguage.googleapis.com/v1beta/openai</code>.
                    </p>
                </div>

                <div>
                    <x-ui.input id="model" name="model" label="Model" :value="old('model', $setting->model)"
                        :error="$errors->first('model')" placeholder="claude-opus-5-5" required />
                    <p class="text-xs text-[hsl(var(--muted-foreground))] mt-1">ID model persis seperti di dokumentasi provider.</p>
                </div>

                <div>
                    {{-- Nilai key tidak pernah ditampilkan kembali. --}}
                    <x-ui.input id="api_key" name="api_key" type="password" label="API Key" autocomplete="off"
                        :error="$errors->first('api_key')"
                        :placeholder="$hasKey ? '•••••••• (tersimpan — kosongkan bila tidak diganti)' : 'Tempel API key di sini'" />
                    <p class="text-xs text-[hsl(var(--muted-foreground))] mt-1">
                        Disimpan terenkripsi. Wajib diisi ulang bila provider diganti.
                    </p>
                </div>
            </div>

            <div class="flex items-center gap-3 mt-6 pt-6 border-t border-[hsl(var(--border))]">
                <x-ui.button type="submit">Simpan Pengaturan</x-ui.button>
            </div>
        </form>
    </x-ui.card>
@endsection
