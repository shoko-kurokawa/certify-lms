<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Enums\NotificationType;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\ChatMember;
use App\Models\ChatRoom;
use App\Models\Meeting;
use App\Models\User;
use App\Notifications\InteractionNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\TestCase;

class NotificationApiTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'http://localhost:8000';

    protected function setUp(): void
    {
        parent::setUp();
        config(['sanctum.stateful' => ['localhost:8000']]);
        $this->withHeader('Origin', self::ORIGIN);
    }

    private function notification(
        User $user,
        NotificationType $type = NotificationType::AdminAnnouncement,
        ?string $target = null,
        int $minutesAgo = 0,
        bool $read = false,
    ): DatabaseNotification {
        $created = now()->subMinutes($minutesAgo);
        $data = (new InteractionNotification($type, $target ?? (string) Str::ulid(), body: '通知の本文'))->toDatabase($user);

        return $user->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => InteractionNotification::class,
            'data' => $data,
            'read_at' => $read ? $created : null,
            'created_at' => $created,
            'updated_at' => $created,
        ]);
    }

    private function loginAs(User $user): void
    {
        Auth::forgetGuards();
        $this->actingAs($user, 'web');
    }

    public function test_all_and_unread_tabs_each_return_latest_twenty_own_rows_and_total_unread_count(): void
    {
        $user = User::factory()->student()->create();
        $other = User::factory()->student()->create();
        $foreign = $this->notification($other);
        $ids = [];
        for ($i = 0; $i < 45; $i++) {
            $ids[] = $this->notification($user, minutesAgo: $i, read: $i < 21)->id;
        }

        $this->loginAs($user);
        $all = $this->getJson(route('api.notifications.index'))
            ->assertOk()->assertJsonCount(20, 'data')->assertJsonPath('unread_count', 24)
            ->assertJsonMissing(['id' => $foreign->id]);
        $this->assertSame(array_slice($ids, 0, 20), array_column($all->json('data'), 'id'));
        $this->assertNull($all->json('data.0.body'));
        $this->assertArrayNotHasKey('notifiable_id', $all->json('data.0'));
        $this->assertArrayNotHasKey('data', $all->json('data.0'));
        $this->assertStringContainsString('no-store', (string) $all->headers->get('Cache-Control'));

        $unread = $this->getJson(route('api.notifications.index', ['tab' => 'unread']))
            ->assertOk()->assertJsonCount(20, 'data')->assertJsonPath('unread_count', 24);
        $this->assertSame(array_slice($ids, 21, 20), array_column($unread->json('data'), 'id'));
        $this->assertNull($unread->json('data.0.read_at'));
    }

    public function test_empty_list_and_unread_count_over_ninety_nine_are_returned_without_truncation(): void
    {
        $user = User::factory()->student()->create();
        $this->loginAs($user);
        $this->getJson(route('api.notifications.index'))->assertOk()
            ->assertExactJson(['data' => [], 'unread_count' => 0]);
        for ($i = 0; $i < 101; $i++) {
            $this->notification($user, minutesAgo: $i);
        }

        $this->getJson(route('api.notifications.index', ['tab' => 'unread']))
            ->assertOk()->assertJsonCount(20, 'data')->assertJsonPath('unread_count', 101);
    }

    public function test_single_read_is_idempotent_and_returns_announcement_detail_and_updated_count(): void
    {
        $user = User::factory()->student()->create();
        $row = $this->notification($user);
        $this->notification($user, minutesAgo: 1);
        $this->loginAs($user);

        $this->postJson(route('api.notifications.read', $row))->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('redirect_url', route('notifications.show', $row));
        $readAt = $row->fresh()->read_at;
        $this->assertNotNull($readAt);
        $this->travel(1)->minutes();
        $this->postJson(route('api.notifications.read', $row))->assertOk()->assertJsonPath('unread_count', 1);
        $this->assertEquals($readAt, $row->fresh()->read_at);
    }

    public function test_foreign_id_is_forbidden_and_missing_id_is_not_found(): void
    {
        $user = User::factory()->student()->create();
        $other = User::factory()->student()->create();
        $row = $this->notification($other);
        $this->loginAs($user);

        $this->postJson(route('api.notifications.read', $row))->assertForbidden();
        $this->assertNull($row->fresh()->read_at);
        $this->postJson(route('api.notifications.read', (string) Str::uuid()))->assertNotFound();
    }

    public function test_mark_all_includes_rows_outside_latest_twenty_and_never_marks_other_users(): void
    {
        $user = User::factory()->coach()->create();
        $foreign = $this->notification(User::factory()->coach()->create());
        $existingRead = $this->notification($user, minutesAgo: 60, read: true);
        $readAt = $existingRead->read_at;
        for ($i = 0; $i < 25; $i++) {
            $this->notification($user, minutesAgo: $i);
        }
        $this->loginAs($user);
        $this->postJson(route('api.notifications.read-all', ['tab' => 'unread']))->assertOk()
            ->assertExactJson(['data' => [], 'unread_count' => 0]);
        $this->assertSame(0, $user->unreadNotifications()->count());
        $this->assertNull($foreign->fresh()->read_at);
        $this->assertEquals($readAt, $existingRead->fresh()->read_at);

        $this->postJson(route('api.notifications.read-all'))->assertOk()
            ->assertJsonCount(20, 'data')->assertJsonPath('unread_count', 0);
    }

    public function test_guest_and_non_stateful_requests_are_unauthorized(): void
    {
        $user = User::factory()->student()->create();
        $row = $this->notification($user);
        $this->getJson(route('api.notifications.index'))->assertUnauthorized();
        $this->postJson(route('api.notifications.read', $row))->assertUnauthorized();
        $this->postJson(route('api.notifications.read-all'))->assertUnauthorized();

        $this->loginAs($user);
        $this->withHeader('Origin', 'https://untrusted.example')->getJson(route('api.notifications.index'))
            ->assertUnauthorized();
        $this->assertNull($row->fresh()->read_at);
    }

    public function test_admin_and_ineligible_accounts_are_forbidden(): void
    {
        foreach ([
            User::factory()->admin()->create(),
            User::factory()->student()->invited()->create(),
            User::factory()->student()->withdrawn()->create(),
        ] as $user) {
            $row = $this->notification($user);
            $this->loginAs($user);

            // 別ユーザーのセッション情報を引き継がないようにする。
            app('session')->driver()->flush();

            $this->getJson(route('api.notifications.index'))->assertForbidden();
            $this->postJson(route('api.notifications.read', $row))->assertForbidden();
            $this->postJson(route('api.notifications.read-all'))->assertForbidden();
            $this->assertNull($row->fresh()->read_at);
        }
    }

    public function test_graduated_student_can_read_past_notifications_but_unavailable_target_returns_list_with_flash(): void
    {
        $user = User::factory()->student()->graduated()->create();
        $row = $this->notification($user, NotificationType::QaReplyReceived);
        $this->loginAs($user);
        $this->getJson(route('api.notifications.index'))->assertOk()->assertJsonPath('unread_count', 1);
        $this->postJson(route('api.notifications.read', $row))->assertOk()
            ->assertJsonPath('redirect_url', route('notifications.index'))
            ->assertJsonPath('unread_count', 0)
            ->assertSessionHas('error', '通知の対象が削除されたか、閲覧権限がありません。');
        $this->assertNotNull($row->fresh()->read_at);
    }

    public function test_chat_destination_is_rechecked_when_clicked(): void
    {
        $user = User::factory()->student()->create();
        $room = ChatRoom::factory()->create();
        $member = ChatMember::factory()->for($room, 'chatRoom')->for($user)->create();
        $row = $this->notification($user, NotificationType::ChatMessageReceived, $room->id);
        $this->loginAs($user);
        $this->postJson(route('api.notifications.read', $row))->assertOk()
            ->assertJsonPath('redirect_url', route('chat.show', $room));
        $member->delete();
        $row->update(['read_at' => null]);
        $this->postJson(route('api.notifications.read', $row))->assertOk()
            ->assertJsonPath('redirect_url', route('notifications.index'))
            ->assertSessionHas('error');
        $this->assertNotNull($row->fresh()->read_at);
    }

    public function test_meeting_notification_uses_student_or_coach_list(): void
    {
        $student = User::factory()->student()->create();
        $coach = User::factory()->coach()->create();
        $meeting = Meeting::factory()->forStudent($student)->forCoach($coach)->create();
        foreach ([
            [$student, 'meetings.index'],
            [$coach, 'coach.meetings.index'],
        ] as [$user, $route]) {
            $row = $this->notification($user, NotificationType::MeetingCanceled, $meeting->id);
            $this->loginAs($user);
            $this->postJson(route('api.notifications.read', $row))->assertOk()
                ->assertJsonPath('redirect_url', route($route, ['filter' => 'all']));
        }
    }

    public function test_real_web_login_cookie_and_csrf_cookie_authenticate_requests_and_invalid_csrf_is_rejected(): void
    {
        // Laravel は通常テスト中 CSRF を省略する。このケースのみ実際の検証を有効にする。
        config(['sanctum.middleware.verify_csrf_token' => EnforcedNotificationCsrfToken::class]);
        $student = User::factory()->student()->create();
        $row = $this->notification($student);

        $login = $this->post(route('login'), ['email' => $student->email, 'password' => 'password']);
        $login->assertRedirect();
        $this->assertAuthenticatedAs($student, 'web');
        $sessionName = config('session.cookie');
        $sessionCookie = $login->getCookie($sessionName, false);
        $this->assertNotNull($sessionCookie);

        // actingAs ではなく、暗号化済みの Cookie をブラウザと同じ形式で送り直す。
        Auth::forgetGuards();
        app('session')->driver()->flush();
        $this->withCredentials()->withUnencryptedCookie($sessionName, $sessionCookie->getValue());
        $this->getJson(route('api.notifications.index'))->assertOk()->assertJsonPath('unread_count', 1);

        $csrf = $this->get(route('sanctum.csrf-cookie'))->assertNoContent();
        $xsrf = $csrf->getCookie('XSRF-TOKEN', false);
        $this->assertNotNull($xsrf);

        $this->postJson(route('api.notifications.read', $row), [], ['X-XSRF-TOKEN' => 'invalid'])->assertStatus(419);
        $this->postJson(route('api.notifications.read-all'))->assertStatus(419);
        $this->assertNull($row->fresh()->read_at);
        $this->postJson(route('api.notifications.read', $row), [], ['X-XSRF-TOKEN' => $xsrf->getValue()])
            ->assertOk()->assertJsonPath('unread_count', 0);
        $this->assertNotNull($row->fresh()->read_at);
    }

    public function test_popover_is_rendered_for_student_and_coach_but_not_admin_and_initial_badge_is_capped(): void
    {
        $student = User::factory()->student()->create();
        for ($i = 0; $i < 100; $i++) {
            $this->notification($student, minutesAgo: $i);
        }
        $this->loginAs($student);
        $this->get(route('notifications.index'))->assertOk()
            ->assertSee('data-notification-popover-trigger', false)
            ->assertSee('notification-popover-panel')
            ->assertSee('通知 (100 件未読)')->assertSee('99+');

        $this->loginAs(User::factory()->coach()->create());
        $this->get(route('notifications.index'))->assertOk()
            ->assertSee('data-notification-popover-trigger', false);
        $this->loginAs(User::factory()->admin()->create());
        $this->get(route('notifications.index'))->assertOk()
            ->assertDontSee('data-notification-popover-trigger', false)
            ->assertDontSee('notification-popover-panel');
    }
}

class EnforcedNotificationCsrfToken extends VerifyCsrfToken
{
    protected function runningUnitTests(): bool
    {
        return false;
    }
}
