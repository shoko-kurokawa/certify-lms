<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Jobs\Notifications\DeliverNotificationJob;
use App\Jobs\Notifications\FanOutAnnouncementJob;
use App\Mail\InteractionNotificationMail;
use App\Models\Announcement;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\NotificationDelivery;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use App\Services\InteractionNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

final class NotificationQueueTest extends TestCase
{
    use RefreshDatabase;

    private function createAnnouncement(array $overrides = []): Announcement
    {
        $this->actingAs(User::factory()->admin()->create())
            ->post(route('admin.announcements.store'), array_merge([
                'title' => 'キュー配信テスト',
                'body' => '本文',
                'target_type' => 'all_students',
            ], $overrides))->assertRedirect()->assertSessionHas('success', 'お知らせの配信受付完了。配信件数は順次更新されます。');

        return Announcement::sole();
    }

    private function fanOut(): void
    {
        app()->call([Queue::pushed(FanOutAnnouncementJob::class)->sole(), 'handle']);
    }

    private function recipientJob(User $user): DeliverNotificationJob
    {
        $delivery = NotificationDelivery::where('user_id', $user->id)->sole();

        return Queue::pushed(DeliverNotificationJob::class,
            fn ($job) => $job->deliveryId === $delivery->id)->sole();
    }

    private function assertJobFails(DeliverNotificationJob $job, string $message): void
    {
        try {
            app()->call([$job, 'handle']);
            $this->fail('The job must throw so the worker can retry it.');
        } catch (RuntimeException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    public function test_announcement_accepts_one_fanout_and_snapshots_recipients_without_sending(): void
    {
        Queue::fake();
        Mail::fake();
        $students = User::factory()->student()->count(12)->create();
        $announcement = $this->createAnnouncement();

        $this->assertSame(0, $announcement->dispatched_count);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('notification_deliveries', 12);
        Queue::assertPushed(FanOutAnnouncementJob::class, 1);
        Queue::assertNotPushed(DeliverNotificationJob::class);
        Mail::assertNothingSent();

        $this->fanOut();
        $this->fanOut(); // 分配ジョブの再試行でも重複投入しない。
        Queue::assertPushed(DeliverNotificationJob::class, 12);
        $this->assertSame(0, $announcement->fresh()->dispatched_count);
        app()->call([$this->recipientJob($students->first()), 'handle']);
        $this->assertSame(1, $announcement->fresh()->dispatched_count);
        Mail::assertSentCount(1);
    }

    public function test_certification_snapshot_excludes_new_eligible_students_and_skips_changed_recipients(): void
    {
        Queue::fake();
        Mail::fake();
        $certification = Certification::factory()->archived()->create();
        $active = User::factory()->student()->create();
        $withdrawn = User::factory()->student()->create();
        $passed = User::factory()->student()->create();
        foreach ([$active, $withdrawn, $passed] as $student) {
            Enrollment::factory()->for($student)->for($certification)->learning()->create();
        }

        $announcement = $this->createAnnouncement([
            'target_type' => 'certification', 'target_certification_id' => $certification->id,
        ]);
        $withdrawn->update(['status' => 'withdrawn']);
        Enrollment::where('user_id', $passed->id)->where('certification_id', $certification->id)
            ->update(['status' => 'passed']);
        $late = User::factory()->student()->create();
        Enrollment::factory()->for($late)->for($certification)->learning()->create();

        $this->fanOut();
        Queue::assertPushed(DeliverNotificationJob::class, 3);
        foreach ([$active, $withdrawn, $passed] as $student) {
            app()->call([$this->recipientJob($student), 'handle']);
        }
        $this->assertSame(1, $active->notifications()->count());
        $this->assertSame(1, $announcement->fresh()->dispatched_count);
        foreach ([$late, $withdrawn, $passed] as $student) {
            $this->assertSame(0, $student->notifications()->count());
        }
        Mail::assertSentCount(1);
    }

    public function test_database_notification_and_count_survive_mail_failure_and_retry_is_idempotent(): void
    {
        Queue::fake();
        $student = User::factory()->student()->create();
        $announcement = $this->createAnnouncement();
        $this->fanOut();
        $job = $this->recipientJob($student);
        Mail::shouldReceive('to')->with($student->email)->once()->andThrow(new RuntimeException('SMTP unavailable'));
        $this->assertJobFails($job, 'Notification mail delivery failed.');
        $delivery = NotificationDelivery::findOrFail($job->deliveryId);
        $this->assertNotNull($delivery->database_sent_at);
        $this->assertNull($delivery->mail_sent_at);
        $this->assertSame(1, $announcement->fresh()->dispatched_count);
        $this->assertSame(1, $student->notifications()->count());

        Mail::fake();
        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']);
        $this->assertNotNull($delivery->fresh()->mail_sent_at);
        $this->assertSame(1, $announcement->fresh()->dispatched_count);
        $this->assertSame(1, $student->notifications()->count());
        Mail::assertSent(InteractionNotificationMail::class, 1);
    }

    public function test_mail_retry_skips_unsent_channel_if_recipient_has_since_withdrawn(): void
    {
        Queue::fake();
        $student = User::factory()->student()->create();
        $announcement = $this->createAnnouncement();
        $this->fanOut();
        $job = $this->recipientJob($student);
        Mail::shouldReceive('to')->with($student->email)->once()->andThrow(new RuntimeException('SMTP unavailable'));
        $this->assertJobFails($job, 'Notification mail delivery failed.');

        $student->update(['status' => 'withdrawn']);
        Mail::fake();
        app()->call([$job, 'handle']);
        $delivery = NotificationDelivery::findOrFail($job->deliveryId);
        $this->assertNotNull($delivery->skipped_at);
        $this->assertNotNull($delivery->database_sent_at);
        $this->assertNull($delivery->mail_sent_at);
        $this->assertSame(1, $announcement->fresh()->dispatched_count);
        $this->assertSame(1, $student->notifications()->count());
        Mail::assertNothingSent();
    }

    public function test_database_failure_is_retryable_and_does_not_rollback_other_recipient(): void
    {
        Queue::fake();
        Mail::fake();
        $failed = User::factory()->student()->create();
        $other = User::factory()->student()->create();
        $announcement = $this->createAnnouncement();
        $this->fanOut();
        $fail = true;
        Event::listen(NotificationSending::class, function ($event) use ($failed, &$fail): void {
            if ($fail && $event->notifiable->id === $failed->id) {
                throw new RuntimeException('Temporary database failure');
            }
        });

        $job = $this->recipientJob($failed);
        $this->assertJobFails($job, 'Database notification delivery failed.');
        app()->call([$this->recipientJob($other), 'handle']);
        $this->assertSame(1, $announcement->fresh()->dispatched_count);
        $this->assertSame(0, $failed->notifications()->count());
        $this->assertSame(1, $other->notifications()->count());
        $fail = false;
        app()->call([$job, 'handle']);
        $this->assertSame(2, $announcement->fresh()->dispatched_count);
        Mail::assertSentCount(2);
    }

    public function test_interaction_queues_only_after_commit_and_skips_ineligible_at_execution(): void
    {
        Queue::fake();
        Mail::fake();
        $meeting = Meeting::factory()->reserved()->create();
        $service = app(InteractionNotificationService::class);

        DB::beginTransaction();
        $service->meetingReserved($meeting);
        Queue::assertNothingPushed();
        DB::rollBack();
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('notification_deliveries', 0);

        DB::transaction(function () use ($service, $meeting): void {
            $service->meetingReserved($meeting);
            Queue::assertNothingPushed();
        });
        Queue::assertPushed(DeliverNotificationJob::class, 1);
        $this->assertDatabaseCount('notifications', 0);
        $meeting->coach->update(['status' => 'withdrawn']);
        app()->call([$this->recipientJob($meeting->coach), 'handle']);
        $this->assertDatabaseCount('notifications', 0);
        Mail::assertNothingSent();
    }

    public function test_real_database_queue_holds_job_until_worker_and_preserves_retry_policy(): void
    {
        config(['queue.notification_connection' => 'database']);
        Mail::fake();
        $thread = QaThread::factory()->create();
        $reply = QaReply::factory()->for($thread, 'thread')->create();
        app(InteractionNotificationService::class)->qaReplyReceived($reply);

        $row = DB::table('jobs')->where('queue', 'notifications')->sole();
        $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(3, $payload['maxTries']);
        $this->assertSame('5,15', $payload['backoff']);
        $this->assertSame(60, $payload['timeout']);
        $this->assertSame(0, $thread->user->notifications()->count());
        Mail::assertNothingSent();

        // 実際の DB queue を同一プロセスで1件処理する（Sail の手動確認でも worker を使用）。
        $this->artisan('queue:work', [
            'connection' => 'database', '--queue' => 'notifications', '--once' => true, '--sleep' => 0,
        ])->assertExitCode(0);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame(1, $thread->user->notifications()->count());
        Mail::assertSentCount(1);
    }
}
