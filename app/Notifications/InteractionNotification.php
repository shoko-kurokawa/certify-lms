<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\NotificationType;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

final class InteractionNotification extends Notification
{
    public function __construct(
        public readonly NotificationType $notificationType,
        public readonly string $targetId,
        public readonly ?string $title = null,
        public readonly ?string $body = null,
        public readonly ?string $reminderWindow = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, string> */
    public function toDatabase(object $notifiable): array
    {
        $data = [
            'notification_type' => $this->notificationType->value,
            'title' => $this->title ?? $this->notificationType->title(),
            'message' => $this->body === null ? $this->notificationType->message() : Str::limit($this->body, 120),
            'target_id' => $this->targetId,
        ];

        if ($this->body !== null) {
            $data['body'] = $this->body;
        }

        if ($this->reminderWindow !== null) {
            $data['reminder_window'] = $this->reminderWindow;
        }

        return $data;
    }
}
