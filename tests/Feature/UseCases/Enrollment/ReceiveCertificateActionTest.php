<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Enrollment;

use App\Enums\EnrollmentStatus;
use App\Exceptions\Certification\CertificatePdfGenerationException;
use App\Exceptions\Enrollment\CompletionNotEligibleException;
use App\Exceptions\Enrollment\EnrollmentNotLearningException;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\MockExam;
use App\Models\MockExamSession;
use App\Models\User;
use App\Services\CertificatePdfService;
use App\UseCases\Enrollment\ReceiveCertificateAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 受講生による「修了証を受け取る」自己発火 Action のロジックを直接検証する。
 * Controller 経由の認可は別途 EnrollmentControllerTest で検証する。
 */
class ReceiveCertificateActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_successfully_issues_certificate_and_records_status_log_when_all_published_exams_passed(): void
    {
        Storage::fake('private');
        $student = User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($student)->for($certification)->learning()->create();
        $exam = MockExam::factory()->for($certification)->create(['is_published' => true]);
        MockExamSession::factory()->for($enrollment)->for($exam)->create(['pass' => true]);

        $certificate = app(ReceiveCertificateAction::class)($enrollment);

        Storage::disk('private')->assertExists($certificate->pdf_path);
        $this->assertSame($enrollment->id, $certificate->enrollment_id);
        $this->assertSame($student->id, $certificate->user_id);
        $this->assertDatabaseHas('enrollments', [
            'id' => $enrollment->id,
            'status' => EnrollmentStatus::Passed->value,
        ]);
        $this->assertNotNull($enrollment->refresh()->passed_at);
        $this->assertDatabaseHas('enrollment_status_logs', [
            'enrollment_id' => $enrollment->id,
            'from_status' => EnrollmentStatus::Learning->value,
            'to_status' => EnrollmentStatus::Passed->value,
            'changed_by_user_id' => $student->id,
            'changed_reason' => '受講生による修了証受領',
        ]);
    }

    public function test_throws_when_not_eligible_due_to_unpassed_exam(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($student)->for($certification)->learning()->create();
        $exam1 = MockExam::factory()->for($certification)->create(['is_published' => true]);
        $exam2 = MockExam::factory()->for($certification)->create(['is_published' => true]);
        MockExamSession::factory()->for($enrollment)->for($exam1)->create(['pass' => true]);
        // exam2 は合格してない

        $this->expectException(CompletionNotEligibleException::class);

        app(ReceiveCertificateAction::class)($enrollment);

        // 念のため: Enrollment は learning のまま、Certificate も作成されないことを確認
        $this->assertSame(EnrollmentStatus::Learning, $enrollment->refresh()->status);
        $this->assertDatabaseCount('certificates', 0);
    }

    public function test_throws_when_enrollment_status_is_already_passed(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->passed()->create();

        $this->expectException(EnrollmentNotLearningException::class);

        app(ReceiveCertificateAction::class)($enrollment);
    }

    public function test_throws_when_enrollment_status_is_failed(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->failed()->create();

        $this->expectException(EnrollmentNotLearningException::class);

        app(ReceiveCertificateAction::class)($enrollment);
    }

    public function test_no_certificate_is_created_when_published_exam_count_is_zero(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->learning()->create();
        // 公開模試 0 件 → eligibility false

        try {
            app(ReceiveCertificateAction::class)($enrollment);
            $this->fail('CompletionNotEligibleException が throw されるはず');
        } catch (CompletionNotEligibleException) {
            // 期待通り
        }

        $this->assertDatabaseCount('certificates', 0);
        $this->assertSame(EnrollmentStatus::Learning, $enrollment->refresh()->status);
    }

    public function test_pdf_failure_rolls_back_receive_transition_and_log_and_can_retry(): void
    {
        Storage::fake('private');
        $student = User::factory()->student()->create();
        $certification = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($student)->for($certification)->learning()->create();
        $exam = MockExam::factory()->for($certification)->published()->create();
        MockExamSession::factory()->for($enrollment)->for($exam)->graded()->create();

        $this->mock(CertificatePdfService::class, function ($mock) {
            $mock->shouldReceive('render')->once()->andThrow(new \RuntimeException('simulated failure'));
        });
        try {
            app(ReceiveCertificateAction::class)($enrollment);
            $this->fail('CertificatePdfGenerationException expected.');
        } catch (CertificatePdfGenerationException) {
            // expected
        }

        $this->assertDatabaseCount('certificates', 0);
        $this->assertDatabaseMissing('enrollment_status_logs', [
            'enrollment_id' => $enrollment->id,
            'to_status' => EnrollmentStatus::Passed->value,
        ]);
        $this->assertSame(EnrollmentStatus::Learning, $enrollment->fresh()->status);
        $this->assertNull($enrollment->fresh()->passed_at);
        $this->assertDatabaseHas('mock_exam_sessions', ['enrollment_id' => $enrollment->id, 'pass' => true]);
        $this->assertSame([], Storage::disk('private')->allFiles('certificates'));

        $this->app->forgetInstance(CertificatePdfService::class);
        $certificate = app(ReceiveCertificateAction::class)($enrollment->refresh());
        Storage::disk('private')->assertExists($certificate->pdf_path);
        $this->assertSame(EnrollmentStatus::Passed, $enrollment->fresh()->status);
    }
}
