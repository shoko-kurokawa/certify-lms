<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AnnouncementTargetType;
use App\Enums\EnrollmentStatus;
use App\Enums\NotificationType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Announcement;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class AnnouncementDispatchService
{
    public function __construct(private readonly InteractionNotificationService $notifications) {}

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

    /** @return array{database_failed: int, mail_failed: int} */
    public function dispatch(Announcement $announcement): array
    {
        $failures = ['database_failed' => 0, 'mail_failed' => 0];

        // 同期配信。受信者ごとに DB 保存を先に行い、メール障害で保存済み通知を取り消さない。
        foreach ($this->recipients($announcement)->lazyById() as $recipient) {
            $result = $this->notifications->deliver(
                $recipient,
                NotificationType::AdminAnnouncement,
                $announcement->id,
                $announcement->title,
                $announcement->body,
            );

            if ($result['database']) {
                $announcement->increment('dispatched_count');
                if (! $result['mail']) {
                    $failures['mail_failed']++;
                }
            } else {
                $failures['database_failed']++;
            }
        }

        return $failures;
    }
}
