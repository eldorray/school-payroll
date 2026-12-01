<?php

declare(strict_types=1);

namespace App\Services;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * Membaca foto/PDF rekap absensi menjadi data terstruktur lewat Claude.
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
        $apiKey = config('services.anthropic.key');
        if (! $apiKey) {
            throw new RuntimeException('ANTHROPIC_API_KEY belum diisi di file .env.');
        }

        $mime = (string) $file->getMimeType();
        $source = ['type' => 'base64', 'mediaType' => $mime, 'data' => base64_encode($file->getContent())];

        try {
            $message = (new Client(apiKey: $apiKey))->beta->messages->create(
                maxTokens: 16000,
                model: config('services.anthropic.model'),
                messages: [[
                    'role' => 'user',
                    'content' => [
                        ['type' => $mime === 'application/pdf' ? 'document' : 'image', 'source' => $source],
                        ['type' => 'text', 'text' => self::PROMPT],
                    ],
                ]],
                outputConfig: ['format' => ['type' => 'json_schema', 'schema' => self::SCHEMA]],
                betas: ['server-side-fallback-2026-07-01'],
                fallbacks: 'default',
                requestOptions: ['timeout' => 120.0],
            );
        } catch (AuthenticationException) {
            throw new RuntimeException('API key Anthropic ditolak. Periksa ANTHROPIC_API_KEY di file .env.');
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
                    $data = json_decode($block->text, true);
                    if (is_array($data)) {
                        return $data;
                    }
                }
            }
        }

        throw new RuntimeException('File tidak terbaca sebagai rekap absensi. Coba foto yang lebih jelas.');
    }
}
