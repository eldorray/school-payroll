<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Pengaturan AI pembaca rekap absensi. Hanya ada satu baris.
 *
 * @property string $provider
 * @property ?string $base_url
 * @property ?string $api_key
 * @property ?string $model
 */
class AiSetting extends Model
{
    public const PROVIDERS = [
        'anthropic' => 'Anthropic (Claude)',
        'custom' => 'Custom (kompatibel OpenAI)',
    ];

    protected $fillable = ['provider', 'base_url', 'api_key', 'model'];

    protected $hidden = ['api_key'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['api_key' => 'encrypted'];
    }

    /**
     * Pengaturan tersimpan, atau bawaan dari .env selama belum pernah disimpan lewat panel.
     */
    public static function current(): self
    {
        return self::first() ?? new self([
            'provider' => 'anthropic',
            'api_key' => config('services.anthropic.key'),
            'model' => config('services.anthropic.model'),
        ]);
    }
}
