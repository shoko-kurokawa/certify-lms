<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\EnrollmentStatus;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Enrollment 集計を提供する Service。admin ダッシュボード KPI で利用される。
 *
 * 全体 KPI(adminKpi)と資格別修了率(completionRateByCertification)のみ集計結果をキャッシュする。
 *
 * 集計対象は SoftDelete 除外。paused 集計は採用しない(3 値モデル)。
 * Dashboard Action / Controller テストで Mockery 経由 mock するため `final` は付けない。
 */
class EnrollmentStatsService
{
    /**
     * 全体 KPI(learning / passed / failed 件数 + 資格別内訳)を返す。
     *
     * @return array{learning_count: int, passed_count: int, failed_count: int, total: int, by_certification: array<int, array{certification_id: string, certification_name: string, learning: int, passed: int, failed: int, total: int}>}
     */
    public function adminKpi(): array
    {
        return $this->rememberAdminAggregate(
            config('dashboard.admin_kpi_cache_key'),
            fn (): array => $this->computeAdminKpi(),
        );
    }

    private function computeAdminKpi(): array
    {
        $counts = DB::table('enrollments')
            ->whereNull('deleted_at')
            ->selectRaw('status, COUNT(*) as cnt')
            ->groupBy('status')
            ->pluck('cnt', 'status')
            ->all();

        $learning = (int) ($counts[EnrollmentStatus::Learning->value] ?? 0);
        $passed = (int) ($counts[EnrollmentStatus::Passed->value] ?? 0);
        $failed = (int) ($counts[EnrollmentStatus::Failed->value] ?? 0);

        return [
            'learning_count' => $learning,
            'passed_count' => $passed,
            'failed_count' => $failed,
            'total' => $learning + $passed + $failed,
            'by_certification' => $this->byCertification(),
        ];
    }

    /**
     * 資格別の受講生数(status 別の内訳付き)。
     *
     * @return array<string, array{learning: int, passed: int, failed: int}> キーは certification_id
     */
    public function perCertification(): array
    {
        $rows = DB::table('enrollments')
            ->whereNull('deleted_at')
            ->selectRaw('certification_id, status, COUNT(*) as cnt')
            ->groupBy('certification_id', 'status')
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $certId = (string) $row->certification_id;
            $result[$certId] ??= ['learning' => 0, 'passed' => 0, 'failed' => 0];
            $result[$certId][(string) $row->status] = (int) $row->cnt;
        }

        return $result;
    }

    /**
     * 資格別の修了率(passed / 全件)を Collection で返す。
     * 0 件の資格は除外する(0 % 表示は意味がないため)。
     * 一覧は受講生数(total)の多い順、上位 10 件まで。
     *
     * @return Collection<int, array{certification_id: string, certification_name: string, learning: int, passed: int, failed: int, total: int, completion_rate: float}>
     */
    public function completionRateByCertification(): Collection
    {
        return $this->rememberAdminAggregate(
            config('dashboard.admin_completion_rate_cache_key'),
            fn (): Collection => $this->computeCompletionRateByCertification(),
        );
    }

    private function computeCompletionRateByCertification(): Collection
    {
        return collect($this->byCertification())
            ->filter(fn (array $row): bool => $row['total'] > 0)
            ->map(function (array $row): array {
                $row['completion_rate'] = round($row['passed'] / $row['total'], 4);

                return $row;
            })
            ->sortByDesc('total')
            ->values();
    }

    /**
     * 管理者用集計だけを既定のキャッシュストアで再利用する。
     * ヒット時にロックは不要。ミス時は無効化と同じロックを使い、
     * 状態遷移前の集計が無効化後に書き戻される競合を抑止する。
     */
    private function rememberAdminAggregate(string $key, Closure $compute): mixed
    {
        $ttl = (int) config('dashboard.admin_cache_ttl_seconds');
        if ($ttl <= 0) {
            return $compute();
        }

        $cached = Cache::get($key);
        if ($cached !== null) {
            return $cached;
        }

        try {
            return Cache::lock(config('dashboard.admin_cache_lock_key'), 60)
                ->block(5, fn () => Cache::remember($key, $ttl, $compute));
        } catch (LockTimeoutException) {
            // ロック待ちが長いときは古い集計を保存せず、DB から直接表示する。
            return $compute();
        }
    }

    /** 状態変更が確定した後、全体 KPI と資格別修了率の両方を無効化する。 */
    public static function invalidateAdminDashboardCacheAfterCommit(): void
    {
        $invalidate = static function (): void {
            $forget = static function (): void {
                Cache::forget(config('dashboard.admin_kpi_cache_key'));
                Cache::forget(config('dashboard.admin_completion_rate_cache_key'));
            };

            try {
                Cache::lock(config('dashboard.admin_cache_lock_key'), 60)->block(5, $forget);
            } catch (Throwable $e) {
                // commit 済みの業務操作をキャッシュ障害で失敗扱いにしない。
                report($e);
                try {
                    $forget();
                } catch (Throwable $cacheError) {
                    report($cacheError);
                }
            }
        };

        if (DB::transactionLevel() > 0) {
            DB::afterCommit($invalidate);
        } else {
            $invalidate();
        }
    }

    /**
     * 資格別の集計を「資格 ID + 名前 + status 別件数」の配列で返す内部ヘルパー。
     *
     * @return array<int, array{certification_id: string, certification_name: string, learning: int, passed: int, failed: int, total: int}>
     */
    private function byCertification(): array
    {
        $rows = DB::table('enrollments')
            ->join('certifications', 'enrollments.certification_id', '=', 'certifications.id')
            ->whereNull('enrollments.deleted_at')
            ->selectRaw('enrollments.certification_id, certifications.name as certification_name, enrollments.status, COUNT(*) as cnt')
            ->groupBy('enrollments.certification_id', 'certifications.name', 'enrollments.status')
            ->get();

        $byCertification = [];
        foreach ($rows as $row) {
            $certId = (string) $row->certification_id;
            $byCertification[$certId] ??= [
                'certification_id' => $certId,
                'certification_name' => (string) $row->certification_name,
                'learning' => 0,
                'passed' => 0,
                'failed' => 0,
                'total' => 0,
            ];
            $byCertification[$certId][(string) $row->status] = (int) $row->cnt;
            $byCertification[$certId]['total'] += (int) $row->cnt;
        }

        $list = array_values($byCertification);
        usort($list, fn (array $a, array $b): int => $b['total'] <=> $a['total']);

        return $list;
    }
}
