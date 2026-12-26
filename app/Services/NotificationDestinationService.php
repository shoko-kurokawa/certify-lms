<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\NotificationType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\ChatRoom;
use App\Models\Meeting;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;

/** 保存時の権限に依存せず、通知クリック時点で遷移先の閲覧権限を確認する。 */
final class NotificationDestinationService
{
    public function resolveNotification(User $user, DatabaseNotification $notification): ?string
    {
        if (($notification->data['notification_type'] ?? null) === NotificationType::AdminAnnouncement->value) {
            return route('notifications.show', $notification);
        }

        return $this->resolve($user, $notification->data);
    }

    public function resolve(User $user, array $data): ?string
    {
        if ($user->status !== UserStatus::InProgress
            || ! in_array($user->role, [UserRole::Student, UserRole::Coach], true)) {
            return null;
        }

        $type = $data['notification_type'] ?? null;
        $id = $data['target_id'] ?? null;

        if (! is_string($type) || ! is_string($id)) {
            return null;
        }

        return match (NotificationType::tryFrom($type)) {
            NotificationType::ChatMessageReceived => $this->chatUrl($user, $id),
            NotificationType::QaReplyReceived => $this->qaUrl($user, $id),
            NotificationType::MeetingReserved, NotificationType::MeetingCanceled, NotificationType::MeetingReminder => $this->meetingUrl($user, $id),
            default => null,
        };
    }

    private function chatUrl(User $user, string $id): ?string
    {
        $room = ChatRoom::find($id);

        return $room && $user->can('view', $room) ? route('chat.show', $room) : null;
    }

    private function qaUrl(User $user, string $id): ?string
    {
        $thread = QaThread::find($id);

        return $thread && $user->can('view', $thread) ? route('qa-board.show', $thread) : null;
    }

    private function meetingUrl(User $user, string $id): ?string
    {
        $meeting = Meeting::find($id);
        if (! $meeting || ! $user->can('view', $meeting)) {
            return null;
        }

        return route($user->role === UserRole::Coach ? 'coach.meetings.index' : 'meetings.index', ['filter' => 'all']);
    }
}
