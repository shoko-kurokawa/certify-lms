<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Dashboard;

use App\Enums\EnrollmentStatus;
use App\Enums\MeetingStatus;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\LearningSession;
use App\Models\Meeting;
use App\Models\User;
use App\Services\ChatUnreadCountService;
use App\UseCases\Dashboard\FetchCoachDashboardAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class FetchCoachDashboardActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_assigned_enrollments_come_from_certification_coaches_pivot(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $myCert = Certification::factory()->published()->create();
        $otherCert = Certification::factory()->published()->create();
        $this->attachCoach($myCert, $coach);

        $mine = Enrollment::factory()->for($myCert)->learning()->create();
        Enrollment::factory()->for($otherCert)->learning()->create();

        $vm = app(FetchCoachDashboardAction::class)($coach);

        $this->assertCount(1, $vm->assignedEnrollments);
        $this->assertSame($mine->id, $vm->assignedEnrollments->first()->id);
    }

    public function test_assigned_enrollments_carry_last_activity_at_via_with_max(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        $this->attachCoach($cert, $coach);
        $enrollment = Enrollment::factory()->for($cert)->learning()->create();
        $noActivity = Enrollment::factory()->for($cert)->passed()->create();

        $latestAt = now()->subHours(2)->startOfSecond();
        LearningSession::factory()
            ->forEnrollment($enrollment)
            ->closed()
            ->startedOn(now()->subDay())
            ->create();
        // 元の max(started_at) と同様、終了していないセッションも含める。
        LearningSession::factory()
            ->forEnrollment($enrollment)
            ->open()
            ->startedOn($latestAt)
            ->create();

        // 同じ受講生でも別資格の学習履歴は混ざらない。
        $other = Enrollment::factory()->for($enrollment->user, 'user')->learning()->create();
        LearningSession::factory()->forEnrollment($other)->open()->startedOn(now()->subMinute())->create();

        $vm = app(FetchCoachDashboardAction::class)($coach);
        $rows = $vm->assignedEnrollments->keyBy('id');

        $first = $rows->get($enrollment->id);
        $this->assertSame($latestAt->toDateTimeString(), (string) $first->last_activity_at);
        $this->assertNull($rows->get($noActivity->id)->last_activity_at);
        $this->assertTrue($first->relationLoaded('user'));
        $this->assertTrue($first->relationLoaded('certification'));
        $this->assertSame($enrollment->user->name, $first->user->name);
        $this->assertSame($cert->name, $first->certification->name);
    }

    public function test_only_passed_and_learning_enrollments_are_displayed(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        $this->attachCoach($cert, $coach);
        Enrollment::factory()->for($cert)->learning()->create();
        Enrollment::factory()->for($cert)->passed()->create(['passed_at' => now()]);
        Enrollment::factory()->for($cert)->failed()->create();

        $vm = app(FetchCoachDashboardAction::class)($coach);

        $statuses = $vm->assignedEnrollments->map(fn (Enrollment $e) => $e->status)->all();
        $this->assertNotContains(EnrollmentStatus::Failed, $statuses);
    }

    public function test_assigned_enrollment_filters_and_existing_order_are_preserved(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $published = Certification::factory()->published()->create();
        $archived = Certification::factory()->archived()->create();
        $former = Certification::factory()->published()->create();
        $this->attachCoach($published, $coach);
        $this->attachCoach($archived, $coach);
        $this->attachCoach($former, $coach);
        $former->coaches()->updateExistingPivot($coach->id, ['unassigned_at' => now()]);

        $learning = Enrollment::factory()->for($published)->learning()->create();
        $passed = Enrollment::factory()->for($archived)->passed()->create();
        Enrollment::factory()->for($published)->failed()->create();
        Enrollment::factory()->for($published)->learning()->create()->delete();
        Enrollment::factory()->for($former)->learning()->create();

        // 改修前と同じ取得条件（明示的なソートなし）で並びを比較する。
        $original = Enrollment::query()
            ->whereIn('certification_id', $coach->coachingCertificationIds())
            ->whereIn('status', [EnrollmentStatus::Learning, EnrollmentStatus::Passed])
            ->get()->pluck('id')->all();

        $rows = app(FetchCoachDashboardAction::class)($coach)->assignedEnrollments;
        $this->assertSame($original, $rows->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$learning->id, $passed->id], $rows->pluck('id')->all());
    }

    public function test_assigned_enrollment_query_count_is_constant_as_rows_increase(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        $this->attachCoach($cert, $coach);

        $measure = function () use ($coach): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $rows = app(FetchCoachDashboardAction::class)($coach)->assignedEnrollments;
                // Blade と同様に各行の関連情報へアクセスした場合のクエリも計測する。
                foreach ($rows as $row) {
                    $this->assertNotNull($row->user->name);
                    $this->assertNotNull($row->certification->name);
                    $row->last_activity_at;
                }

                return [$rows->count(), count(DB::getQueryLog())];
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
        };

        Enrollment::factory()->for($cert)->learning()->count(2)->create();
        [$smallCount, $smallQueries] = $measure();
        Enrollment::factory()->for($cert)->learning()->count(18)->create();
        [$largeCount, $largeQueries] = $measure();

        $this->assertSame(2, $smallCount);
        $this->assertSame(20, $largeCount);
        $this->assertSame($smallQueries, $largeQueries, "担当受講生2件: {$smallQueries} queries / 20件: {$largeQueries} queries");
    }

    public function test_today_and_tomorrow_meetings_are_scoped_to_coach(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        $this->attachCoach($cert, $coach);
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($cert)->for($student)->learning()->create();

        Meeting::factory()->state([
            'coach_id' => $coach->id,
            'student_id' => $student->id,
            'enrollment_id' => $enrollment->id,
            'status' => MeetingStatus::Reserved,
            'scheduled_at' => now()->addHours(2),
        ])->create();
        Meeting::factory()->state([
            'coach_id' => $coach->id,
            'student_id' => $student->id,
            'enrollment_id' => $enrollment->id,
            'status' => MeetingStatus::Reserved,
            'scheduled_at' => now()->addDays(2),
        ])->create();

        $vm = app(FetchCoachDashboardAction::class)($coach);

        $this->assertCount(1, $vm->todayAndTomorrowMeetings);
    }

    public function test_unread_chat_count_uses_service(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();

        $mock = Mockery::mock(ChatUnreadCountService::class);
        $mock->shouldReceive('roomCountForUser')->with(Mockery::on(fn (User $u) => $u->id === $coach->id))->andReturn(7);
        $this->app->instance(ChatUnreadCountService::class, $mock);

        $vm = app(FetchCoachDashboardAction::class)($coach);

        $this->assertSame(7, $vm->unreadChatCount);
    }

    public function test_view_model_does_not_carry_v3_dropped_properties(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();

        $vm = app(FetchCoachDashboardAction::class)($coach);

        $this->assertFalse(property_exists($vm, 'aggregatedWeakCategories'));
        $this->assertFalse(property_exists($vm, 'recentEnrollmentNotes'));
        $this->assertFalse(property_exists($vm, 'stagnationList'));
    }

    public function test_safe_returns_null_when_unread_chat_service_throws(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();

        $mock = Mockery::mock(ChatUnreadCountService::class);
        $mock->shouldReceive('roomCountForUser')->andThrow(new \RuntimeException('boom'));
        $this->app->instance(ChatUnreadCountService::class, $mock);

        $vm = app(FetchCoachDashboardAction::class)($coach);

        $this->assertNull($vm->unreadChatCount);
    }

    private function attachCoach(Certification $certification, User $coach): void
    {
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => User::factory()->admin()->create()->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
    }
}
