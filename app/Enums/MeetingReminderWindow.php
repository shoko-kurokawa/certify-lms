<?php

declare(strict_types=1);

namespace App\Enums;

enum MeetingReminderWindow: string
{
    case Eve = 'eve';
    case OneHourBefore = 'one_hour_before';

    public function title(): string
    {
        return match ($this) {
            self::Eve => '面談リマインダー（前日）',
            self::OneHourBefore => '面談リマインダー（1時間前）',
        };
    }
}
