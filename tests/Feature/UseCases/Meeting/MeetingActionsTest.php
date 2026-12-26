<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\MeetingStatus;
use App\Enums\NotificationType;
use App\Exceptions\MeetingQuota\InsufficientMeetingQuotaException;
use App\Exceptions\Mentoring\MeetingAlreadyStartedException;
use App\Exceptions\Mentoring\MeetingNoAvailableCoachException;
use App\Exceptions\Mentoring\MeetingStatusTransitionException;
use App\Mail\InteractionNotificationMail;
use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\MeetingMemo;
use App\Models\MeetingQuotaTransaction;
use App\Models\User;
use App\Services\GoogleCalendarService;
use App\Services\MeetingQuotaService;
use App\UseCases\Meeting\CancelAction;
use App\UseCases\Meeting\CreateFallbackAction;
use App\UseCases\Meeting\FetchAvailabilityAction;
use App\UseCases\Meeting\IndexAction;
use App\UseCases\Meeting\IndexAsCoachAction;
use App\UseCases\Meeting\ShowAction;
use App\UseCases\Meeting\StoreAction;
use App\UseCases\Meeting\UpsertMemoAction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

class MeetingActionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
    }

    private function context(int $quota = 3): array
    {
        $certification = Certification::factory()->published()->create();
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => $quota]);
        $coach = User::factory()->coach()->inProgress()->create(['meeting_url' => 'https://meet.example.test/ta02']);
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => User::factory()->admin()->create()->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '12:00:00')->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();
        $slot = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0);

        return [$student, $coach, $enrollment, $slot];
    }

    public function test_student_index_returns_own_meetings_filter_order_and_remaining_quota(): void
    {
        [$student, $coach, $enrollment] = $this->context();
        $earlier = Meeting::factory()->forEnrollment($enrollment)->forCoach($coach)->reserved()->create([
            'scheduled_at' => now()->addDays(1),
        ]);
        $later = Meeting::factory()->forEnrollment($enrollment)->forCoach($coach)->reserved()->create([
            'scheduled_at' => now()->addDays(2),
        ]);
        $past = Meeting::factory()->forEnrollment($enrollment)->forCoach($coach)->canceled()->create([
            'scheduled_at' => now()->subDay(),
        ]);
        Meeting::factory()->forCoach($coach)->create(['scheduled_at' => now()->addDays(3)]);
        $action = app(IndexAction::class);
        $upcoming = $action($student);
        $this->assertSame([$later->id, $earlier->id], $upcoming['meetings']->pluck('id')->all());
        $this->assertSame(20, $upcoming['meetings']->perPage());
        $this->assertSame('upcoming', $upcoming['filter']);
        $this->assertSame(3, $upcoming['meetingsRemaining']);
        $this->assertSame([$past->id], $action($student, 'past')['meetings']->pluck('id')->all());
        $this->assertSame([$later->id, $earlier->id, $past->id], $action($student, 'all')['meetings']->pluck('id')->all());
        $this->assertTrue($upcoming['meetings']->first()->relationLoaded('coach'));
        $this->assertTrue($upcoming['meetings']->first()->enrollment->relationLoaded('certification'));
    }

    public function test_coach_index_preserves_owner_scope_order_and_optional_filters(): void
    {
        [$student, $coach, $enrollment] = $this->context();
        $early = Meeting::factory()->forEnrollment($enrollment)->forCoach($coach)->reserved()->create([
            'scheduled_at' => now()->addDay(),
        ]);
        $otherEnrollment = Enrollment::factory()->learning()->create();
        $late = Meeting::factory()->forEnrollment($otherEnrollment)->forCoach($coach)->reserved()->create([
            'scheduled_at' => now()->addDays(2),
        ]);
        $past = Meeting::factory()->forEnrollment($enrollment)->forCoach($coach)->completed()->create([
            'scheduled_at' => now()->subDay(),
        ]);
        Meeting::factory()->forEnrollment($enrollment)->create(['scheduled_at' => now()->addDays(3)]);
        $action = app(IndexAsCoachAction::class);

        $this->assertSame([$early->id, $late->id], $action($coach)['meetings']->pluck('id')->all());
        $this->assertSame([$late->id, $early->id, $past->id], $action($coach, 'all')['meetings']->pluck('id')->all());
        $this->assertSame([$past->id], $action($coach, 'past')['meetings']->pluck('id')->all());
        $filtered = $action($coach, 'all', $student->id, $enrollment->id);
        $this->assertSame([$early->id, $past->id], $filtered['meetings']->pluck('id')->all());
        $this->assertSame($student->id, $filtered['studentFilter']);
        $this->assertSame($enrollment->id, $filtered['enrollmentFilter']);
        $this->assertTrue($filtered['meetings']->first()->relationLoaded('student'));
    }

    public function test_show_action_loads_all_existing_detail_relations(): void
    {
        [$student, $coach, $enrollment] = $this->context();
        $meeting = Meeting::factory()->forEnrollment($enrollment)->forCoach($coach)->canceled()->create([
            'canceled_by_user_id' => $student->id,
        ]);
        $result = app(ShowAction::class)($meeting->fresh());

        $this->assertSame($meeting->id, $result->id);
        foreach (['enrollment', 'coach', 'student', 'canceledBy', 'meetingMemo'] as $relation) {
            $this->assertTrue($result->relationLoaded($relation));
        }
        $this->assertTrue($result->enrollment->relationLoaded('certification'));
        $this->assertSame($student->id, $result->canceledBy->id);
        $this->assertNull($result->meetingMemo);
    }

    public function test_fallback_action_only_returns_own_learning_and_passed_enrollments(): void
    {
        [$student, , $learning] = $this->context();
        $passed = Enrollment::factory()->for($student, 'user')->passed()->create();
        Enrollment::factory()->for($student, 'user')->failed()->create();
        Enrollment::factory()->learning()->create();
        $action = app(CreateFallbackAction::class);
        $rows = $action($student);

        $this->assertEqualsCanonicalizing([$learning->id, $passed->id], $rows->pluck('id')->all());
        $this->assertTrue($rows->every(fn (Enrollment $item) => $item->relationLoaded('certification')));
        $this->assertTrue($action(null)->isEmpty());
    }

    public function test_availability_action_preserves_payload_and_excludes_booked_slot(): void
    {
        [, $coach, $enrollment, $slot] = $this->context();
        Meeting::factory()->forEnrollment($enrollment)->forCoach($coach)->reserved()->create(['scheduled_at' => $slot]);
        $result = app(FetchAvailabilityAction::class)($enrollment, $slot->copy()->startOfDay());

        $this->assertSame($slot->toDateString(), $result['date']);
        $this->assertSame([
            [
                'slot_start' => $slot->copy()->subHour()->toIso8601String(),
                'slot_end' => $slot->toIso8601String(),
                'available_coach_count' => 1,
            ],
            [
                'slot_start' => $slot->copy()->addHour()->toIso8601String(),
                'slot_end' => $slot->copy()->addHours(2)->toIso8601String(),
                'available_coach_count' => 1,
            ],
        ], $result['slots']);
    }

    #[Group('external-api')]
    public function test_store_and_cancel_keep_quota_changes_atomic_and_call_calendar_after_transaction(): void
    {
        [$student, $coach, $enrollment, $slot] = $this->context();
        $transactionLevel = DB::transactionLevel();
        $this->partialMock(GoogleCalendarService::class, function (MockInterface $mock) use ($student, $transactionLevel) {
            $mock->shouldReceive('meetingReserved')->once()->andReturnUsing(function (Meeting $meeting) use ($student, $transactionLevel): void {
                $this->assertSame($transactionLevel, DB::transactionLevel());
                $this->assertSame(MeetingStatus::Reserved, $meeting->fresh()->status);
                $this->assertSame(2, app(MeetingQuotaService::class)->remaining($student));
            });
            $mock->shouldReceive('meetingCanceled')->once()->andReturnUsing(function (Meeting $meeting) use ($student, $transactionLevel): void {
                $this->assertSame($transactionLevel, DB::transactionLevel());
                $this->assertSame(MeetingStatus::Canceled, $meeting->fresh()->status);
                $this->assertSame(3, app(MeetingQuotaService::class)->remaining($student));
            });
        });

        $meeting = app(StoreAction::class)($enrollment, $slot, '相談内容');
        $this->assertSame($coach->id, $meeting->coach_id);
        $this->assertSame($student->id, $meeting->student_id);
        $this->assertSame($coach->meeting_url, $meeting->meeting_url_snapshot);
        $this->assertSame('相談内容', $meeting->topic);
        $this->assertSame(MeetingQuotaTransactionType::Consumed, $meeting->quotaTransaction->type);
        $this->assertSame(-1, $meeting->quotaTransaction->amount);
        $this->assertSame(2, app(MeetingQuotaService::class)->remaining($student));
        $this->assertSame(NotificationType::MeetingReserved->value, $coach->notifications()->sole()->data['notification_type']);

        $result = app(CancelAction::class)($meeting, $coach);
        $this->assertSame(MeetingStatus::Canceled, $result->status);
        $this->assertSame($coach->id, $result->canceled_by_user_id);
        $this->assertNotNull($result->canceled_at);
        $this->assertSame(3, app(MeetingQuotaService::class)->remaining($student));
        $this->assertDatabaseHas('meeting_quota_transactions', [
            'user_id' => $student->id, 'related_meeting_id' => $meeting->id, 'type' => 'refunded', 'amount' => 1,
        ]);
        $this->assertSame(NotificationType::MeetingCanceled->value, $student->notifications()->sole()->data['notification_type']);
        Mail::assertSent(InteractionNotificationMail::class, 2);
    }

    public function test_store_rejects_insufficient_quota_without_creating_meeting_or_notification(): void
    {
        [$student, $coach, $enrollment, $slot] = $this->context(0);

        try {
            app(StoreAction::class)($enrollment, $slot, '残数なし');
            $this->fail('Expected insufficient quota');
        } catch (InsufficientMeetingQuotaException) {
            $this->assertDatabaseCount('meetings', 0);
            $this->assertDatabaseCount('meeting_quota_transactions', 0);
            $this->assertSame(0, app(MeetingQuotaService::class)->remaining($student));
            $this->assertSame(0, $coach->notifications()->count());
            Mail::assertNothingSent();
        }
    }

    public function test_store_does_not_reuse_canceled_coach_slot(): void
    {
        [$student, $coach, $enrollment, $slot] = $this->context();
        Meeting::factory()->forEnrollment($enrollment)->forCoach($coach)->canceled()->create(['scheduled_at' => $slot]);

        try {
            app(StoreAction::class)($enrollment, $slot, '重複予約');
            $this->fail('Expected booking conflict');
        } catch (MeetingNoAvailableCoachException) {
            $this->assertDatabaseCount('meetings', 1);
            $this->assertSame(3, app(MeetingQuotaService::class)->remaining($student));
            $this->assertSame(0, $coach->notifications()->count());
            Mail::assertNothingSent();
        }
    }

    public function test_store_rolls_back_meeting_if_quota_transaction_insert_fails(): void
    {
        [$student, $coach, $enrollment, $slot] = $this->context();
        MeetingQuotaTransaction::creating(fn () => throw new RuntimeException('consume failure'));

        try {
            app(StoreAction::class)($enrollment, $slot, 'ロールバック');
            $this->fail('Expected quota failure');
        } catch (RuntimeException $exception) {
            $this->assertSame('consume failure', $exception->getMessage());
            $this->assertDatabaseCount('meetings', 0);
            $this->assertDatabaseCount('meeting_quota_transactions', 0);
            $this->assertSame(3, app(MeetingQuotaService::class)->remaining($student));
            $this->assertSame(0, $coach->notifications()->count());
            Mail::assertNothingSent();
        }
    }

    public function test_cancel_does_not_refund_twice_even_with_stale_meeting_model(): void
    {
        [$student, $coach, $enrollment, $slot] = $this->context();
        $meeting = app(StoreAction::class)($enrollment, $slot, 'キャンセル');
        app(CancelAction::class)($meeting, $student);

        try {
            app(CancelAction::class)($meeting, $student);
            $this->fail('Expected already canceled rejection');
        } catch (MeetingStatusTransitionException) {
            $this->assertSame(3, app(MeetingQuotaService::class)->remaining($student));
            $this->assertSame(1, MeetingQuotaTransaction::query()->where('related_meeting_id', $meeting->id)->where('type', 'refunded')->count());
            $this->assertSame(2, $coach->notifications()->count());
        }
    }

    public function test_cancel_rejects_started_meeting_without_refund(): void
    {
        [$student, $coach, $enrollment] = $this->context();
        $meeting = Meeting::factory()->forEnrollment($enrollment)->forCoach($coach)->reserved()->create([
            'scheduled_at' => now()->subMinute(),
        ]);

        try {
            app(CancelAction::class)($meeting, $student);
            $this->fail('Expected started meeting rejection');
        } catch (MeetingAlreadyStartedException) {
            $this->assertSame(MeetingStatus::Reserved, $meeting->fresh()->status);
            $this->assertDatabaseCount('meeting_quota_transactions', 0);
            $this->assertSame(0, $coach->notifications()->count());
            Mail::assertNothingSent();
        }
    }

    public function test_cancel_rolls_back_status_if_refund_insert_fails(): void
    {
        [$student, $coach, $enrollment, $slot] = $this->context();
        $meeting = app(StoreAction::class)($enrollment, $slot, '返却失敗');
        MeetingQuotaTransaction::creating(fn () => throw new RuntimeException('refund failure'));

        try {
            app(CancelAction::class)($meeting, $student);
            $this->fail('Expected refund failure');
        } catch (RuntimeException $exception) {
            $this->assertSame('refund failure', $exception->getMessage());
            $fresh = $meeting->fresh();
            $this->assertSame(MeetingStatus::Reserved, $fresh->status);
            $this->assertNull($fresh->canceled_at);
            $this->assertNull($fresh->canceled_by_user_id);
            $this->assertSame(2, app(MeetingQuotaService::class)->remaining($student));
            $this->assertDatabaseMissing('meeting_quota_transactions', ['related_meeting_id' => $meeting->id, 'type' => 'refunded']);
            $this->assertSame(1, $coach->notifications()->count());
        }
    }

    public function test_mail_failure_does_not_rollback_reservation_or_cancellation(): void
    {
        [$student, $coach, $enrollment, $slot] = $this->context();
        // 故障したメール配送だけを模擬し、アプリ内通知と面談 DB 処理は実物を使用。
        Mail::shouldReceive('to')->twice()->andThrow(new RuntimeException('mail failure'));
        $meeting = app(StoreAction::class)($enrollment, $slot, 'メール障害');
        $this->assertSame(MeetingStatus::Reserved, $meeting->fresh()->status);
        $this->assertSame(2, app(MeetingQuotaService::class)->remaining($student));

        $canceled = app(CancelAction::class)($meeting, $coach);
        $this->assertSame(MeetingStatus::Canceled, $canceled->status);
        $this->assertSame(3, app(MeetingQuotaService::class)->remaining($student));
        $this->assertSame(1, $coach->notifications()->count());
        $this->assertSame(1, $student->notifications()->count());
    }

    public function test_memo_creates_updates_and_rejects_canceled_meeting(): void
    {
        [$student, $coach, $enrollment] = $this->context();
        $meeting = Meeting::factory()->forEnrollment($enrollment)->forCoach($coach)->reserved()->create();
        $action = app(UpsertMemoAction::class);
        $created = $action($meeting, '事前メモ');
        $meeting->update(['status' => MeetingStatus::Completed]);
        $updated = $action($meeting, '面談後メモ');
        $this->assertSame($created->id, $updated->id);
        $this->assertSame('面談後メモ', $updated->body);
        $this->assertSame(1, MeetingMemo::query()->where('meeting_id', $meeting->id)->count());

        $canceled = Meeting::factory()->forEnrollment($enrollment)->forCoach($coach)->canceled()->create([
            'scheduled_at' => now()->addDays(20),
        ]);
        try {
            $action($canceled, '保存不可');
            $this->fail('Expected canceled memo rejection');
        } catch (MeetingStatusTransitionException) {
            $this->assertDatabaseMissing('meeting_memos', ['meeting_id' => $canceled->id]);
        }
    }
}
