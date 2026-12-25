<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Enums\MeetingStatus;
use App\Enums\NotificationType;
use App\Events\ChatMessageSent;
use App\Mail\InteractionNotificationMail;
use App\Models\Certification;
use App\Models\ChatMember;
use App\Models\ChatRoom;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\QaThread;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class NotificationDispatchTest extends TestCase
{
    use RefreshDatabase;

    private function assignCoach(Certification $certification, User $coach): void
    {
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $certification->created_by_user_id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
    }

    private function assertNotification(User $user, NotificationType $type, string $targetId): void
    {
        $notification = $user->unreadNotifications()->sole();
        $this->assertSame($type->value, $notification->data['notification_type']);
        $this->assertSame($targetId, $notification->data['target_id']);
        Mail::assertSent(InteractionNotificationMail::class, fn ($mail) => $mail->hasTo($user->email) && $mail->notificationType === $type);
    }

    public function test_chat_notifies_all_eligible_other_members_and_excludes_ineligible_users(): void
    {
        Event::fake([ChatMessageSent::class]);
        Mail::fake();
        $student = User::factory()->student()->create();
        $coaches = User::factory()->coach()->count(2)->create();
        $graduated = User::factory()->coach()->graduated()->create();
        $withdrawn = User::factory()->coach()->withdrawn()->create();
        $admin = User::factory()->admin()->create();
        $outsider = User::factory()->student()->create();
        $certification = Certification::factory()->published()->create();

        foreach ($coaches as $coach) {
            $this->assignCoach($certification, $coach);
        }

        $enrollment = Enrollment::factory()->for($student)->for($certification)->create();
        $room = ChatRoom::factory()->for($enrollment)->create();

        foreach ([$student, ...$coaches, $graduated, $withdrawn, $admin] as $member) {
            ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $member->id]);
        }

        $this->actingAs($student)->post(route('chat.storeMessage', $room), ['body' => '新しい相談'])
            ->assertRedirect(route('chat.show', $room));
        $this->assertDatabaseHas('chat_messages', ['chat_room_id' => $room->id, 'body' => '新しい相談']);

        foreach ($coaches as $coach) {
            $this->assertNotification($coach, NotificationType::ChatMessageReceived, $room->id);
        }
        foreach ([$student, $graduated, $withdrawn, $admin, $outsider] as $excluded) {
            $this->assertSame(0, $excluded->notifications()->count());
        }
        Mail::assertSentCount(2);
    }

    public function test_qa_reply_notifies_thread_author_and_self_reply_does_not_notify(): void
    {
        Mail::fake();
        $thread = QaThread::factory()->create();
        $coach = User::factory()->coach()->create();
        $this->assignCoach($thread->certification, $coach);

        $this->actingAs($coach)->post(route('qa-board.replies.store', $thread), ['body' => '回答'])
            ->assertRedirect(route('qa-board.show', $thread));
        $this->assertNotification($thread->user, NotificationType::QaReplyReceived, $thread->id);
        $this->assertSame(0, $coach->notifications()->count());

        $this->actingAs($thread->user)->post(route('qa-board.replies.store', $thread), ['body' => '追記'])
            ->assertRedirect(route('qa-board.show', $thread));
        $this->assertSame(1, $thread->user->notifications()->count());
        Mail::assertSentCount(1);
    }

    public function test_qa_reply_to_graduated_author_does_not_create_notification(): void
    {
        Mail::fake();
        $author = User::factory()->student()->graduated()->create();
        $thread = QaThread::factory()->for($author, 'user')->create();
        $student = User::factory()->student()->create();

        $this->actingAs($student)->post(route('qa-board.replies.store', $thread), ['body' => '回答'])
            ->assertRedirect(route('qa-board.show', $thread));
        $this->assertSame(0, $author->notifications()->count());
        Mail::assertNothingSent();
    }

    public function test_booking_notifies_assigned_coach_and_cancellations_notify_other_party(): void
    {
        Mail::fake();
        $student = User::factory()->student()->create(['max_meetings' => 3]);
        $coach = User::factory()->coach()->create(['meeting_url' => 'https://meet.example.com/coach-room']);
        $certification = Certification::factory()->published()->create();
        $this->assignCoach($certification, $coach);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();
        $scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0);

        $this->actingAs($student)->post(route('meetings.store', $enrollment), [
            'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i:s'),
            'topic' => '相談',
        ])->assertRedirect();
        $meeting = Meeting::query()->where('enrollment_id', $enrollment->id)->sole();
        $this->assertNotification($coach, NotificationType::MeetingReserved, $meeting->id);
        $this->assertSame(0, $student->notifications()->count());

        $this->actingAs($coach)->post(route('meetings.cancel', $meeting))->assertRedirect();
        $this->assertSame(MeetingStatus::Canceled, $meeting->fresh()->status);
        $this->assertNotification($student, NotificationType::MeetingCanceled, $meeting->id);
        $this->assertSame(1, $coach->notifications()->count());

        $this->actingAs($student)->post(route('meetings.store', $enrollment), [
            'scheduled_at' => $scheduledAt->copy()->addHour()->format('Y-m-d\TH:i:s'),
            'topic' => '別の相談',
        ])->assertRedirect();
        $second = Meeting::query()->where('enrollment_id', $enrollment->id)->where('status', MeetingStatus::Reserved->value)->sole();
        $this->post(route('meetings.cancel', $second))->assertRedirect();
        $this->assertSame(MeetingStatus::Canceled, $second->fresh()->status);
        $this->assertTrue($coach->notifications()->get()->contains(fn ($notification) => $notification->data['target_id'] === $second->id && $notification->data['notification_type'] === NotificationType::MeetingCanceled->value));
        $this->assertSame(1, $student->notifications()->count());
        Mail::assertSent(InteractionNotificationMail::class, fn ($mail) => $mail->hasTo($coach->email) && $mail->notificationType === NotificationType::MeetingCanceled);
        Mail::assertSentCount(4);
    }

    public function test_mail_failure_keeps_reply_and_database_notification(): void
    {
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('SMTP unavailable'));
        $thread = QaThread::factory()->create();
        $student = User::factory()->student()->create();

        $this->actingAs($student)->post(route('qa-board.replies.store', $thread), ['body' => 'メール障害時の回答'])
            ->assertRedirect(route('qa-board.show', $thread));
        $this->assertDatabaseHas('qa_replies', ['qa_thread_id' => $thread->id, 'body' => 'メール障害時の回答']);
        $this->assertSame(NotificationType::QaReplyReceived->value, $thread->user->unreadNotifications()->sole()->data['notification_type']);
    }

    public function test_invalid_reply_does_not_send_notification(): void
    {
        Mail::fake();
        $thread = QaThread::factory()->create();
        $student = User::factory()->student()->create();
        $this->actingAs($student)->postJson(route('qa-board.replies.store', $thread), ['body' => ''])
            ->assertUnprocessable();
        $this->assertDatabaseCount('notifications', 0);
        Mail::assertNothingSent();
    }
}
