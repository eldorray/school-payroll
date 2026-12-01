<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AttendanceRecapMatcher;
use App\Services\AttendanceRecapReader;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

class AttendanceRecapController extends Controller
{
    /**
     * Baca foto/PDF rekap absensi lalu simpan hasilnya di session sebagai isian awal
     * form Gaji, Gaji Tahfidz, dan Gaji Ekskul unit yang sedang aktif. File tidak disimpan.
     */
    public function store(Request $request, AttendanceRecapReader $reader, AttendanceRecapMatcher $matcher): RedirectResponse
    {
        $request->validate([
            // 5 MB = batas ukuran gambar di API pembaca.
            'recap' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ], [], ['recap' => 'file rekap absensi']);

        $unitId = (int) session('unit_id');

        try {
            $prefill = $matcher->match($reader->read($request->file('recap')), $unitId);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        if (! $prefill['teachers'] && ! $prefill['ekskul']) {
            return back()->with('error', 'Tidak ada nama guru atau ekskul di rekap yang cocok dengan data unit ini. Pastikan unit yang aktif sudah benar.');
        }

        session(["attendance_recap.$unitId" => $prefill]);

        return back()->with('success', 'Rekap terbaca: '.count($prefill['teachers']).' guru dan '.count($prefill['ekskul']).' baris ekskul terisi. Periksa dulu sebelum menyimpan.');
    }
}
