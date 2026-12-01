<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Extracurricular;
use App\Models\ExtracurricularPayroll;
use App\Models\Teacher;
use App\Models\Unit;
use App\Models\User;
use App\Services\AttendanceRecapMatcher;
use App\Services\AttendanceRecapReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class AttendanceRecapTest extends TestCase
{
    use RefreshDatabase;

    public function test_name_key_ignores_titles_and_punctuation(): void
    {
        $this->assertSame(AttendanceRecapMatcher::key('M. Surnen, S.Pd.I'), AttendanceRecapMatcher::key('M. Surnen S.Pd.I'));
        $this->assertSame(AttendanceRecapMatcher::key('Anis Kamalia, S.Pd'), AttendanceRecapMatcher::key('Anis Kamalia S.Pd.'));
        $this->assertSame('yayahbadriyah', AttendanceRecapMatcher::key('Yayah Badriyah, S.Pd.  M.Pd'));
        $this->assertSame('ratna', AttendanceRecapMatcher::key('Ratna'));
    }

    public function test_upload_prefills_payroll_and_ekskul_forms_for_the_active_unit_only(): void
    {
        $smp = Unit::create(['name' => 'SMP Test', 'code' => 'SMP']);
        $mi = Unit::create(['name' => 'MI Test', 'code' => 'MI']);

        $year = AcademicYear::create(['name' => '2026/2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30', 'is_active' => true]);
        $year->payrollSettings()->create([
            'unit_id' => $smp->id, 'teaching_rate_per_hour' => 50000, 'transport_rate_per_visit' => 20000, 'masa_kerja_rate_per_year' => 0,
        ]);

        $hamid = Teacher::create(['name' => 'Abdul Hamid S.Pd.', 'unit_id' => $smp->id, 'is_active' => true]);
        $alfy = Teacher::create(['name' => 'Alfy Cahyadi Hardhanto, S.Kom', 'unit_id' => $smp->id, 'is_active' => true]);
        $hamidMi = Teacher::create(['name' => 'Abdul Hamid, S.Pd', 'unit_id' => $mi->id, 'is_active' => true]);

        $pramuka = Extracurricular::create(['name' => 'Pramuka', 'rate' => 50000, 'unit_id' => $smp->id]);
        ExtracurricularPayroll::create([
            'unit_id' => $smp->id, 'academic_year_id' => $year->id, 'teacher_id' => $alfy->id, 'extracurricular_id' => $pramuka->id,
            'month' => 10, 'year' => 2026, 'volume' => 4, 'rate' => 50000, 'total' => 200000,
        ]);

        $this->mock(AttendanceRecapReader::class)->shouldReceive('read')->once()->andReturn([
            'month' => 11,
            'year' => 2026,
            'teachers' => [
                ['name' => 'Abdul Hamid, S.Pd', 'days' => 25, 'late_deduction' => 0],
                ['name' => 'Alfy Cahyadi Hardhanto, S.Kom', 'days' => 23, 'late_deduction' => 40000],
                ['name' => 'Orang Tak Dikenal, S.Pd', 'days' => 20, 'late_deduction' => 0],
            ],
            'extracurriculars' => [
                ['name' => 'PRAMUKA', 'volume' => 4],
                ['name' => 'VOLI', 'volume' => 4],
            ],
        ]);

        $this->actingAs(User::factory()->create())->withSession(['unit_id' => $smp->id]);

        $this->from(route('payrolls.create'))
            ->post(route('attendance-recap.store'), ['recap' => UploadedFile::fake()->create('rekap.pdf', 100, 'application/pdf')])
            ->assertRedirect(route('payrolls.create'))
            ->assertSessionHas('success')
            ->assertSessionHas("attendance_recap.{$smp->id}", function (array $recap) use ($hamid, $alfy, $hamidMi, $pramuka): bool {
                return $recap['teachers'] === [$hamid->id => ['days' => 25, 'late' => 0], $alfy->id => ['days' => 23, 'late' => 40000]]
                    && ! isset($recap['teachers'][$hamidMi->id])
                    && $recap['unmatched'] === ['Orang Tak Dikenal, S.Pd']
                    && $recap['ekskul'] === [['teacher_id' => $alfy->id, 'extracurricular_id' => $pramuka->id, 'rate' => 50000.0, 'volume' => 4]]
                    && $recap['ekskul_unmatched'] === ['VOLI'];
            });

        $this->get(route('payrolls.create'))->assertOk()
            ->assertSee('value="25"', false)
            ->assertSee('value="40000"', false)
            ->assertSee('Orang Tak Dikenal, S.Pd')
            ->assertSee('<option value="11" selected', false);

        $this->get(route('extracurricular-payrolls.create'))->assertOk()
            ->assertSee('extracurricular_id\u0022:'.$pramuka->id, false); // @js menulis kutip sebagai \u0022

        // Setelah gaji disimpan, isian guru tidak muncul lagi; isian ekskul masih menunggu.
        $this->post(route('payrolls.store'), [
            'month' => 11, 'year' => 2026,
            'attendance' => [$hamid->id => ['days' => 25], $alfy->id => ['days' => 23, 'deductions' => ['late_deduction' => 40000]]],
        ])->assertSessionHas("attendance_recap.{$smp->id}", fn (array $recap): bool => $recap['teachers'] === [] && count($recap['ekskul']) === 1);
    }

    public function test_guest_cannot_upload_and_non_recap_files_are_rejected(): void
    {
        $this->mock(AttendanceRecapReader::class)->shouldNotReceive('read');

        $this->post(route('attendance-recap.store'), ['recap' => UploadedFile::fake()->create('rekap.pdf', 100, 'application/pdf')])
            ->assertRedirect(route('login'));

        $this->actingAs(User::factory()->create())->withSession(['unit_id' => 1])
            ->post(route('attendance-recap.store'), ['recap' => UploadedFile::fake()->create('rekap.exe', 100, 'application/octet-stream')])
            ->assertSessionHasErrors('recap');
    }
}
