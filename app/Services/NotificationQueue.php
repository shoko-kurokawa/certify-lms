<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\Notifications\NotificationJob;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Throwable;

final class NotificationQueue
{
    public static function push(NotificationJob $job, bool $bookkeepingTransaction = false): void
    {
        if ($bookkeepingTransaction) {
            $job->beforeCommit();
        }

        try {
            Bus::dispatch($job);
        } catch (Throwable $e) {
            // sync は既存の機能回帰テスト用。本番の DB worker では handle の例外を
            // Laravel が受け取り、再試行・failed_jobs への記録を行う。
            if ($job->connection !== 'sync') {
                throw $e;
            }
            Log::warning('同期テスト用通知ジョブが失敗しました。', ['job' => $job::class, 'exception' => $e::class]);
        }
    }
}
