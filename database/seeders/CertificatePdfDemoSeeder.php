<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\CertificationDifficulty;
use App\Enums\CertificationStatus;
use App\Enums\EnrollmentStatus;
use App\Enums\TermType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Certificate;
use App\Models\Certification;
use App\Models\CertificationCategory;
use App\Models\CertificationCoachAssignment;
use App\Models\Enrollment;
use App\Models\MockExam;
use App\Models\MockExamSession;
use App\Models\User;
use App\UseCases\Certificate\IssueAction;
use Illuminate\Database\Seeder;

/**
 * 新規デモ資格だけを使って PDF の成功/拒否/受領操作を確認できるようにする。
 * 既存の修了証の再生成や実データの一括更新は行わない。
 */
class CertificatePdfDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }

        $admin = User::query()->where('role', UserRole::Admin)->orderBy('id')->first();
        $student = User::query()->where('email', 'student@certify-lms.test')
            ->where('role', UserRole::Student)->where('status', UserStatus::InProgress)->first();
        $coach1 = User::query()->where('email', 'coach@certify-lms.test')->where('role', UserRole::Coach)->first();
        $coach2 = User::query()->where('email', 'coach2@certify-lms.test')->where('role', UserRole::Coach)->first();
        $category = CertificationCategory::query()->orderBy('id')->first();

        if (! $admin || ! $student || ! $coach1 || ! $coach2 || ! $category) {
            $this->command?->warn('CertificatePdfDemoSeeder: 固定受講生・固定コーチ・管理者・資格カテゴリが必要です。');

            return;
        }

        $first = $this->demoCertification('修了証PDFデモ（コーチ太郎）', $admin, $coach1, $category);
        $second = $this->demoCertification('修了証PDFデモ（コーチ花子）', $admin, $coach2, $category);
        $receive = $this->demoCertification('修了証PDFデモ（受領確認）', $admin, $coach1, $category);

        foreach ([$first, $second] as $certification) {
            $this->issuedDemo($student, $certification);
        }

        // 卒業生が存在する場合も同じ資格の別の修了証を用意する。
        $graduated = User::query()->where('role', UserRole::Student)->where('status', UserStatus::Graduated)
            ->orderBy('id')->first();
        if ($graduated) {
            $this->issuedDemo($graduated, $first);
        }

        $enrollment = Enrollment::withTrashed()->firstOrCreate([
            'user_id' => $student->id,
            'certification_id' => $receive->id,
        ], [
            'status' => EnrollmentStatus::Learning,
            'current_term' => TermType::MockPractice,
            'exam_date' => now()->addMonth()->toDateString(),
        ]);

        // 受領確認専用の新規資格に模試の合格実績を入れる。受領後は何度実行しても状態を戻さない。
        if (! $enrollment->trashed() && $enrollment->status === EnrollmentStatus::Learning) {
            $exam = MockExam::query()->firstOrCreate([
                'certification_id' => $receive->id,
                'title' => '修了証PDFデモ用模試',
            ], [
                'passing_score' => 60,
                'order' => 1,
                'is_published' => true,
                'published_at' => now(),
                'created_by_user_id' => $admin->id,
                'updated_by_user_id' => $admin->id,
            ]);

            if (! MockExamSession::query()->where('enrollment_id', $enrollment->id)
                ->where('mock_exam_id', $exam->id)->where('pass', true)->exists()) {
                MockExamSession::factory()->forEnrollment($enrollment)->forMockExam($exam)->graded()->create();
            }
            $this->command?->info('受領確認: '.route('enrollments.show', $enrollment));
        }
    }

    private function demoCertification(string $name, User $admin, User $coach, CertificationCategory $category): Certification
    {
        $certification = Certification::query()->firstOrCreate(['name' => $name], [
            'category_id' => $category->id,
            'difficulty' => CertificationDifficulty::Beginner,
            'description' => '修了証PDF機能のローカル検証専用データです。',
            'status' => CertificationStatus::Published,
            'created_by_user_id' => $admin->id,
            'updated_by_user_id' => $admin->id,
            'published_at' => now(),
        ]);

        CertificationCoachAssignment::query()->firstOrCreate([
            'certification_id' => $certification->id,
            'user_id' => $coach->id,
        ], [
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
        ]);

        return $certification;
    }

    private function issuedDemo(User $student, Certification $certification): void
    {
        $enrollment = Enrollment::withTrashed()->firstOrCreate([
            'user_id' => $student->id,
            'certification_id' => $certification->id,
        ], [
            'status' => EnrollmentStatus::Passed,
            'current_term' => TermType::MockPractice,
            'passed_at' => now(),
            'exam_date' => now()->subDay()->toDateString(),
        ]);

        if ($enrollment->trashed() || $enrollment->status !== EnrollmentStatus::Passed || $enrollment->passed_at === null) {
            return;
        }

        $certificate = Certificate::query()->where('enrollment_id', $enrollment->id)->first();
        if ($certificate === null) {
            $certificate = app(IssueAction::class)($enrollment, $enrollment->passed_at);
        }

        $this->command?->info($student->email.' / '.$certification->name.': '.route('certificates.download', $certificate));
    }
}
