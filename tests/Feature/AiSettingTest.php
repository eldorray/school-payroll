<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AiSetting;
use App\Models\Unit;
use App\Models\User;
use App\Services\AttendanceRecapReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiSettingTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(): void
    {
        $unit = Unit::create(['name' => 'MI Test', 'code' => 'MI']);
        $this->actingAs(User::factory()->create())->withSession(['unit_id' => $unit->id]);
    }

    public function test_guest_cannot_open_or_change_ai_settings(): void
    {
        $this->get(route('ai-settings.edit'))->assertRedirect(route('login'));
        $this->patch(route('ai-settings.update'), ['provider' => 'anthropic', 'model' => 'x', 'api_key' => 'k'])
            ->assertRedirect(route('login'));
        $this->assertDatabaseCount('ai_settings', 0);
    }

    public function test_custom_provider_is_saved_with_encrypted_key_that_is_never_shown(): void
    {
        $this->signIn();

        $this->patch(route('ai-settings.update'), [
            'provider' => 'custom', 'base_url' => 'https://ai.example.com/v1', 'model' => 'vision-model', 'api_key' => 'sk-rahasia-123',
        ])->assertRedirect(route('ai-settings.edit'))->assertSessionHas('success');

        $this->assertSame('sk-rahasia-123', AiSetting::current()->api_key);
        $this->assertStringNotContainsString('sk-rahasia-123', (string) DB::table('ai_settings')->value('api_key'));

        $this->get(route('ai-settings.edit'))->assertOk()
            ->assertSee('https://ai.example.com/v1')
            ->assertDontSee('sk-rahasia-123');

        // Key kosong = tetap pakai yang tersimpan.
        $this->patch(route('ai-settings.update'), [
            'provider' => 'custom', 'base_url' => 'https://ai.example.com/v1', 'model' => 'model-baru', 'api_key' => '',
        ])->assertSessionHasNoErrors();
        $this->assertSame(['model-baru', 'sk-rahasia-123'], [AiSetting::current()->model, AiSetting::current()->api_key]);
        $this->assertDatabaseCount('ai_settings', 1);
    }

    public function test_validation_requires_https_base_url_and_a_new_key_when_provider_changes(): void
    {
        $this->signIn();
        AiSetting::create(['provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'api_key' => 'kunci-lama']);

        $this->patch(route('ai-settings.update'), ['provider' => 'custom', 'base_url' => 'http://ai.example.com/v1', 'model' => 'm', 'api_key' => 'k'])
            ->assertSessionHasErrors('base_url');
        $this->patch(route('ai-settings.update'), ['provider' => 'custom', 'model' => 'm', 'api_key' => 'k'])
            ->assertSessionHasErrors('base_url');
        $this->patch(route('ai-settings.update'), ['provider' => 'custom', 'base_url' => 'https://ai.example.com/v1', 'model' => 'm'])
            ->assertSessionHasErrors('api_key');

        $this->assertSame('anthropic', AiSetting::current()->provider);
    }

    public function test_reader_sends_recap_to_custom_provider_and_normalises_the_answer(): void
    {
        AiSetting::create(['provider' => 'custom', 'base_url' => 'https://ai.example.com/v1/', 'model' => 'vision-model', 'api_key' => 'sk-rahasia-123']);

        Http::fake(['ai.example.com/*' => Http::response(['choices' => [['message' => ['content' => <<<'TXT'
            ```json
            {"month": 11, "year": 2026, "teachers": [{"name": "Ahad, S.Pd.I", "days": "20", "late_deduction": 10000}, {"days": 3}]}
            ```
            TXT]]]])]);

        $recap = app(AttendanceRecapReader::class)->read(UploadedFile::fake()->create('rekap.png', 10, 'image/png'));

        $this->assertSame([
            'month' => 11,
            'year' => 2026,
            'teachers' => [['name' => 'Ahad, S.Pd.I', 'days' => 20, 'late_deduction' => 10000]],
            'extracurriculars' => [],
        ], $recap);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://ai.example.com/v1/chat/completions'
            && $request->hasHeader('Authorization', 'Bearer sk-rahasia-123')
            && $request['model'] === 'vision-model'
            && str_starts_with($request['messages'][0]['content'][0]['image_url']['url'], 'data:image/png;base64,'));
    }

    public function test_reader_reports_custom_provider_errors_in_plain_words(): void
    {
        AiSetting::create(['provider' => 'custom', 'base_url' => 'https://ai.example.com/v1', 'model' => 'vision-model', 'api_key' => 'salah']);
        Http::fake(['*' => Http::response(['error' => ['message' => 'Invalid API key']], 401)]);

        $this->expectExceptionMessage('Provider AI menolak permintaan (kode 401): Invalid API key');

        app(AttendanceRecapReader::class)->read(UploadedFile::fake()->create('rekap.png', 10, 'image/png'));
    }
}
