<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Enums\CertificationStatus;
use App\Enums\NotificationType;
use App\Models\ChatMember;
use App\Models\ChatRoom;
use App\Models\Meeting;
use App\Models\QaThread;
use App\Models\User;
use App\Notifications\InteractionNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;
use Tests\TestCase;

class NotificationControllerTest extends TestCase
{
    use RefreshDatabase;

    private function notify(User $user, NotificationType $type, string $targetId): DatabaseNotification
    {
        $user->notifyNow(new InteractionNotification($type, $targetId));

        return $user->notifications()->firstOrFail();
    }

    public function test_list_shows_only_own_notifications_and_unread_tab_paginates(): void
    {
        $user = User::factory()->student()->create();
        $other = User::factory()->student()->create();
        $otherNotification = $this->notify($other, NotificationType::MeetingCanceled, (string) Str::ulid());

        for ($i = 0; $i < 23; $i++) {
            $user->notifyNow(new InteractionNotification(NotificationType::QaReplyReceived, (string) Str::ulid()));
        }
        $read = $user->notifications()->firstOrFail();
        $read->markAsRead();

        $this->actingAs($user)->get(route('notifications.index'))->assertOk()
            ->assertViewHas('notifications', fn ($rows) => $rows->total() === 23 && $rows->count() === 20)
            ->assertViewHas('unreadCount', 22)
            ->assertDontSee($otherNotification->id)
            ->assertSee('通知 (22 件未読)')
            ->assertSee('通知');
        $this->get(route('notifications.index', ['tab' => 'unread', 'page' => 2]))
            ->assertOk()
            ->assertViewHas('notifications', fn ($rows) => $rows->total() === 22 && $rows->count() === 2 && ! $rows->contains('id', $read->id))
            ->assertViewHas('tab', 'unread')
            ->assertViewHas('unreadCount', 22);
    }

    public function test_chat_notification_marks_read_and_redirects_to_room(): void
    {
        $user = User::factory()->student()->create();
        $room = ChatRoom::factory()->create();
        ChatMember::factory()->for($room, 'chatRoom')->for($user)->create();
        $notification = $this->notify($user, NotificationType::ChatMessageReceived, $room->id);

        $this->actingAs($user)->post(route('notifications.markAsRead', $notification))
            ->assertRedirect(route('chat.show', $room));
        $this->assertNotNull($notification->fresh()->read_at);
        $readAt = $notification->fresh()->read_at;
        $this->post(route('notifications.markAsRead', $notification))->assertRedirect(route('chat.show', $room));
        $this->assertEquals($readAt, $notification->fresh()->read_at);
    }

    public function test_other_users_notification_cannot_be_marked_read_and_all_read_only_updates_own(): void
    {
        $user = User::factory()->coach()->create();
        $other = User::factory()->student()->create();
        $own = $this->notify($user, NotificationType::MeetingReserved, (string) Str::ulid());
        $foreign = $this->notify($other, NotificationType::MeetingCanceled, (string) Str::ulid());

        $this->actingAs($user)->post(route('notifications.markAsRead', $foreign))->assertForbidden();
        $this->assertNull($foreign->fresh()->read_at);
        for ($i = 0; $i < 21; $i++) {
            $user->notifyNow(new InteractionNotification(NotificationType::MeetingReserved, (string) Str::ulid()));
        }
        $this->post(route('notifications.markAllAsRead'))->assertRedirect(route('notifications.index'));
        $this->assertNotNull($own->fresh()->read_at);
        $this->assertSame(0, $user->unreadNotifications()->count());
        $this->assertNull($foreign->fresh()->read_at);
    }

    public function test_qa_notification_redirects_only_while_thread_is_accessible(): void
    {
        $thread = QaThread::factory()->create();
        $user = $thread->user;
        $notification = $this->notify($user, NotificationType::QaReplyReceived, $thread->id);
        $this->actingAs($user)->post(route('notifications.markAsRead', $notification))
            ->assertRedirect(route('qa-board.show', $thread));
        $thread->certification->update(['status' => CertificationStatus::Archived->value]);
        $notification->update(['read_at' => null]);

        $this->post(route('notifications.markAsRead', $notification))
            ->assertRedirect(route('notifications.index'))->assertSessionHas('error');
        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_meeting_notification_redirects_to_recipient_role_list(): void
    {
        $student = User::factory()->student()->create();
        $coach = User::factory()->coach()->create();
        $meeting = Meeting::factory()->forStudent($student)->forCoach($coach)->create();
        $forStudent = $this->notify($student, NotificationType::MeetingCanceled, $meeting->id);
        $forCoach = $this->notify($coach, NotificationType::MeetingReserved, $meeting->id);

        $this->actingAs($student)->post(route('notifications.markAsRead', $forStudent))
            ->assertRedirect(route('meetings.index', ['filter' => 'all']));
        $this->actingAs($coach)->post(route('notifications.markAsRead', $forCoach))
            ->assertRedirect(route('coach.meetings.index', ['filter' => 'all']));
        $this->assertNotNull($forStudent->fresh()->read_at);
        $this->assertNotNull($forCoach->fresh()->read_at);
    }

    public function test_missing_target_or_lost_chat_membership_is_marked_read_and_redirects_to_list(): void
    {
        $coach = User::factory()->coach()->create();
        $room = ChatRoom::factory()->create();
        $lost = $this->notify($coach, NotificationType::ChatMessageReceived, $room->id);
        $this->actingAs($coach)->post(route('notifications.markAsRead', $lost))
            ->assertRedirect(route('notifications.index'))->assertSessionHas('error');
        $this->assertNotNull($lost->fresh()->read_at);

        $coach->notifyNow(new InteractionNotification(NotificationType::QaReplyReceived, (string) Str::ulid()));
        $missing = $coach->unreadNotifications()->sole();
        $this->post(route('notifications.markAsRead', $missing))
            ->assertRedirect(route('notifications.index'))->assertSessionHas('error');
        $this->assertNotNull($missing->fresh()->read_at);
    }

    public function test_graduated_user_can_view_and_mark_past_notifications_but_cannot_follow_plan_feature(): void
    {
        $student = User::factory()->student()->graduated()->create();
        $thread = QaThread::factory()->for($student, 'user')->create();
        $notification = $this->notify($student, NotificationType::QaReplyReceived, $thread->id);
        $this->actingAs($student)->get(route('notifications.index'))->assertOk()
            ->assertViewHas('unreadCount', 1);
        $this->post(route('notifications.markAsRead', $notification))
            ->assertRedirect(route('notifications.index'))->assertSessionHas('error');
        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_guest_cannot_access_notification_routes(): void
    {
        $user = User::factory()->student()->create();
        $notification = $this->notify($user, NotificationType::QaReplyReceived, (string) Str::ulid());
        $this->get(route('notifications.index'))->assertRedirect(route('login'));
        $this->post(route('notifications.markAsRead', $notification))->assertRedirect(route('login'));
        $this->post(route('notifications.markAllAsRead'))->assertRedirect(route('login'));
        $this->assertNull($notification->fresh()->read_at);
    }
}
