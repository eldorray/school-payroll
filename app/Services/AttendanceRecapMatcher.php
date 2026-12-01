<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Extracurricular;
use App\Models\ExtracurricularPayroll;
use App\Models\Teacher;

/**
 * Mencocokkan hasil baca rekap absensi dengan guru & ekskul satu unit,
 * menghasilkan isian awal form penggajian.
 */
class AttendanceRecapMatcher
{
    /**
     * @param  array{month?: int, year?: int, teachers?: list<array{name: string, days: int, late_deduction: int}>, extracurriculars?: list<array{name: string, volume: int}>}  $recap
     * @return array{month: ?int, year: ?int, teachers: array<int, array{days: int, late: int}>, unmatched: list<string>, ekskul: list<array{teacher_id: ?int, extracurricular_id: int, rate: float, volume: int}>, ekskul_unmatched: list<string>}
     */
    public function match(array $recap, int $unitId): array
    {
        $month = (int) ($recap['month'] ?? 0);
        $year = (int) ($recap['year'] ?? 0);

        $result = [
            'month' => $month >= 1 && $month <= 12 ? $month : null,
            'year' => $year >= 2000 ? $year : null,
            'teachers' => [],
            'unmatched' => [],
            'ekskul' => [],
            'ekskul_unmatched' => [],
        ];

        $teacherKeys = Teacher::where('unit_id', $unitId)->where('is_active', true)
            ->pluck('name', 'id')->map(fn (string $name): string => self::key($name))->all();

        foreach ($recap['teachers'] ?? [] as $row) {
            $id = self::closest(self::key($row['name']), $teacherKeys);
            if ($id === null || isset($result['teachers'][$id])) {
                $result['unmatched'][] = $row['name'];

                continue;
            }
            $result['teachers'][$id] = ['days' => max(0, (int) $row['days']), 'late' => max(0, (int) $row['late_deduction'])];
        }

        $ekskuls = Extracurricular::where('unit_id', $unitId)->get()->keyBy('id');
        $ekskulKeys = $ekskuls->map(fn (Extracurricular $e): string => self::key($e->name))->all();

        foreach ($recap['extracurriculars'] ?? [] as $row) {
            $id = self::closest(self::key($row['name']), $ekskulKeys);
            if ($id === null) {
                $result['ekskul_unmatched'][] = $row['name'];

                continue;
            }
            // ponytail: rekap tidak mencantumkan pembina, jadi dipakai pembina periode terakhir
            // ekskul ini (kosong bila belum pernah). Simpan pembina di master ekskul bila sering meleset.
            $last = ExtracurricularPayroll::where('extracurricular_id', $id)->orderByDesc('year')->orderByDesc('month')->first();
            $teacherIds = $last
                ? ExtracurricularPayroll::where('extracurricular_id', $id)->where('year', $last->year)->where('month', $last->month)
                    ->pluck('teacher_id')->unique()->all()
                : [null];

            foreach ($teacherIds as $teacherId) {
                $result['ekskul'][] = [
                    'teacher_id' => $teacherId,
                    'extracurricular_id' => $id,
                    'rate' => (float) $ekskuls[$id]->rate,
                    'volume' => max(0, (int) $row['volume']),
                ];
            }
        }

        return $result;
    }

    /**
     * Buang isian yang sudah disimpan jadi gaji, supaya tidak muncul lagi di form berikutnya.
     *
     * @param  list<int|string>  $teacherIds
     */
    public static function consume(int $unitId, array $teacherIds = [], bool $ekskul = false): void
    {
        $key = "attendance_recap.$unitId";
        $recap = session($key);
        if (! $recap) {
            return;
        }

        $recap['teachers'] = array_diff_key($recap['teachers'], array_flip($teacherIds));
        if ($ekskul) {
            $recap['ekskul'] = [];
        }

        $recap['teachers'] || $recap['ekskul'] ? session([$key => $recap]) : session()->forget($key);
    }

    /**
     * Nama tanpa gelar, huruf kecil, hanya huruf: "M. Surnen S.Pd.I" -> "msurnen".
     */
    public static function key(string $name): string
    {
        $words = preg_split('/\s+/', trim(explode(',', $name)[0])) ?: [];
        // Tanpa koma ("Yunita Abidin S.Pd."), gelar adalah kata bertitik di ujung nama.
        while (count($words) > 1 && str_contains((string) end($words), '.')) {
            array_pop($words);
        }

        return (string) preg_replace('/[^a-z]/', '', strtolower(implode('', $words)));
    }

    /**
     * ponytail: cocok persis, atau beda tipis (1 huruf per 5 huruf nama, maks 2, mis. "Mifathul" vs
     * "Miftahul") selama hanya satu kandidat. Sisanya dilaporkan tidak cocok agar diisi manual, bukan ditebak.
     *
     * @param  array<int, string>  $candidates
     */
    private static function closest(string $key, array $candidates): ?int
    {
        if ($key === '') {
            return null;
        }

        $near = [];
        foreach ($candidates as $id => $candidate) {
            if ($candidate === $key) {
                return $id;
            }
            if (levenshtein($key, $candidate) <= min(2, intdiv(strlen($key), 5))) {
                $near[] = $id;
            }
        }

        return count($near) === 1 ? $near[0] : null;
    }
}
