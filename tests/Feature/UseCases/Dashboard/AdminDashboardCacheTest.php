<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Dashboard;

use App\Enums\EnrollmentStatus;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\MockExam;
use App\Models\MockExamSession;
use App\Models\User;
use App\Services\EnrollmentStatusChangeService;
use App\UseCases\Dashboard\FetchAdminDashboardAction;
use App\UseCases\Enrollment\DestroyAction;
use App\UseCases\Enrollment\FailAction;
use App\UseCases\Enrollment\ReceiveCertificateAction;
use App\UseCases\Enrollment\ResumeAction;
use App\UseCases\Enrollment\StoreAction;
use App\UseCases\User\WithdrawAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * 管理者ダッシュボード集計のキャッシュ挙動を検証する Feature テスト。
 * 全体 KPI と資格別修了率の 2 キーそれぞれについて、連続表示で集計が Cache::remember から
 * 再利用されること(重い集計を再実行しない)と、受講状態の遷移(EnrollmentStatusChangeService)で
 * 両キーが無効化され最新値に更新されること(片方の forget 漏れも検出する)を網羅する。
 */
class AdminDashboardCacheTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_kpi_is_served_from_cache_on_second_fetch(): void
    {
        // Arrange: admin + 受講中 2 件、キャッシュは空の状態から始める
        $admin = User::factory()->admin()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        Enrollment::factory()->for($cert)->learning()->count(2)->create();
        Cache::flush();

        // Act: 1 回目で集計してキャッシュ → 無効化経路を通さず DB を直接増やす → クエリ計測しつつ 2 回目
        $first = app(FetchAdminDashboardAction::class)($admin);
        Enrollment::factory()->for($cert)->learning()->count(3)->create();

        $queryCount = 0;
        DB::listen(function () use (&$queryCount): void {
            $queryCount++;
        });
        $second = app(FetchAdminDashboardAction::class)($admin);

        // Assert: 2 回目はキャッシュヒットで重い集計クエリが 1 本も走らず、値も 1 回目のまま(直接 INSERT は反映されない)
        $this->assertSame(2, $first->kpi['learning_count']);
        $this->assertSame(
            2,
            $second->kpi['learning_count'],
            'TTL 内で無効化イベントが無ければ集計はキャッシュから返るはず(直接 INSERT は反映されない)',
        );
        $this->assertSame(
            0,
            $queryCount,
            'キャッシュヒット時は重い集計クエリが 1 本も発行されないはず',
        );
        $this->assertTrue(
            Cache::has(config('dashboard.admin_kpi_cache_key')),
            '管理者 KPI 集計がキャッシュキーに保存されているはず',
        );
    }

    public function test_completion_rate_is_served_from_cache_on_second_fetch(): void
    {
        // Arrange: admin + 受講中 2 件(修了率 0 %)、キャッシュは空の状態から始める
        $admin = User::factory()->admin()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        Enrollment::factory()->for($cert)->learning()->count(2)->create();
        Cache::flush();

        // Act: 1 回目で集計してキャッシュ → 無効化経路を通さず合格者を直接増やす → クエリ計測しつつ 2 回目
        $first = app(FetchAdminDashboardAction::class)($admin);
        Enrollment::factory()->for($cert)->passed()->create();

        $queryCount = 0;
        DB::listen(function () use (&$queryCount): void {
            $queryCount++;
        });
        $second = app(FetchAdminDashboardAction::class)($admin);

        // Assert: 2 回目はキャッシュヒットで集計クエリが走らず、修了率も 1 回目のまま(直接 INSERT は反映されない)
        $firstRate = $first->completionRateByCertification->firstWhere('certification_id', $cert->id)['completion_rate'];
        $secondRate = $second->completionRateByCertification->firstWhere('certification_id', $cert->id)['completion_rate'];

        $this->assertSame(0.0, $firstRate);
        $this->assertSame(
            0.0,
            $secondRate,
            'TTL 内で無効化イベントが無ければ修了率はキャッシュから返るはず(直接 INSERT は反映されない)',
        );
        $this->assertSame(
            0,
            $queryCount,
            'キャッシュヒット時は重い集計クエリが 1 本も発行されないはず',
        );
        $this->assertTrue(
            Cache::has(config('dashboard.admin_completion_rate_cache_key')),
            '資格別修了率の集計がキャッシュキーに保存されているはず',
        );
    }

    public function test_admin_kpi_cache_is_invalidated_on_enrollment_status_change(): void
    {
        // Arrange: admin + 受講中 2 件を 1 度集計してキャッシュさせる
        $admin = User::factory()->admin()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        $enrollments = Enrollment::factory()->for($cert)->learning()->count(2)->create();
        Cache::flush();
        app(FetchAdminDashboardAction::class)($admin);

        // Act: 1 件を合格に遷移(状態遷移チョークポイント経由でキャッシュが無効化される)
        $target = $enrollments->first();
        $target->update(['status' => EnrollmentStatus::Passed]);
        app(EnrollmentStatusChangeService::class)->recordStatusChange(
            $target,
            EnrollmentStatus::Learning,
            EnrollmentStatus::Passed,
            $admin,
        );
        $after = app(FetchAdminDashboardAction::class)($admin);

        // Assert: KPI キャッシュが無効化され、最新の集計(learning 1 / passed 1)が返る
        $this->assertSame(
            1,
            $after->kpi['learning_count'],
            '状態遷移後は KPI キャッシュが無効化され、最新の受講中件数が返るはず',
        );
        $this->assertSame(1, $after->kpi['passed_count']);
    }

    public function test_completion_rate_cache_is_invalidated_on_enrollment_status_change(): void
    {
        // Arrange: admin + 受講中 2 件(修了率 0 %)を 1 度集計してキャッシュさせる
        $admin = User::factory()->admin()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        $enrollments = Enrollment::factory()->for($cert)->learning()->count(2)->create();
        Cache::flush();
        app(FetchAdminDashboardAction::class)($admin);

        // Act: 1 件を合格に遷移(状態遷移チョークポイント経由でキャッシュが無効化される)
        $target = $enrollments->first();
        $target->update(['status' => EnrollmentStatus::Passed]);
        app(EnrollmentStatusChangeService::class)->recordStatusChange(
            $target,
            EnrollmentStatus::Learning,
            EnrollmentStatus::Passed,
            $admin,
        );
        $after = app(FetchAdminDashboardAction::class)($admin);

        // Assert: 修了率キャッシュも無効化され、最新の修了率(合格 1 / 全 2 = 0.5)が返る
        $afterRate = $after->completionRateByCertification->firstWhere('certification_id', $cert->id)['completion_rate'];
        $this->assertSame(
            0.5,
            $afterRate,
            '状態遷移後は修了率キャッシュも無効化され、最新の修了率(1/2)が返るはず',
        );
    }

    private function assertBothCached(): void
    {
        $this->assertTrue(Cache::has(config('dashboard.admin_kpi_cache_key')));
        $this->assertTrue(Cache::has(config('dashboard.admin_completion_rate_cache_key')));
    }

    private function assertBothInvalidated(): void
    {
        $this->assertFalse(Cache::has(config('dashboard.admin_kpi_cache_key')));
        $this->assertFalse(Cache::has(config('dashboard.admin_completion_rate_cache_key')));
    }

    public function test_cold_and_warm_fetch_execute_three_and_zero_aggregate_queries(): void
    {
        $admin = User::factory()->admin()->create();
        $cert = Certification::factory()->published()->create();
        Enrollment::factory()->for($cert)->learning()->count(5)->create();

        $action = app(FetchAdminDashboardAction::class);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $first = $action($admin);
        $coldQueries = count(DB::getQueryLog());
        DB::flushQueryLog();
        $second = $action($admin);
        $warmQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        fwrite(STDOUT, sprintf("\nAdmin aggregate queries: cold = %d, warm = %d\n", $coldQueries, $warmQueries));
        $this->assertSame(3, $coldQueries);
        $this->assertSame(0, $warmQueries);
        $this->assertSame($first->kpi, $second->kpi);
        $this->assertEquals($first->completionRateByCertification, $second->completionRateByCertification);
        $this->assertBothCached();
    }

    public function test_configured_ttl_refreshes_both_aggregates_after_non_transition_changes(): void
    {
        config(['dashboard.admin_cache_ttl_seconds' => 10]);
        $admin = User::factory()->admin()->create();
        $cert = Certification::factory()->published()->create(['name' => '旧資格名']);
        Enrollment::factory()->for($cert)->learning()->create();

        $action = app(FetchAdminDashboardAction::class);
        $start = now()->startOfSecond()->toImmutable();
        $this->travelTo($start);
        $first = $action($admin);
        $this->assertBothCached();
        $cert->update(['name' => '新資格名', 'status' => 'archived']);
        // 直接のデータ変更（状態遷移の記録経路を通さない）は TTL によって反映する。
        Enrollment::factory()->for($cert)->passed()->create();
        $this->travelTo($start->addSeconds(9));
        $beforeExpiry = $action($admin);
        $this->assertSame($first->kpi, $beforeExpiry->kpi);
        $this->assertSame(0.0, $beforeExpiry->completionRateByCertification->first()['completion_rate']);
        $this->assertSame('旧資格名', $beforeExpiry->completionRateByCertification->first()['certification_name']);

        $this->travelTo($start->addSeconds(11));
        $afterExpiry = $action($admin);
        $this->assertSame(1, $afterExpiry->kpi['passed_count']);
        $this->assertSame('新資格名', $afterExpiry->kpi['by_certification'][0]['certification_name']);
        $this->assertSame(0.5, $afterExpiry->completionRateByCertification->first()['completion_rate']);
        $this->assertSame('新資格名', $afterExpiry->completionRateByCertification->first()['certification_name']);
        $this->assertBothCached();
        $this->travelBack();
    }

    public function test_zero_ttl_disables_cache(): void
    {
        config(['dashboard.admin_cache_ttl_seconds' => 0]);
        $admin = User::factory()->admin()->create();
        $cert = Certification::factory()->published()->create();
        $action = app(FetchAdminDashboardAction::class);
        $this->assertSame(0, $action($admin)->kpi['total']);
        Enrollment::factory()->for($cert)->passed()->create();
        $after = $action($admin);
        $this->assertSame(1, $after->kpi['passed_count']);
        $this->assertSame(1.0, $after->completionRateByCertification->first()['completion_rate']);
        $this->assertBothInvalidated();
    }

    public function test_real_enrollment_create_and_destroy_invalidate_only_admin_aggregate_keys(): void
    {
        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->create();
        $cert = Certification::factory()->published()->create();
        Enrollment::factory()->for($cert)->passed()->create();
        Cache::put('unrelated-cache', 'keep', 300);
        $action = app(FetchAdminDashboardAction::class);
        $this->assertSame(1.0, $action($admin)->completionRateByCertification->first()['completion_rate']);
        $this->assertBothCached();

        // 実際の登録 Action は初回状態遷移ログを記録する。
        $created = app(StoreAction::class)($student, ['certification_id' => $cert->id]);
        $this->assertBothInvalidated();
        $afterCreate = $action($admin);
        $this->assertSame(1, $afterCreate->kpi['learning_count']);
        $this->assertSame(0.5, $afterCreate->completionRateByCertification->first()['completion_rate']);

        // 実際の受講解除 Action は SoftDelete のため、状態ログ経路とは別に無効化する。
        app(DestroyAction::class)($created);
        $this->assertBothInvalidated();
        $afterDestroy = $action($admin);
        $this->assertSame(0, $afterDestroy->kpi['learning_count']);
        $this->assertSame(1.0, $afterDestroy->completionRateByCertification->first()['completion_rate']);
        $this->assertSame('keep', Cache::get('unrelated-cache'));
    }

    public function test_real_fail_resume_and_automatic_fail_invalidate_both_aggregates(): void
    {
        $admin = User::factory()->admin()->create();
        $cert = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($cert)->learning()->create([
            'exam_date' => now()->subDay()->toDateString(),
        ]);
        $action = app(FetchAdminDashboardAction::class);
        $action($admin);
        $this->assertBothCached();

        app(FailAction::class)($enrollment, $admin, '確認用');
        $this->assertBothInvalidated();
        $afterFail = $action($admin);
        $this->assertSame(1, $afterFail->kpi['failed_count']);
        $this->assertSame(1, $afterFail->completionRateByCertification->first()['failed']);

        app(ResumeAction::class)($enrollment->refresh(), $admin);
        $this->assertBothInvalidated();
        $afterResume = $action($admin);
        $this->assertSame(1, $afterResume->kpi['learning_count']);
        $this->assertSame(1, $afterResume->completionRateByCertification->first()['learning']);

        $this->artisan('enrollments:fail-expired')->assertExitCode(0);
        $this->assertBothInvalidated();
        $afterAutomaticFail = $action($admin);
        $this->assertSame(1, $afterAutomaticFail->kpi['failed_count']);
        $this->assertSame(1, $afterAutomaticFail->completionRateByCertification->first()['failed']);
    }

    public function test_real_certificate_receive_refreshes_kpi_and_completion_rate(): void
    {
        Storage::fake('private');
        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->create();
        $cert = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($student)->for($cert)->learning()->create();
        $exam = MockExam::factory()->for($cert)->published()->create();
        MockExamSession::factory()->for($enrollment)->for($exam)->graded()->create();
        $action = app(FetchAdminDashboardAction::class);
        $this->assertSame(0.0, $action($admin)->completionRateByCertification->first()['completion_rate']);
        $this->assertBothCached();

        app(ReceiveCertificateAction::class)($enrollment);
        $this->assertBothInvalidated();
        $after = $action($admin);
        $this->assertSame(0, $after->kpi['learning_count']);
        $this->assertSame(1, $after->kpi['passed_count']);
        $this->assertSame(1.0, $after->completionRateByCertification->first()['completion_rate']);
    }

    public function test_student_withdrawal_invalidates_both_aggregates_without_changing_existing_count_rules(): void
    {
        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->create();
        $cert = Certification::factory()->published()->create();
        Enrollment::factory()->for($student)->for($cert)->learning()->create();
        $action = app(FetchAdminDashboardAction::class);
        $before = $action($admin);
        $this->assertBothCached();

        app(WithdrawAction::class)($student, $admin);
        $this->assertBothInvalidated();
        // 退会後も受講登録が残る現行の集計定義をキャッシュ化で変更しない。
        $after = $action($admin);
        $this->assertSame($before->kpi, $after->kpi);
        $this->assertEquals($before->completionRateByCertification, $after->completionRateByCertification);
        $this->assertBothCached();
    }

    public function test_status_change_does_not_invalidate_cache_before_commit_or_on_rollback(): void
    {
        $admin = User::factory()->admin()->create();
        $cert = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($cert)->learning()->create();
        $action = app(FetchAdminDashboardAction::class);
        $action($admin);

        try {
            DB::transaction(function () use ($enrollment, $admin): void {
                $enrollment->update(['status' => EnrollmentStatus::Passed]);
                app(EnrollmentStatusChangeService::class)->recordStatusChange(
                    $enrollment, EnrollmentStatus::Learning, EnrollmentStatus::Passed, $admin,
                );
                $this->assertBothCached();
                throw new RuntimeException('Rollback verification');
            });
            $this->fail('Expected rollback.');
        } catch (RuntimeException $e) {
            $this->assertSame('Rollback verification', $e->getMessage());
        }

        $this->assertBothCached();
        $this->assertSame(EnrollmentStatus::Learning, $enrollment->fresh()->status);
        $after = $action($admin);
        $this->assertSame(1, $after->kpi['learning_count']);
        $this->assertSame(0.0, $after->completionRateByCertification->first()['completion_rate']);
    }

}
