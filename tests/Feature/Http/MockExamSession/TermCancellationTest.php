<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MockExamSession;

use App\Enums\MockExamSessionStatus;
use App\Enums\TermType;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\MockExam;
use App\Models\MockExamQuestion;
use App\Models\MockExamSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TermCancellationTest extends TestCase
{
    use RefreshDatabase;

    private function setupEnrollment(): Enrollment
    {
        $student = User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->published()->create();

        return Enrollment::factory()->for($student)->for($certification)->learning()->create([
            'current_term' => TermType::BasicLearning->value,
        ]);
    }

    private function examFor(Enrollment $enrollment): MockExam
    {
        $exam = MockExam::factory()->forCertification($enrollment->certification)->published()->create();
        MockExamQuestion::factory()->forMockExam($exam)->withOptions()->create();

        return $exam;
    }

    public function test_create_and_cancel_before_start_keeps_basic_learning_and_preserves_history(): void
    {
        $enrollment = $this->setupEnrollment();
        $exam = $this->examFor($enrollment);

        $this->actingAs($enrollment->user);

        // 同じ模試で作成・キャンセルを繰り返しても、基礎タームのまま。
        for ($i = 0; $i < 2; $i++) {
            $this->post(route('mock-exam.sessions.store', [
                'enrollment' => $enrollment, 'mockExam' => $exam,
            ]))->assertRedirect();

            $session = MockExamSession::query()
                ->where('enrollment_id', $enrollment->id)
                ->where('status', MockExamSessionStatus::NotStarted->value)
                ->sole();

            $this->assertSame(TermType::BasicLearning, $enrollment->fresh()->current_term);

            $this->delete(route('mock-exam-sessions.destroy', $session))
                ->assertRedirect(route('mock-exam-sessions.index'));

            $this->assertSame(MockExamSessionStatus::Canceled, $session->fresh()->status);
            $this->assertNotNull($session->fresh()->canceled_at);
            $this->assertSame(TermType::BasicLearning, $enrollment->fresh()->current_term);
        }

        $this->assertSame(2, MockExamSession::query()->where('enrollment_id', $enrollment->id)->canceled()->count());
    }

    public static function practiceStatuses(): array
    {
        return [
            'in progress' => [MockExamSessionStatus::InProgress],
            'submitted' => [MockExamSessionStatus::Submitted],
            'graded' => [MockExamSessionStatus::Graded],
        ];
    }

    #[DataProvider('practiceStatuses')]
    public function test_cancel_keeps_mock_practice_if_another_session_qualifies(MockExamSessionStatus $status): void
    {
        $enrollment = $this->setupEnrollment();
        $enrollment->update(['current_term' => TermType::MockPractice->value]);

        $otherExam = $this->examFor($enrollment);
        $other = match ($status) {
            MockExamSessionStatus::InProgress => MockExamSession::factory()->inProgress(),
            MockExamSessionStatus::Submitted => MockExamSession::factory()->submitted(),
            // 不合格の採点済みセッションでも実践タームとする。
            MockExamSessionStatus::Graded => MockExamSession::factory()->graded(false, 0, 1),
        };
        $other = $other->forEnrollment($enrollment)->forMockExam($otherExam)->create();

        $exam = $this->examFor($enrollment);
        $session = MockExamSession::factory()->forEnrollment($enrollment)->forMockExam($exam)->notStarted()->create();

        $this->actingAs($enrollment->user)
            ->delete(route('mock-exam-sessions.destroy', $session))
            ->assertRedirect(route('mock-exam-sessions.index'));

        $this->assertSame(MockExamSessionStatus::Canceled, $session->fresh()->status);
        $this->assertSame($status, $other->fresh()->status);
        $this->assertSame(TermType::MockPractice, $enrollment->fresh()->current_term);
    }

    public function test_cancel_recalculates_only_target_enrollment_and_ignores_inactive_sessions(): void
    {
        $enrollment = $this->setupEnrollment();
        // 既存バグにより実践タームになっている状態も、再判定で基礎に戻せる。
        $enrollment->update(['current_term' => TermType::MockPractice->value]);

        $exam = $this->examFor($enrollment);
        $session = MockExamSession::factory()->forEnrollment($enrollment)->forMockExam($exam)->notStarted()->create();

        $inactiveExam = $this->examFor($enrollment);
        MockExamSession::factory()->forEnrollment($enrollment)->forMockExam($inactiveExam)->notStarted()->create();
        MockExamSession::factory()->forEnrollment($enrollment)->forMockExam($inactiveExam)->canceled()->create();

        // 同じ受講生の別資格、別受講生の同じ資格に受験中セッションが存在する。
        $otherCertificationEnrollment = Enrollment::factory()->for($enrollment->user)->learning()->mockPractice()->create();
        $otherStudentEnrollment = Enrollment::factory()->for($enrollment->certification)->learning()->mockPractice()->create();
        foreach ([$otherCertificationEnrollment, $otherStudentEnrollment] as $otherEnrollment) {
            MockExamSession::factory()->forEnrollment($otherEnrollment)->forMockExam($this->examFor($otherEnrollment))
                ->inProgress()->create();
        }

        $this->actingAs($enrollment->user)
            ->delete(route('mock-exam-sessions.destroy', $session))
            ->assertRedirect(route('mock-exam-sessions.index'));

        $this->assertSame(MockExamSessionStatus::Canceled, $session->fresh()->status);
        $this->assertSame(TermType::BasicLearning, $enrollment->fresh()->current_term);
        $this->assertSame(TermType::MockPractice, $otherCertificationEnrollment->fresh()->current_term);
        $this->assertSame(TermType::MockPractice, $otherStudentEnrollment->fresh()->current_term);
    }
}
