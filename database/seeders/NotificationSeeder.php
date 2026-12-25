<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\NotificationType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\ChatMember;
use App\Models\Meeting;
use App\Models\QaThread;
use App\Models\User;
use App\Notifications\InteractionNotification;
use Illuminate\Database\Seeder;
use Ramsey\Uuid\Uuid;

final class NotificationSeeder extends Seeder
{
    public function run(): void
    {
        $users = User::query()->whereIn('email', [
            'student@certify-lms.test',
            'coach@certify-lms.test',
        ])->where('status', UserStatus::InProgress->value)->get();

        foreach ($users as $user) {
            $targets = [];
            $roomId = ChatMember::query()->where('user_id', $user->id)->value('chat_room_id');
            $threadId = QaThread::query()->where('user_id', $user->id)
                ->whereHas('replies')->value('id');
            $meetingId = Meeting::query()
                ->where($user->role === UserRole::Coach ? 'coach_id' : 'student_id', $user->id)
                ->value('id');

            if ($roomId !== null) {
                $targets[] = [NotificationType::ChatMessageReceived, $roomId];
            }
            if ($threadId !== null) {
                $targets[] = [NotificationType::QaReplyReceived, $threadId];
            }
            if ($meetingId !== null) {
                if ($user->role === UserRole::Coach) {
                    $targets[] = [NotificationType::MeetingReserved, $meetingId];
                }
                $targets[] = [NotificationType::MeetingCanceled, $meetingId];
            }

            if ($targets === []) {
                continue;
            }

            // 実在する対象でページネーションを確認できるようにする。メールは送らない。
            for ($i = 0; $i < 30; $i++) {
                [$type, $targetId] = $targets[$i % count($targets)];
                $notification = new InteractionNotification($type, $targetId);
                $createdAt = now()->subMinutes($i + 1);
                $id = Uuid::uuid5(Uuid::NAMESPACE_URL, "certify-lms:notification-demo:{$user->id}:{$i}")->toString();
                $user->notifications()->firstOrCreate(['id' => $id], [
                    'type' => InteractionNotification::class,
                    'data' => $notification->toDatabase($user),
                    'read_at' => $i % 3 === 0 ? $createdAt : null,
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ]);
            }
        }
    }
}
