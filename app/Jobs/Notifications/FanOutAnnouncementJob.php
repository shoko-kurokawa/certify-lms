<?php

declare(strict_types=1);

namespace App\Jobs\Notifications;

use App\Enums\NotificationType;
use App\Models\NotificationDelivery;
use App\Services\NotificationQueue;
use Illuminate\Support\Facades\DB;

final class FanOutAnnouncementJob extends NotificationJob
{
    public function __construct(public readonly string $announcementId)
    {
        parent::__construct();
    }

    public function handle(): void
    {
        // HTTP側で固定した対象を順次キュー化。成功した enqueue は再実行しても重複させない。
        foreach (NotificationDelivery::query()
            ->where('type', NotificationType::AdminAnnouncement->value)
            ->where('target_id', $this->announcementId)
            ->whereNull('queued_at')->lazyById(200) as $candidate) {
            DB::transaction(function () use ($candidate): void {
                $delivery = NotificationDelivery::query()->lockForUpdate()->find($candidate->id);
                if ($delivery === null || $delivery->queued_at !== null) {
                    return;
                }

                $delivery->update(['queued_at' => now()]);
                // 元の業務トランザクションは commit 済み。DB queue の INSERT と
                // queued_at を同じトランザクションにして分配ジョブの再試行に備える。
                NotificationQueue::push(new DeliverNotificationJob($delivery->id), bookkeepingTransaction: true);
            });
        }
    }
}
