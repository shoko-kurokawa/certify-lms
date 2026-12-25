<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\NotificationType;
use Illuminate\Notifications\Notification;

final class InteractionNotification extends Notification
{
    public function __construct(
        public readonly NotificationType $notificationType,
        public readonly string $targetId,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, string> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'notification_type' => $this->notificationType->value,
            'title' => $this->notificationType->title(),
            'message' => $this->notificationType->message(),
            'target_id' => $this->targetId,
        ];
    }
}
