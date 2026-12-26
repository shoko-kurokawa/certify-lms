<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AnnouncementTargetType;
use App\Enums\EnrollmentStatus;
use App\Enums\NotificationType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Jobs\Notifications\FanOutAnnouncementJob;
use App\Models\Announcement;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class AnnouncementDispatchService
{
    public function eligibleStudents(): Builder
    {
        return User::query()->where('role', UserRole::Student->value)
            ->where('status', UserStatus::InProgress->value);
    }

    public function recipients(Announcement $announcement): Builder
    {
        $query = $this->eligibleStudents();

        return match ($announcement->target_type) {
            AnnouncementTargetType::AllStudents => $query,
            AnnouncementTargetType::Certification => $query->whereHas(
                'enrollments',
                fn (Builder $enrollments) => $enrollments
                    ->where('certification_id', $announcement->target_certification_id)
                    ->where('status', EnrollmentStatus::Learning->value),
            ),
            AnnouncementTargetType::User => $query->whereKey($announcement->target_user_id),
        };
    }

    public function dispatch(Announcement $announcement): void
    {
        // 発火時点の受信者を INSERT ... SELECT で固定する。HTTP 内で送信や
        // 受信者人数分のジョブ投入を行わず、分配ジョブを1件だけ登録する。
        $now = now();
        DB::table('notification_deliveries')->insertUsing(
            ['user_id', 'type', 'target_id', 'created_at', 'updated_at'],
            $this->recipients($announcement)->selectRaw('users.id, ?, ?, ?, ?', [
                NotificationType::AdminAnnouncement->value, $announcement->id, $now, $now,
            ])->toBase(),
        );

        DB::afterCommit(fn () => NotificationQueue::push(new FanOutAnnouncementJob($announcement->id)));
    }
}
