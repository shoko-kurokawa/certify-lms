<?php

declare(strict_types=1);

namespace App\Jobs\Notifications;

use App\Services\QueuedNotificationDeliveryService;

final class DeliverNotificationJob extends NotificationJob
{
    public function __construct(public readonly int $deliveryId)
    {
        parent::__construct();
    }

    public function handle(QueuedNotificationDeliveryService $service): void
    {
        $service->deliver($this->deliveryId);
    }
}
