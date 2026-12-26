<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\MeetingReminderWindow;
use App\Enums\MeetingStatus;
use App\Enums\NotificationType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Jobs\Notifications\DeliverMeetingReminderJob;
use App\Models\Meeting;
use App\Models\MeetingReminderDelivery;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final class MeetingReminderService
{
    public function __construct(private readonly InteractionNotificationService $notifications) {}

    /** @return array{meetings: int, queued: int, failed: int} */
    public function dispatch(MeetingReminderWindow $window): array
    {
        // 抽出条件は実行開始時の JST で固定する。送信自体は worker で行う。
        $at = now('Asia/Tokyo')->toImmutable();
        $result = ['meetings' => 0, 'queued' => 0, 'failed' => 0];

        foreach ($this->dueMeetings($window, $at)->lazyById() as $meeting) {
            $result['meetings']++;
            foreach ([$meeting->student_id => UserRole::Student, $meeting->coach_id => UserRole::Coach] as $userId => $role) {
                try {
                    $queued = DB::transaction(function () use ($meeting, $userId, $role, $window, $at): bool {
                        $locked = $this->dueMeetings($window, $at)->whereKey($meeting->id)
                            ->where($role === UserRole::Student ? 'student_id' : 'coach_id', $userId)
                            ->lockForUpdate()->first();
                        if ($locked === null || $locked->scheduled_at <= now('Asia/Tokyo')
                            || $this->eligibleRecipient($userId, $role) === null) {
                            return false;
                        }

                        $receipt = MeetingReminderDelivery::firstOrCreate([
                            'meeting_id' => $locked->id,
                            'user_id' => $userId,
                            'window' => $window->value,
                        ]);
                        if ($receipt->queued_at !== null || ($receipt->database_sent_at !== null && $receipt->mail_sent_at !== null)) {
                            return false;
                        }

                        // 面談は既に commit 済み。キューの INSERT と受付記録を原子的に確定する。
                        // 5分間隔のコマンド再実行で同じ通知を新規ジョブ化しない。
                        $receipt->update(['queued_at' => now()]);
                        NotificationQueue::push(new DeliverMeetingReminderJob($receipt->id, $role), bookkeepingTransaction: true);

                        return true;
                    });
                    $result['queued'] += $queued ? 1 : 0;
                } catch (Throwable $e) {
                    $result['failed']++;
                    Log::warning('面談リマインダーのジョブ投入に失敗しました。', [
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

    private function lockMeeting(MeetingReminderDelivery $receipt, UserRole $role): ?Meeting
    {
        // 抽出時の窓は再適用しない。キュー遅延があっても予約済み・開始前なら送信する。
        return Meeting::query()->whereKey($receipt->meeting_id)
            ->where('status', MeetingStatus::Reserved->value)
            ->where($role === UserRole::Student ? 'student_id' : 'coach_id', $receipt->user_id)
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

    private function body(Meeting $meeting): string
    {
        return '予約済みの面談が近づいています。開始日時：'
            .$meeting->scheduled_at->setTimezone('Asia/Tokyo')->format('Y/m/d H:i')
            .'（日本時間）。面談一覧からご確認ください。';
    }

    public function deliver(string $receiptId, UserRole $role): void
    {
        $candidate = MeetingReminderDelivery::find($receiptId);
        if ($candidate === null) {
            return;
        }

        // ロック順は面談 → 配信記録で統一する。DB 通知と実績は一緒に確定する。
        $database = DB::transaction(function () use ($candidate, $role): bool {
            $meeting = $this->lockMeeting($candidate, $role);
            $recipient = $this->eligibleRecipient($candidate->user_id, $role);
            $receipt = MeetingReminderDelivery::query()->lockForUpdate()->find($candidate->id);
            if ($meeting === null || $recipient === null || $receipt === null) {
                return false;
            }

            if ($receipt->database_sent_at === null) {
                if (! $this->notifications->sendDatabase(
                    $recipient, NotificationType::MeetingReminder, $meeting->id,
                    $receipt->window->title(), $this->body($meeting), $receipt->window->value,
                )) {
                    throw new RuntimeException('Meeting reminder database notification failed.');
                }

                $receipt->update(['database_sent_at' => now()]);
            }

            return true;
        });

        if (! $database) {
            return;
        }

        DB::transaction(function () use ($candidate, $role): void {
            $meeting = $this->lockMeeting($candidate, $role);
            $recipient = $this->eligibleRecipient($candidate->user_id, $role);
            $receipt = MeetingReminderDelivery::query()->lockForUpdate()->find($candidate->id);
            if ($meeting === null || $recipient === null || $receipt === null
                || $receipt->mail_sent_at !== null || $receipt->database_sent_at === null) {
                return;
            }

            if (! $this->notifications->sendMail(
                $recipient, NotificationType::MeetingReminder, $meeting->id,
                $receipt->window->title(), $this->body($meeting),
            )) {
                throw new RuntimeException('Meeting reminder mail delivery failed.');
            }

            // SMTP 受理と DB 更新の原子性までは保証できないが、通常の再試行では再送しない。
            $receipt->update(['mail_sent_at' => now()]);
        });
    }
}
