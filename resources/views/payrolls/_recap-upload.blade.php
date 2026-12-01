{{-- Upload foto/PDF rekap absensi -> isian awal form gaji (AttendanceRecapController). Butuh $recap. --}}
<form x-data="{ loading: false }" @submit="loading = true" action="{{ route('attendance-recap.store') }}" method="POST"
    enctype="multipart/form-data" class="mb-6 p-4 rounded-lg border border-dashed border-[hsl(var(--border))]">
    @csrf
    <label for="recap" class="font-semibold text-[hsl(var(--foreground))]">Isi otomatis dari rekap absensi</label>
    <p class="text-sm text-[hsl(var(--muted-foreground))] mt-1 mb-3">
        Upload foto atau PDF rekap absensi unit ini (maks. 5 MB). Kehadiran, potongan terlambat, dan ekskul
        terisi otomatis — periksa dulu, baru simpan.
    </p>
    <div class="flex flex-wrap items-center gap-3">
        <input id="recap" type="file" name="recap" accept="image/jpeg,image/png,image/webp,application/pdf" required
            class="input flex-1 min-w-[220px]">
        <x-ui.button type="submit" variant="outline" x-bind:disabled="loading">
            <span x-text="loading ? 'Membaca rekap…' : 'Baca & Isi Otomatis'">Baca &amp; Isi Otomatis</span>
        </x-ui.button>
    </div>
</form>

@if ($recap)
    <x-ui.alert type="info" class="mb-6">
        <div class="text-sm space-y-1">
            @if (request()->routeIs('extracurricular-payrolls.*'))
                <p><strong>Terisi dari rekap:</strong> {{ count($recap['ekskul']) }} baris ekskul. Pembina diambil dari
                    periode terakhir tiap ekskul — periksa dulu sebelum disimpan.</p>
            @else
                <p><strong>Terisi dari rekap:</strong> {{ count($recap['teachers']) }} guru. Angka masih bisa diubah sebelum disimpan.</p>
                @if ($recap['unmatched'])
                    <p><strong>Tidak cocok dengan data guru unit ini (isi manual):</strong> {{ implode('; ', $recap['unmatched']) }}</p>
                @endif
                @if ($recap['ekskul'])
                    <p>{{ count($recap['ekskul']) }} baris ekskul juga terbaca —
                        <a href="{{ route('extracurricular-payrolls.create') }}" class="underline">lanjut ke Input Gaji Ekskul</a>.</p>
                @endif
            @endif
            @if ($recap['ekskul_unmatched'])
                <p><strong>Ekskul belum ada di master data:</strong> {{ implode('; ', $recap['ekskul_unmatched']) }}</p>
            @endif
        </div>
    </x-ui.alert>
@endif
