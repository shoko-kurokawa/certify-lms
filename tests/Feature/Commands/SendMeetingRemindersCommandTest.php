<?php

declare(strict_types=1);

namespace Tests\Feature\Commands;

use App\Console\Kernel;
use App\Enums\MeetingReminderWindow;
use App\Enums\MeetingStatus;
use App\Enums\NotificationType;
use App\Jobs\Notifications\DeliverMeetingReminderJob;
use App\Mail\InteractionNotificationMail;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\MeetingReminderDelivery;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\PendingMail;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Mockery;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class SendMeetingRemindersCommandTest extends TestCase
{
    use RefreshDatabase;

    private function at(string $time): void
    {
        $this->travelTo(Carbon::parse($time, 'Asia/Tokyo'));
    }

    private function meeting(string $start, array $attributes = [], ?User $student = null, ?User $coach = null): Meeting
    {
        $student ??= User::factory()->student()->create();
        $coach ??= User::factory()->coach()->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->learning()->create();

        return Meeting::factory()->reserved()->forEnrollment($enrollment)->forCoach($coach)->create(array_merge([
            'scheduled_at' => Carbon::parse($start, 'Asia/Tokyo'),
        ], $attributes));
    }

    private function runWindow(string $window, int $code = 0): void
    {
        $this->artisan('notifications:send-meeting-reminders', ['--window' => $window])->assertExitCode($code);
    }

    private function queuedReminder(Meeting $meeting, User $user): DeliverMeetingReminderJob
    {
        $receipt = MeetingReminderDelivery::where('meeting_id', $meeting->id)
            ->where('user_id', $user->id)->sole();

        return Queue::pushed(DeliverMeetingReminderJob::class,
            fn (DeliverMeetingReminderJob $job) => $job->receiptId === $receipt->id)->sole();
    }

    private function assertJobFails(DeliverMeetingReminderJob $job): void
    {
        try {
            app()->call([$job, 'handle']);
            $this->fail('Worker must receive an exception to retry the job.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('failed', $e->getMessage());
        }
    }

    private function assertReceipt(Meeting $meeting, User $user, MeetingReminderWindow $window): void
    {
        $notification = $user->notifications()->get()->first(fn ($item) =>
            ($item->data['target_id'] ?? null) === $meeting->id
                && ($item->data['reminder_window'] ?? null) === $window->value);
        $this->assertNotNull($notification);
        $this->assertSame(NotificationType::MeetingReminder->value, $notification->data['notification_type']);
        $this->assertSame($window->title(), $notification->data['title']);
        $this->assertStringContainsString($meeting->scheduled_at->format('Y/m/d H:i'), $notification->data['body']);
        $receipt = MeetingReminderDelivery::where('meeting_id', $meeting->id)
            ->where('user_id', $user->id)->where('window', $window->value)->sole();
        $this->assertNotNull($receipt->database_sent_at);
        $this->assertNotNull($receipt->mail_sent_at);
        Mail::assertSent(InteractionNotificationMail::class, fn ($mail) =>
            $mail->hasTo($user->email)
                && $mail->notificationType === NotificationType::MeetingReminder
                && $mail->title === $window->title());
    }

    public function test_invalid_or_missing_window_is_rejected(): void
    {
        Mail::fake();
        $this->artisan('notifications:send-meeting-reminders')->assertExitCode(2);
        $this->runWindow('invalid', 2);
        $this->assertDatabaseCount('meeting_reminder_deliveries', 0);
        Mail::assertNothingSent();
    }

    public function test_schedule_registers_eve_at_18_and_one_hour_every_five_minutes_in_jst(): void
    {
        $schedule = new Schedule('Asia/Tokyo');
        $kernel = app(\Illuminate\Contracts\Console\Kernel::class);
        $method = new ReflectionMethod(Kernel::class, 'schedule');
        $method->invoke($kernel, $schedule);
        $events = collect($schedule->events())->filter(fn ($event) => str_contains($event->command ?? '', 'notifications:send-meeting-reminders'));
        $this->assertCount(2, $events);
        $eve = $events->first(fn ($event) => str_contains($event->command, '--window=eve'));
        $hour = $events->first(fn ($event) => str_contains($event->command, '--window=one_hour_before'));
        // Scheduler は引数を引用符で囲むことがあるので、その場合にも検証できるよう正規化する。
        if ($eve === null || $hour === null) {
            $eve = $events->first(fn ($event) => str_contains($event->command, 'eve'));
            $hour = $events->first(fn ($event) => str_contains($event->command, 'one_hour_before'));
        }
        $this->assertSame('0 18 * * *', $eve->expression);
        $this->assertSame('*/5 * * * *', $hour->expression);
        $this->assertSame('Asia/Tokyo', $eve->timezone);
        $this->assertSame('Asia/Tokyo', $hour->timezone);
        $this->assertTrue($eve->withoutOverlapping);
        $this->assertTrue($hour->withoutOverlapping);
    }

    public function test_eve_delivers_only_reserved_meetings_starting_tomorrow_to_both_parties(): void
    {
        Mail::fake();
        $this->at('2026-12-26 18:00:00');
        $first = $this->meeting('2026-12-27 00:00:00');
        $last = $this->meeting('2026-12-27 23:59:59');
        $excluded = [
            $this->meeting('2026-12-26 23:59:59'),
            $this->meeting('2026-12-28 00:00:00'),
            $this->meeting('2026-12-27 10:00:00', ['status' => MeetingStatus::Canceled->value]),
            $this->meeting('2026-12-27 11:00:00', ['status' => MeetingStatus::Completed->value]),
        ];
        $outsider = User::factory()->student()->create();
        $this->runWindow('eve');
        foreach ([$first, $last] as $meeting) {
            $this->assertReceipt($meeting, $meeting->student, MeetingReminderWindow::Eve);
            $this->assertReceipt($meeting, $meeting->coach, MeetingReminderWindow::Eve);
        }
        foreach ($excluded as $meeting) {
            $this->assertSame(0, $meeting->student->notifications()->count());
            $this->assertSame(0, $meeting->coach->notifications()->count());
        }
        $this->assertSame(0, $outsider->notifications()->count());
        $this->assertDatabaseCount('meeting_reminder_deliveries', 4);
        Mail::assertSentCount(4);
    }

    public function test_reservation_created_after_eve_cutoff_is_not_backfilled(): void
    {
        Mail::fake();
        $this->at('2026-12-26 18:05:00');
        $late = $this->meeting('2026-12-27 09:00:00');
        $early = $this->meeting('2026-12-27 10:00:00', [
            'created_at' => Carbon::parse('2026-12-26 17:59:59', 'Asia/Tokyo'),
        ]);
        $this->runWindow('eve');
        $this->assertSame(0, $late->student->notifications()->count());
        $this->assertSame(0, $late->coach->notifications()->count());
        $this->assertReceipt($early, $early->student, MeetingReminderWindow::Eve);
        Mail::assertSentCount(2);

        $this->at('2026-12-27 08:00:00');
        $this->runWindow('one_hour_before');
        $this->assertReceipt($late, $late->student, MeetingReminderWindow::OneHourBefore);
        $this->assertReceipt($late, $late->coach, MeetingReminderWindow::OneHourBefore);
        Mail::assertSentCount(4);
    }

    public function test_one_hour_window_includes_exact_55_and_65_minute_boundaries_only(): void
    {
        Mail::fake();
        $this->at('2026-12-26 10:00:00');
        $first = $this->meeting('2026-12-26 10:55:00');
        $last = $this->meeting('2026-12-26 11:05:00');
        $excluded = [
            $this->meeting('2026-12-26 10:54:59'),
            $this->meeting('2026-12-26 11:05:01'),
            $this->meeting('2026-12-26 09:59:59'),
            $this->meeting('2026-12-26 11:00:00', ['status' => MeetingStatus::Canceled->value]),
        ];
        $this->runWindow('one_hour_before');
        foreach ([$first, $last] as $meeting) {
            $this->assertReceipt($meeting, $meeting->student, MeetingReminderWindow::OneHourBefore);
            $this->assertReceipt($meeting, $meeting->coach, MeetingReminderWindow::OneHourBefore);
        }
        foreach ($excluded as $meeting) {
            $this->assertSame(0, $meeting->student->notifications()->count());
            $this->assertSame(0, $meeting->coach->notifications()->count());
        }
        Mail::assertSentCount(4);
    }

    public function test_only_active_student_and_coach_in_the_correct_roles_receive_reminders(): void
    {
        Mail::fake();
        $this->at('2026-12-26 10:00:00');
        $excludedStudents = [
            User::factory()->student()->graduated()->create(),
            User::factory()->student()->withdrawn()->create(),
            User::factory()->student()->invited()->create(),
            User::factory()->admin()->create(),
        ];
        $deleted = User::factory()->student()->create();
        $excludedStudents[] = $deleted;
        foreach ($excludedStudents as $student) {
            $this->meeting('2026-12-26 11:00:00', [], $student);
        }
        $deleted->delete();
        $activeStudent = User::factory()->student()->create();
        $inactiveCoach = User::factory()->coach()->withdrawn()->create();
        $this->meeting('2026-12-26 11:00:00', [], $activeStudent, $inactiveCoach);
        $wrongRole = User::factory()->admin()->create();
        $this->meeting('2026-12-26 11:00:00', [], $activeStudent, $wrongRole);

        $this->runWindow('one_hour_before');
        foreach ([...$excludedStudents, $inactiveCoach, $wrongRole] as $excluded) {
            $this->assertSame(0, $excluded->notifications()->count());
        }
        $this->assertSame(2, $activeStudent->notifications()->count());
        Mail::assertSentCount(count($excludedStudents) + 2);
    }

    public function test_repeated_runs_do_not_resend_and_two_windows_are_independent(): void
    {
        Mail::fake();
        $this->at('2026-12-26 18:00:00');
        $meeting = $this->meeting('2026-12-27 10:00:00');
        $this->runWindow('eve');
        $this->runWindow('eve');
        $this->assertDatabaseCount('notifications', 2);
        Mail::assertSentCount(2);
        $this->at('2026-12-27 09:00:00');
        $this->runWindow('one_hour_before');
        $this->at('2026-12-27 09:05:00');
        $this->runWindow('one_hour_before');
        $this->assertDatabaseCount('notifications', 4);
        $this->assertDatabaseCount('meeting_reminder_deliveries', 4);
        Mail::assertSentCount(4);
        $this->assertReceipt($meeting, $meeting->student, MeetingReminderWindow::Eve);
        $this->assertReceipt($meeting, $meeting->student, MeetingReminderWindow::OneHourBefore);
    }

    public function test_mail_failure_retries_only_unsent_mail_and_never_duplicates_database_notification(): void
    {
        Queue::fake();
        $this->at('2026-12-26 10:00:00');
        $meeting = $this->meeting('2026-12-26 11:00:00');
        Mail::shouldReceive('to')->with($meeting->student->email)->once()
            ->andThrow(new RuntimeException('SMTP unavailable'));
        $pending = Mockery::mock(PendingMail::class);
        $pending->shouldReceive('send')->once()->with(Mockery::type(InteractionNotificationMail::class));
        Mail::shouldReceive('to')->with($meeting->coach->email)->once()->andReturn($pending);
        $this->runWindow('one_hour_before');
        $this->assertDatabaseCount('notifications', 0);

        $job = $this->queuedReminder($meeting, $meeting->student);
        $this->assertJobFails($job);
        app()->call([$this->queuedReminder($meeting, $meeting->coach), 'handle']);
        $receipt = MeetingReminderDelivery::where('meeting_id', $meeting->id)
            ->where('user_id', $meeting->student_id)->sole();
        $this->assertNotNull($receipt->database_sent_at);
        $this->assertNull($receipt->mail_sent_at);
        $this->assertDatabaseCount('notifications', 2);

        Mail::fake();
        $this->at('2026-12-26 10:05:00');
        $this->runWindow('one_hour_before');
        Queue::assertPushed(DeliverMeetingReminderJob::class, 2);
        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']);
        $this->assertDatabaseCount('notifications', 2);
        $this->assertNotNull($receipt->fresh()->mail_sent_at);
        Mail::assertSent(InteractionNotificationMail::class, fn ($mail) => $mail->hasTo($meeting->student->email));
        Mail::assertSentCount(1);
    }

    public function test_database_failure_retries_only_failed_recipient(): void
    {
        Queue::fake();
        Mail::fake();
        $this->at('2026-12-26 10:00:00');
        $meeting = $this->meeting('2026-12-26 11:00:00');
        $fail = true;
        Event::listen(NotificationSending::class, function ($event) use ($meeting, &$fail): void {
            if ($fail && $event->notifiable->id === $meeting->student_id) {
                throw new RuntimeException('database failure');
            }
        });
        $this->runWindow('one_hour_before');
        $job = $this->queuedReminder($meeting, $meeting->student);
        $this->assertJobFails($job);
        app()->call([$this->queuedReminder($meeting, $meeting->coach), 'handle']);
        $this->assertSame(0, $meeting->student->notifications()->count());
        $this->assertSame(1, $meeting->coach->notifications()->count());
        Mail::assertSentCount(1);
        $fail = false;
        $this->at('2026-12-26 10:10:00');
        app()->call([$job, 'handle']);
        $this->assertSame(1, $meeting->student->notifications()->count());
        $this->assertSame(1, $meeting->coach->notifications()->count());
        Mail::assertSentCount(2);
    }

    public function test_delayed_jobs_deliver_before_start_but_skip_canceled_started_or_inactive_recipients(): void
    {
        Queue::fake();
        Mail::fake();
        $this->at('2026-12-26 10:00:00');
        $outside = $this->meeting('2026-12-26 10:55:00');
        $canceled = $this->meeting('2026-12-26 11:00:00');
        $started = $this->meeting('2026-12-26 11:05:00');
        $withdrawn = $this->meeting('2026-12-26 11:00:00');
        $this->runWindow('one_hour_before');
        $this->assertDatabaseCount('notifications', 0);
        Queue::assertPushed(DeliverMeetingReminderJob::class, 8);
        $canceled->update(['status' => MeetingStatus::Canceled->value]);
        $withdrawn->student->update(['status' => 'withdrawn']);
        // 10:55 の面談は抽出の時間窓から外れたが、開始前のため送信可能。
        $this->at('2026-12-26 10:10:00');
        app()->call([$this->queuedReminder($outside, $outside->student), 'handle']);
        app()->call([$this->queuedReminder($canceled, $canceled->student), 'handle']);
        app()->call([$this->queuedReminder($withdrawn, $withdrawn->student), 'handle']);
        $this->at('2026-12-26 11:05:00');
        app()->call([$this->queuedReminder($started, $started->student), 'handle']);
        $this->assertSame(1, $outside->student->notifications()->count());
        $this->assertSame(0, $canceled->student->notifications()->count());
        $this->assertSame(0, $withdrawn->student->notifications()->count());
        $this->assertSame(0, $started->student->notifications()->count());
        $this->assertDatabaseCount('notifications', 1);
        Mail::assertSentCount(1);
    }

    public function test_reminder_click_marks_read_and_redirects_to_recipient_meeting_list(): void
    {
        Mail::fake();
        $this->at('2026-12-26 10:00:00');
        $meeting = $this->meeting('2026-12-26 11:00:00');
        $this->runWindow('one_hour_before');
        $studentNotification = $meeting->student->notifications()->sole();
        $coachNotification = $meeting->coach->notifications()->sole();
        $this->actingAs($meeting->student)->post(route('notifications.markAsRead', $studentNotification))
            ->assertRedirect(route('meetings.index', ['filter' => 'all']));
        $this->actingAs($meeting->coach)->post(route('notifications.markAsRead', $coachNotification))
            ->assertRedirect(route('coach.meetings.index', ['filter' => 'all']));
        $this->assertNotNull($studentNotification->fresh()->read_at);
        $this->assertNotNull($coachNotification->fresh()->read_at);
    }

    public function test_database_unique_constraint_prevents_duplicate_delivery_records(): void
    {
        $meeting = $this->meeting('2026-12-27 10:00:00');
        $attributes = [
            'meeting_id' => $meeting->id,
            'user_id' => $meeting->student_id,
            'window' => MeetingReminderWindow::Eve->value,
        ];
        MeetingReminderDelivery::create($attributes);
        $this->expectException(QueryException::class);
        MeetingReminderDelivery::create($attributes);
    }
}
