<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\NotificationType;
use Illuminate\Database\Eloquent\Model;

/** 発火時点の配信対象と、受信者ごとの送信実績。 */
final class NotificationDelivery extends Model
{
    protected $fillable = [
        'user_id', 'type', 'target_id', 'queued_at',
        'database_sent_at', 'mail_sent_at', 'skipped_at',
    ];

    protected $casts = [
        'type' => NotificationType::class,
        'queued_at' => 'datetime',
        'database_sent_at' => 'datetime',
        'mail_sent_at' => 'datetime',
        'skipped_at' => 'datetime',
    ];
}
