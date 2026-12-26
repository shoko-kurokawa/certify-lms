<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\MeetingReminderWindow;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** 面談・受信者・配信タイミングごとのチャネル別配信実績。 */
final class MeetingReminderDelivery extends Model
{
    use HasUlids;

    protected $fillable = ['meeting_id', 'user_id', 'window', 'queued_at', 'database_sent_at', 'mail_sent_at'];

    protected $casts = [
        'window' => MeetingReminderWindow::class,
        'queued_at' => 'datetime',
        'database_sent_at' => 'datetime',
        'mail_sent_at' => 'datetime',
    ];
}
