<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\MockExamSession;

use App\Enums\MockExamSessionStatus;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\MockExam;
use App\Models\MockExamAnswer;
use App\Models\MockExamQuestion;
use App\Models\MockExamSession;
use App\Models\User;
use App\UseCases\MockExamSession\GradeAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GradePercentageTest extends TestCase
{
    use RefreshDatabase;

    public static function percentageCases(): array
    {
        return [
            'above passing score' => [4, 5, 60, '80.00', true],
            'exactly passing score' => [3, 5, 60, '60.00', true],
            'below passing score' => [2, 5, 60, '40.00', false],
            'perfect score with 100 percent threshold' => [5, 5, 100, '100.00', true],
            'zero correct answers' => [0, 5, 60, '0.00', false],
            'rounds down' => [1, 3, 60, '33.33', false],
            'rounds up' => [2, 3, 60, '66.67', true],
        ];
    }

    #[DataProvider('percentageCases')]
    public function test_grading_stores_rounded_percentage_and_correct_pass(
        int $correct,
        int $total,
        int $passingScore,
        string $expectedScore,
        bool $expectedPass,
    ): void {
        $student = User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($student)->for($certification)->learning()->create();
        $mockExam = MockExam::factory()->forCertification($certification)->published()->passingScore($passingScore)->create();

        // 修正前に採点された結果は再採点しない。
        $previous = MockExamSession::factory()->forEnrollment($enrollment)->forMockExam($mockExam)
            ->graded(false, 4, 5)->create(['score_percentage' => '0.80']);

        $questions = collect();
        for ($i = 0; $i < $total; $i++) {
            $questions->push(MockExamQuestion::factory()->forMockExam($mockExam)->withOptions(4, 0)->create([
                'order' => $i,
            ]));
        }

        $session = MockExamSession::factory()->forEnrollment($enrollment)->forMockExam($mockExam)
            ->submitted()->create([
                'generated_question_ids' => $questions->pluck('id')->all(),
                'total_questions' => $total,
            ]);

        foreach ($questions as $index => $question) {
            $selected = $question->options->firstWhere('is_correct', $index < $correct);
            MockExamAnswer::factory()->create([
                'mock_exam_session_id' => $session->id,
                'mock_exam_question_id' => $question->id,
                'selected_option_id' => $selected->id,
                'selected_option_body' => $selected->body,
            ]);
        }

        DB::transaction(fn () => (app(GradeAction::class))($session));

        $session->refresh();
        $this->assertSame(MockExamSessionStatus::Graded, $session->status);
        $this->assertSame($correct, $session->total_correct);
        $this->assertSame($expectedScore, $session->score_percentage);
        $this->assertSame($expectedPass, $session->pass);
        $this->assertNotNull($session->graded_at);
        $this->assertSame($correct, $session->answers()->where('is_correct', true)->count());

        $previous->refresh();
        $this->assertSame('0.80', $previous->score_percentage);
        $this->assertFalse($previous->pass);
    }
}
