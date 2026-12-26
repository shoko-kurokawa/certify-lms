<?php

declare(strict_types=1);

namespace App\Console\Commands\Notifications;

use App\Enums\MeetingReminderWindow;
use App\Services\MeetingReminderService;
use Illuminate\Console\Command;

final class SendMeetingRemindersCommand extends Command
{
    protected $signature = 'notifications:send-meeting-reminders {--window= : eve または one_hour_before}';

    protected $description = '予約済み面談の前日・1時間前リマインダーを配信する';

    public function handle(MeetingReminderService $service): int
    {
        $window = MeetingReminderWindow::tryFrom((string) $this->option('window'));
        if ($window === null) {
            $this->error('--window=eve または --window=one_hour_before を指定してください。');

            return self::INVALID;
        }

        $result = $service->dispatch($window);
        $this->info(sprintf(
            '対象面談: %d件 / アプリ内通知: %d件 / メール: %d件 / 失敗: %d件',
            $result['meetings'],
            $result['database'],
            $result['mail'],
            $result['failed'],
        ));

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
