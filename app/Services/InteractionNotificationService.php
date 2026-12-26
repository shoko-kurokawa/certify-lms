<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\NotificationType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Mail\InteractionNotificationMail;
use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\Meeting;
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
 * 業務処理の確定後に呼び出す通知基盤。DB 通知を先に保存し、メールは同期送信する。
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
                $this->deliver($recipient, $type, $targetId);
            }
        } catch (Throwable $e) {
            Log::warning('通知の配信対象取得に失敗しました。', [
                'notification_type' => $type->value,
                'target_id' => $targetId,
                'exception' => $e::class,
            ]);
        }
    }

    /** @return array{database: bool, mail: bool} */
    public function deliver(
        User $recipient,
        NotificationType $type,
        string $targetId,
        ?string $title = null,
        ?string $body = null,
    ): array {
        if (! $this->sendDatabase($recipient, $type, $targetId, $title, $body)) {
            return ['database' => false, 'mail' => false];
        }

        return ['database' => true, 'mail' => $this->sendMail($recipient, $type, $targetId, $title, $body)];
    }

    /** リマインダーでは、DB とメールを個別に再試行できるようにする。 */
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
