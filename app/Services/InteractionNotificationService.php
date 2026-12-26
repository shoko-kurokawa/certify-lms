<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\NotificationType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Jobs\Notifications\DeliverNotificationJob;
use App\Mail\InteractionNotificationMail;
use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\Meeting;
use App\Models\NotificationDelivery;
use App\Models\QaReply;
use App\Models\User;
use App\Notifications\InteractionNotification;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * 通知の発火時に配信対象を固定し、確定後に受信者ごとのジョブを投入する。
 * 通知の障害は業務処理へ波及させず、受信者単位で処理を続ける。
 */
final class InteractionNotificationService
{
    public function chatMessageReceived(ChatMessage $message): void
    {
        $this->dispatch(
            NotificationType::ChatMessageReceived,
            $message->chat_room_id,
            fn (Builder $query) => $query->whereIn('id', ChatMember::query()
                ->where('chat_room_id', $message->chat_room_id)
                ->where('user_id', '!=', $message->sender_user_id)
                ->select('user_id')),
        );
    }

    public function qaReplyReceived(QaReply $reply): void
    {
        $this->dispatch(
            NotificationType::QaReplyReceived,
            $reply->qa_thread_id,
            fn (Builder $query) => $query->whereKey($reply->thread?->user_id)
                ->where('id', '!=', $reply->user_id),
        );
    }

    public function meetingReserved(Meeting $meeting): void
    {
        $this->dispatch(
            NotificationType::MeetingReserved,
            $meeting->id,
            fn (Builder $query) => $query->whereKey($meeting->coach_id),
        );
    }

    public function meetingCanceled(Meeting $meeting, User $actor): void
    {
        $this->dispatch(
            NotificationType::MeetingCanceled,
            $meeting->id,
            fn (Builder $query) => $query->whereIn('id', [$meeting->student_id, $meeting->coach_id])
                ->where('id', '!=', $actor->id),
        );
    }

    private function dispatch(NotificationType $type, string $targetId, Closure $scope): void
    {
        try {
            $query = User::query()
                ->where('status', UserStatus::InProgress->value)
                ->whereIn('role', [UserRole::Student->value, UserRole::Coach->value]);

            foreach ($scope($query)->get() as $recipient) {
                try {
                    DB::transaction(function () use ($recipient, $type, $targetId): void {
                        $delivery = NotificationDelivery::create([
                            'user_id' => $recipient->id,
                            'type' => $type,
                            'target_id' => $targetId,
                        ]);
                        DB::afterCommit(function () use ($delivery): void {
                            try {
                                DB::transaction(function () use ($delivery): void {
                                    $locked = NotificationDelivery::query()->lockForUpdate()->find($delivery->id);
                                    if ($locked === null || $locked->queued_at !== null) {
                                        return;
                                    }

                                    $locked->update(['queued_at' => now()]);
                                    NotificationQueue::push(new DeliverNotificationJob($locked->id), bookkeepingTransaction: true);
                                });
                            } catch (Throwable $e) {
                                Log::warning('通知ジョブの投入に失敗しました。', [
                                    'delivery_id' => $delivery->id, 'exception' => $e::class,
                                ]);
                            }
                        });
                    });
                } catch (Throwable $e) {
                    Log::warning('通知の配信対象記録に失敗しました。', [
                        'user_id' => $recipient->id, 'exception' => $e::class,
                    ]);
                }
            }
        } catch (Throwable $e) {
            Log::warning('通知の配信対象取得に失敗しました。', [
                'notification_type' => $type->value,
                'target_id' => $targetId,
                'exception' => $e::class,
            ]);
        }
    }

    /** worker から使用する。DB 通知とメールは個別に成功を記録する。 */
    public function sendDatabase(
        User $recipient,
        NotificationType $type,
        string $targetId,
        ?string $title = null,
        ?string $body = null,
        ?string $reminderWindow = null,
    ): bool {
        try {
            DB::transaction(function () use ($recipient, $type, $targetId, $title, $body, $reminderWindow): void {
                $notification = new InteractionNotification($type, $targetId, $title, $body, $reminderWindow);
                $notification->id = (string) Str::uuid();
                $recipient->notifyNow($notification);

                // イベント等で保存が抑止された場合も成功扱いにしない。
                if (! $recipient->notifications()->whereKey($notification->id)->exists()) {
                    throw new RuntimeException('Database notification was not persisted.');
                }
            });

            return true;
        } catch (Throwable $e) {
            Log::warning('アプリ内通知の保存に失敗しました。', [
                'notification_type' => $type->value,
                'user_id' => $recipient->id,
                'target_id' => $targetId,
                'exception' => $e::class,
            ]);

            return false;
        }
    }

    public function sendMail(
        User $recipient,
        NotificationType $type,
        string $targetId,
        ?string $title = null,
        ?string $body = null,
    ): bool {
        try {
            Mail::to($recipient->email)->send(new InteractionNotificationMail($type, $title, $body));

            return true;
        } catch (Throwable $e) {
            Log::warning('通知メールの送信に失敗しました。', [
                'notification_type' => $type->value,
                'user_id' => $recipient->id,
                'target_id' => $targetId,
                'exception' => $e::class,
            ]);

            return false;
        }
    }
}
