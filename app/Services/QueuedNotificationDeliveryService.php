<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\NotificationType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Announcement;
use App\Models\ChatMember;
use App\Models\Meeting;
use App\Models\NotificationDelivery;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** 受信者単位で DB 通知・メールの成功をそれぞれ記録し、失敗した処理を再試行する。 */
final class QueuedNotificationDeliveryService
{
    public function __construct(
        private readonly InteractionNotificationService $notifications,
        private readonly AnnouncementDispatchService $announcements,
    ) {}

    public function deliver(int $deliveryId): void
    {
        // DB 通知、実績、配信件数は同一トランザクションで確定する。
        DB::transaction(function () use ($deliveryId): void {
            $delivery = NotificationDelivery::query()->lockForUpdate()->find($deliveryId);
            if ($delivery === null || $delivery->skipped_at !== null || $delivery->database_sent_at !== null) {
                return;
            }

            $announcement = $this->announcement($delivery);
            $recipient = $this->recipient($delivery, $announcement);
            if ($recipient === null) {
                $delivery->update(['skipped_at' => now()]);

                return;
            }

            if (! $this->notifications->sendDatabase($recipient, $delivery->type, $delivery->target_id,
                $announcement?->title, $announcement?->body)) {
                throw new RuntimeException('Database notification delivery failed.');
            }

            $delivery->update(['database_sent_at' => now()]);
            $announcement?->increment('dispatched_count');
        });

        // SMTP の失敗で確定済み DB 通知をロールバックしない。
        // 行ロックとチャネル別実績により再試行・並行処理での再送を抑止する。
        DB::transaction(function () use ($deliveryId): void {
            $delivery = NotificationDelivery::query()->lockForUpdate()->find($deliveryId);
            if ($delivery === null || $delivery->skipped_at !== null || $delivery->mail_sent_at !== null
                || $delivery->database_sent_at === null) {
                return;
            }

            $announcement = $this->announcement($delivery);
            $recipient = $this->recipient($delivery, $announcement);
            if ($recipient === null) {
                $delivery->update(['skipped_at' => now()]);

                return;
            }

            if (! $this->notifications->sendMail($recipient, $delivery->type, $delivery->target_id,
                $announcement?->title, $announcement?->body)) {
                throw new RuntimeException('Notification mail delivery failed.');
            }

            $delivery->update(['mail_sent_at' => now()]);
        });
    }

    private function announcement(NotificationDelivery $delivery): ?Announcement
    {
        return $delivery->type === NotificationType::AdminAnnouncement
            ? Announcement::find($delivery->target_id) : null;
    }

    private function recipient(NotificationDelivery $delivery, ?Announcement $announcement): ?User
    {
        if ($delivery->type === NotificationType::AdminAnnouncement) {
            return $announcement === null ? null : $this->announcements->recipients($announcement)
                ->whereKey($delivery->user_id)->first();
        }

        $recipient = User::query()->whereKey($delivery->user_id)
            ->where('status', UserStatus::InProgress->value)
            ->whereIn('role', [UserRole::Student->value, UserRole::Coach->value])->first();
        if ($recipient === null) {
            return null;
        }

        // 発火時に候補だったユーザーでも、処理時に参加資格を失った未送信分は除外。
        $eligible = match ($delivery->type) {
            NotificationType::ChatMessageReceived => ChatMember::query()
                ->where('chat_room_id', $delivery->target_id)->where('user_id', $recipient->id)->exists(),
            NotificationType::QaReplyReceived => QaThread::query()
                ->whereKey($delivery->target_id)->where('user_id', $recipient->id)->exists(),
            NotificationType::MeetingReserved => Meeting::query()
                ->whereKey($delivery->target_id)->where('coach_id', $recipient->id)->exists(),
            NotificationType::MeetingCanceled => Meeting::query()->whereKey($delivery->target_id)
                ->where(fn ($query) => $query->where('student_id', $recipient->id)->orWhere('coach_id', $recipient->id))->exists(),
            default => false,
        };

        return $eligible ? $recipient : null;
    }
}
