<?php

declare(strict_types=1);

namespace App\Jobs\Notifications;

use App\Enums\UserRole;
use App\Services\MeetingReminderService;

final class DeliverMeetingReminderJob extends NotificationJob
{
    public function __construct(
        public readonly string $receiptId,
        public readonly UserRole $role,
    ) {
        parent::__construct();
    }

    public function handle(MeetingReminderService $service): void
    {
        $service->deliver($this->receiptId, $this->role);
    }
}
