<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Certificate;

use App\Enums\UserStatus;
use App\Models\Certificate;
use App\Models\Certification;
use App\Models\CertificationCategory;
use App\Models\CertificationCoachAssignment;
use App\Models\Enrollment;
use App\Models\MockExam;
use App\Models\MockExamSession;
use App\Models\User;
use App\Services\CertificatePdfService;
use App\UseCases\Certificate\IssueAction;
use Database\Seeders\CertificatePdfDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class CertificateDownloadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('private');
        Storage::fake('public');
    }

    private function existingCertificate(?User $user = null, ?Certification $certification = null): Certificate
    {
        $user ??= User::factory()->student()->inProgress()->create();
        $certification ??= Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($user)->for($certification)->passed()->create();
        $certificate = Certificate::factory()->forEnrollment($enrollment)->create();
        Storage::disk('private')->put($certificate->pdf_path, "%PDF-1.4\n%%EOF");

        return $certificate;
    }

    public function test_student_can_download_own_certificate_as_attachment_and_content_is_private(): void
    {
        $student = User::factory()->student()->inProgress()->create(['name' => '受講生花子']);
        $enrollment = Enrollment::factory()->for($student)->passed()->create();
        $certificate = app(IssueAction::class)($enrollment);
        $bytes = Storage::disk('private')->get($certificate->pdf_path);

        $response = $this->actingAs($student)->get(route('certificates.download', $certificate));
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertDownload('certificate-'.$certificate->id.'.pdf');
        $this->assertSame($bytes, $response->streamedContent());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        Storage::disk('public')->assertMissing($certificate->pdf_path);
    }

    public function test_graduated_owner_can_download_even_if_certification_is_archived(): void
    {
        $student = User::factory()->student()->graduated()->create();
        $certificate = $this->existingCertificate($student, Certification::factory()->archived()->create());
        $this->actingAs($student)->get(route('certificates.download', $certificate))
            ->assertOk()->assertDownload('certificate-'.$certificate->id.'.pdf');
    }

    public function test_other_student_cannot_download_even_with_the_exact_url(): void
    {
        $certificate = $this->existingCertificate();
        $other = User::factory()->student()->create();
        $this->actingAs($other)->get(route('certificates.download', $certificate))->assertForbidden();
    }

    public function test_assigned_coach_can_download_but_unassigned_coach_cannot(): void
    {
        $certificate = $this->existingCertificate();
        $coach = User::factory()->coach()->create();
        $other = User::factory()->coach()->create();
        $assignment = CertificationCoachAssignment::factory()->create([
            'certification_id' => $certificate->certification_id,
            'user_id' => $coach->id,
        ]);

        $this->actingAs($coach)->get(route('certificates.download', $certificate))->assertOk();
        $this->actingAs($other)->get(route('certificates.download', $certificate))->assertForbidden();

        $assignment->update(['unassigned_at' => now()]);
        $this->actingAs($coach)->get(route('certificates.download', $certificate))->assertForbidden();
    }

    public function test_admin_can_download_certificates_in_all_certifications(): void
    {
        $first = $this->existingCertificate();
        $second = $this->existingCertificate();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('certificates.download', $first))->assertOk();
        $this->get(route('certificates.download', $second))->assertOk();
    }

    public function test_missing_file_returns_404_without_regeneration_even_if_public_file_exists(): void
    {
        $certificate = $this->existingCertificate();
        Storage::disk('private')->delete($certificate->pdf_path);
        Storage::disk('public')->put($certificate->pdf_path, '%PDF-public');

        $this->actingAs($certificate->user)->get(route('certificates.download', $certificate))->assertNotFound();
        Storage::disk('private')->assertMissing($certificate->pdf_path);
        $this->assertDatabaseHas('certificates', ['id' => $certificate->id]);

        $this->actingAs(User::factory()->student()->create())
            ->get(route('certificates.download', $certificate))->assertForbidden();
    }

    public function test_guest_and_withdrawn_student_cannot_download(): void
    {
        $certificate = $this->existingCertificate();
        $this->get(route('certificates.download', $certificate))->assertRedirect(route('login'));
        $owner = $certificate->user;
        $owner->update(['status' => UserStatus::Withdrawn]);
        $this->actingAs($owner)->get(route('certificates.download', $certificate))->assertForbidden();
    }

    public function test_invalid_certificate_id_returns_404(): void
    {
        $student = User::factory()->student()->create();
        $this->actingAs($student)->get(route('certificates.download', (string) Str::ulid()))->assertNotFound();
    }

    public function test_receive_pdf_failure_returns_friendly_error_and_rolls_back(): void
    {
        $student = User::factory()->student()->create();
        $certification = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($student)->for($certification)->learning()->create();
        $exam = MockExam::factory()->for($certification)->published()->create();
        MockExamSession::factory()->for($enrollment)->for($exam)->graded()->create();

        $this->mock(CertificatePdfService::class, function ($mock) {
            $mock->shouldReceive('render')->once()->andThrow(new \RuntimeException('simulated'));
        });

        $this->actingAs($student)->from(route('enrollments.show', $enrollment))
            ->post(route('enrollments.receiveCertificate', $enrollment))
            ->assertRedirect(route('enrollments.show', $enrollment))
            ->assertSessionHas('error', '修了証PDFの生成に失敗しました。時間をおいてもう一度お試しください。');

        $this->assertDatabaseCount('certificates', 0);
        $this->assertDatabaseHas('enrollments', ['id' => $enrollment->id, 'status' => 'learning', 'passed_at' => null]);
        $this->assertSame([], Storage::disk('private')->allFiles('certificates'));
    }

    public function test_demo_seeder_creates_pdf_for_separate_coaches_and_does_not_reissue_on_retry(): void
    {
        User::factory()->admin()->create();
        User::factory()->student()->inProgress()->create(['email' => 'student@certify-lms.test']);
        $coach1 = User::factory()->coach()->create(['email' => 'coach@certify-lms.test']);
        $coach2 = User::factory()->coach()->create(['email' => 'coach2@certify-lms.test']);
        CertificationCategory::factory()->create();

        $legacy = Certificate::factory()->create();
        $this->seed(CertificatePdfDemoSeeder::class);
        $files = Storage::disk('private')->allFiles('certificates');
        $this->assertCount(2, $files);
        $this->seed(CertificatePdfDemoSeeder::class);
        $this->assertDatabaseCount('certificates', 3);
        $this->assertSame($files, Storage::disk('private')->allFiles('certificates'));
        Storage::disk('private')->assertMissing($legacy->pdf_path);

        $first = Certificate::query()->whereHas('certification', fn ($q) => $q->where('name', '修了証PDFデモ（コーチ太郎）'))->sole();
        $second = Certificate::query()->whereHas('certification', fn ($q) => $q->where('name', '修了証PDFデモ（コーチ花子）'))->sole();
        $this->actingAs($coach1)->get(route('certificates.download', $first))->assertOk();
        $this->get(route('certificates.download', $second))->assertForbidden();
        $this->actingAs($coach2)->get(route('certificates.download', $second))->assertOk();
        $this->get(route('certificates.download', $first))->assertForbidden();
    }
}
