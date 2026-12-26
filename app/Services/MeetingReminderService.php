<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\MeetingReminderWindow;
use App\Enums\MeetingStatus;
use App\Enums\NotificationType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Meeting;
use App\Models\MeetingReminderDelivery;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class MeetingReminderService
{
    public function __construct(private readonly InteractionNotificationService $notifications) {}

    /** @return array{meetings: int, database: int, mail: int, failed: int} */
    public function dispatch(MeetingReminderWindow $window): array
    {
        // 抽出条件は実行開始時の JST で固定する。
        $at = now('Asia/Tokyo')->toImmutable();
        $result = ['meetings' => 0, 'database' => 0, 'mail' => 0, 'failed' => 0];

        foreach ($this->dueMeetings($window, $at)->lazyById() as $meeting) {
            $result['meetings']++;

            foreach ([$meeting->student_id => UserRole::Student, $meeting->coach_id => UserRole::Coach] as $userId => $role) {
                try {
                    $this->deliver($meeting->id, $userId, $role, $window, $at, $result);
                } catch (Throwable $e) {
                    $result['failed']++;
                    Log::warning('面談リマインダーの処理に失敗しました。', [
                        'meeting_id' => $meeting->id,
                        'user_id' => $userId,
                        'window' => $window->value,
                        'exception' => $e::class,
                    ]);
                }
            }
        }

        return $result;
    }

    private function dueMeetings(MeetingReminderWindow $window, CarbonImmutable $at): Builder
    {
        $query = Meeting::query()->where('status', MeetingStatus::Reserved->value);

        if ($window === MeetingReminderWindow::Eve) {
            $tomorrow = $at->addDay()->startOfDay();

            return $query->where('scheduled_at', '>=', $tomorrow)
                ->where('scheduled_at', '<', $tomorrow->addDay())
                // 18時の定期処理後に新規予約された面談へ遡って配信しない。
                ->where('created_at', '<=', $at->setTime(18, 0));
        }

        return $query->whereBetween('scheduled_at', [$at->addMinutes(55), $at->addMinutes(65)]);
    }

    private function lockMeeting(string $meetingId, string $userId, UserRole $role, MeetingReminderWindow $window, CarbonImmutable $at): ?Meeting
    {
        // 並行起動・キャンセルとの競合を面談行のロックで直列化する。
        // 抽出後に開始済みになった面談も配信しない。
        return $this->dueMeetings($window, $at)
            ->whereKey($meetingId)
            ->where($role === UserRole::Student ? 'student_id' : 'coach_id', $userId)
            ->where('scheduled_at', '>', now('Asia/Tokyo'))
            ->lockForUpdate()->first();
    }

    private function eligibleRecipient(string $userId, UserRole $role): ?User
    {
        return User::query()->whereKey($userId)
            ->where('role', $role->value)
            ->where('status', UserStatus::InProgress->value)
            ->first();
    }

    private function receipt(Meeting $meeting, string $userId, MeetingReminderWindow $window): MeetingReminderDelivery
    {
        // 親の面談行をロックした状態で作成する。DBのUNIQUE制約も併用する。
        return MeetingReminderDelivery::firstOrCreate([
            'meeting_id' => $meeting->id,
            'user_id' => $userId,
            'window' => $window->value,
        ]);
    }

    private function body(Meeting $meeting): string
    {
        return '予約済みの面談が近づいています。開始日時：'
            .$meeting->scheduled_at->setTimezone('Asia/Tokyo')->format('Y/m/d H:i')
            .'（日本時間）。面談一覧からご確認ください。';
    }

    /** @param array{meetings: int, database: int, mail: int, failed: int} $result */
    private function deliver(string $meetingId, string $userId, UserRole $role, MeetingReminderWindow $window, CarbonImmutable $at, array &$result): void
    {
        // DB通知と送信済みフラグを同一トランザクションで確定する。
        // メール送信とは分け、メールの障害でDB通知を失わないようにする。
        $database = DB::transaction(function () use ($meetingId, $userId, $role, $window, $at): string {
            $meeting = $this->lockMeeting($meetingId, $userId, $role, $window, $at);
            $recipient = $this->eligibleRecipient($userId, $role);
            if ($meeting === null || $recipient === null) {
                return 'skip';
            }

            $receipt = $this->receipt($meeting, $userId, $window);
            if ($receipt->database_sent_at !== null) {
                return 'already';
            }

            if (! $this->notifications->sendDatabase(
                $recipient,
                NotificationType::MeetingReminder,
                $meeting->id,
                $window->title(),
                $this->body($meeting),
                $window->value,
            )) {
                return 'failed';
            }

            $receipt->update(['database_sent_at' => now()]);

            return 'sent';
        });

        if ($database === 'skip' || $database === 'failed') {
            $result['failed'] += $database === 'failed' ? 1 : 0;

            return;
        }
        $result['database'] += $database === 'sent' ? 1 : 0;

        // 同一のロック・受信条件を再確認する。成功済みチャネルは再送しない。
        // SMTPの受理とDB更新は一体化できないため、外部メールの不確定な障害は完全には排除できない。
        $mail = DB::transaction(function () use ($meetingId, $userId, $role, $window, $at): string {
            $meeting = $this->lockMeeting($meetingId, $userId, $role, $window, $at);
            $recipient = $this->eligibleRecipient($userId, $role);
            if ($meeting === null || $recipient === null) {
                return 'skip';
            }

            $receipt = $this->receipt($meeting, $userId, $window);
            if ($receipt->mail_sent_at !== null || $receipt->database_sent_at === null) {
                return 'skip';
            }

            if (! $this->notifications->sendMail(
                $recipient,
                NotificationType::MeetingReminder,
                $meeting->id,
                $window->title(),
                $this->body($meeting),
            )) {
                return 'failed';
            }

            $receipt->update(['mail_sent_at' => now()]);

            return 'sent';
        });

        $result['mail'] += $mail === 'sent' ? 1 : 0;
        $result['failed'] += $mail === 'failed' ? 1 : 0;
    }
}
