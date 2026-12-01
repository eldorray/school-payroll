<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AiSetting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AiSettingController extends Controller
{
    public function edit(): View
    {
        $setting = AiSetting::current();

        // API key tidak pernah dikirim ke halaman, hanya status ada/tidaknya.
        return view('ai-settings.edit', ['setting' => $setting, 'hasKey' => filled($setting->api_key)]);
    }

    public function update(Request $request): RedirectResponse
    {
        $setting = AiSetting::current();

        $validated = $request->validate([
            'provider' => ['required', Rule::in(array_keys(AiSetting::PROVIDERS))],
            // https wajib: API key dan data rekap dikirim ke alamat ini.
            'base_url' => ['nullable', 'required_if:provider,custom', 'url:https', 'max:255'],
            'model' => ['required', 'string', 'max:100'],
            // Kosong = tetap pakai key tersimpan, kecuali belum ada atau provider diganti.
            'api_key' => [
                Rule::requiredIf(blank($setting->api_key) || $request->input('provider') !== $setting->provider),
                'nullable', 'string', 'max:500',
            ],
        ], [
            'api_key.required' => 'API key wajib diisi saat pertama kali atau saat mengganti provider.',
            'base_url.required_if' => 'Base URL wajib diisi untuk provider custom.',
            'base_url.url' => 'Base URL harus berupa alamat https yang valid.',
        ]);

        if (blank($validated['api_key'] ?? null)) {
            unset($validated['api_key']);
        }
        if ($validated['provider'] !== 'custom') {
            $validated['base_url'] = null;
        }

        $setting->fill($validated)->save();

        return redirect()->route('ai-settings.edit')->with('success', 'Pengaturan AI disimpan.');
    }
}
