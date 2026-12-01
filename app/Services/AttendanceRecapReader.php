<?php

declare(strict_types=1);

namespace App\Services;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use App\Models\AiSetting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Membaca foto/PDF rekap absensi menjadi data terstruktur lewat provider AI yang dipilih
 * di menu Pengaturan AI (Claude, atau provider custom kompatibel OpenAI).
 * Pesan RuntimeException ditulis untuk ditampilkan langsung ke pengguna.
 */
class AttendanceRecapReader
{
    private const PROMPT = <<<'TXT'
        Ini rekap absensi guru/staf sekolah untuk penggajian. Salin isinya apa adanya, jangan menebak.

        - teachers: satu entri per baris tabel guru. name = nama persis seperti tertulis (termasuk gelar).
          days = jumlah kehadiran (hari). late_deduction = nominal potongan keterlambatan dalam rupiah
          sebagai bilangan bulat ("Rp 10.000,00" menjadi 10000); 0 bila kosong, "—", atau kolomnya tidak ada.
        - extracurriculars: baris kegiatan ekskul di luar tabel guru (mis. "PRAMUKA 4"). volume = angkanya.
          Kosongkan bila tidak ada.
        - month (1-12) dan year: periode yang tertulis di judul. 0 bila tidak tertulis
          (tahun pelajaran seperti "2026/2027" bukan periode bulan, isi 0).
        - Abaikan baris total/jumlah.
        TXT;

    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'month' => ['type' => 'integer'],
            'year' => ['type' => 'integer'],
            'teachers' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string'],
                        'days' => ['type' => 'integer'],
                        'late_deduction' => ['type' => 'integer'],
                    ],
                    'required' => ['name', 'days', 'late_deduction'],
                    'additionalProperties' => false,
                ],
            ],
            'extracurriculars' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string'],
                        'volume' => ['type' => 'integer'],
                    ],
                    'required' => ['name', 'volume'],
                    'additionalProperties' => false,
                ],
            ],
        ],
        'required' => ['month', 'year', 'teachers', 'extracurriculars'],
        'additionalProperties' => false,
    ];

    /**
     * @return array{month: int, year: int, teachers: list<array{name: string, days: int, late_deduction: int}>, extracurriculars: list<array{name: string, volume: int}>}
     */
    public function read(UploadedFile $file): array
    {
        $setting = AiSetting::current();
        if (blank($setting->api_key) || blank($setting->model)) {
            throw new RuntimeException('AI belum diatur. Isi provider, model, dan API key di menu Pengaturan AI.');
        }

        $mime = (string) $file->getMimeType();
        $data = base64_encode($file->getContent());

        $text = $setting->provider === 'custom'
            ? $this->askCustom($setting, $mime, $data)
            : $this->askAnthropic($setting, $mime, $data);

        // Provider custom bisa membungkus JSON dengan teks/pagar kode dan tidak selalu patuh skema,
        // jadi ambil objek JSON-nya saja lalu rapikan bentuknya di sini.
        preg_match('/\{.*\}/s', (string) $text, $json);
        $recap = json_decode($json[0] ?? '', true);
        if (! is_array($recap) || ! is_array($recap['teachers'] ?? null)) {
            throw new RuntimeException('File tidak terbaca sebagai rekap absensi. Coba foto yang lebih jelas.');
        }

        $rows = fn (mixed $list): array => array_values(array_filter(
            is_array($list) ? $list : [],
            fn (mixed $row): bool => is_array($row) && is_string($row['name'] ?? null),
        ));

        return [
            'month' => (int) ($recap['month'] ?? 0),
            'year' => (int) ($recap['year'] ?? 0),
            'teachers' => array_map(fn (array $row): array => [
                'name' => $row['name'],
                'days' => (int) ($row['days'] ?? 0),
                'late_deduction' => (int) ($row['late_deduction'] ?? 0),
            ], $rows($recap['teachers'])),
            'extracurriculars' => array_map(fn (array $row): array => [
                'name' => $row['name'],
                'volume' => (int) ($row['volume'] ?? 0),
            ], $rows($recap['extracurriculars'] ?? [])),
        ];
    }

    private function askAnthropic(AiSetting $setting, string $mime, string $data): ?string
    {
        try {
            $message = (new Client(apiKey: $setting->api_key))->beta->messages->create(
                maxTokens: 16000,
                model: $setting->model,
                messages: [[
                    'role' => 'user',
                    'content' => [
                        [
                            'type' => $mime === 'application/pdf' ? 'document' : 'image',
                            'source' => ['type' => 'base64', 'mediaType' => $mime, 'data' => $data],
                        ],
                        ['type' => 'text', 'text' => self::PROMPT],
                    ],
                ]],
                outputConfig: ['format' => ['type' => 'json_schema', 'schema' => self::SCHEMA]],
                betas: ['server-side-fallback-2026-07-01'],
                fallbacks: 'default',
                requestOptions: ['timeout' => 120.0],
            );
        } catch (AuthenticationException) {
            throw new RuntimeException('API key Anthropic ditolak. Periksa di menu Pengaturan AI.');
        } catch (APIStatusException $e) {
            report($e);
            throw new RuntimeException("Layanan pembaca rekap menolak permintaan (kode {$e->status}). Coba lagi.");
        } catch (APIConnectionException $e) {
            report($e);
            throw new RuntimeException('Tidak bisa terhubung ke layanan pembaca rekap. Coba lagi.');
        }

        if ($message->stopReason === 'end_turn') {
            foreach ($message->content as $block) {
                if ($block->type === 'text') {
                    return $block->text;
                }
            }
        }

        return null;
    }

    /**
     * Provider custom = endpoint chat completions gaya OpenAI (OpenAI, OpenRouter, Gemini, dll).
     * ponytail: PDF dikirim sebagai bagian "file", yang tidak didukung semua provider; foto selalu bisa.
     */
    private function askCustom(AiSetting $setting, string $mime, string $data): ?string
    {
        $filePart = $mime === 'application/pdf'
            ? ['type' => 'file', 'file' => ['filename' => 'rekap.pdf', 'file_data' => "data:$mime;base64,$data"]]
            : ['type' => 'image_url', 'image_url' => ['url' => "data:$mime;base64,$data"]];

        try {
            $response = Http::withToken((string) $setting->api_key)->timeout(120)
                ->post(rtrim((string) $setting->base_url, '/').'/chat/completions', [
                    'model' => $setting->model,
                    'messages' => [[
                        'role' => 'user',
                        'content' => [$filePart, ['type' => 'text', 'text' => self::PROMPT]],
                    ]],
                    'response_format' => [
                        'type' => 'json_schema',
                        'json_schema' => ['name' => 'rekap_absensi', 'strict' => true, 'schema' => self::SCHEMA],
                    ],
                ]);
        } catch (ConnectionException $e) {
            report($e);
            throw new RuntimeException('Tidak bisa terhubung ke provider AI. Periksa Base URL di menu Pengaturan AI.');
        }

        if ($response->failed()) {
            $reason = Str::limit((string) ($response->json('error.message') ?? $response->body()), 200);
            throw new RuntimeException("Provider AI menolak permintaan (kode {$response->status()}): $reason");
        }

        $content = $response->json('choices.0.message.content');

        return is_string($content) ? $content : null;
    }
}
