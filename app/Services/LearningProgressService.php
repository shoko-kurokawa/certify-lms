<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ContentStatus;
use App\Models\Chapter;
use App\Models\Enrollment;
use App\Models\Part;
use App\Models\Section;
use App\Services\Learning\ProgressSummary;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 教材の読了状態と Section / Chapter / Part / 資格の進捗集計。
 *
 * 既存の集計・完了条件・丸めを維持する。資格全体の完了率は Section の比率。
 * ダッシュボードは従来どおり受講登録ごとの比率を一括取得する。
 * 認可と教材の閲覧可否は呼び出し元が担当し、読了状態の更新は既存 Action が担当する。
 */
final class LearningProgressService
{
    /**
     * 学習進捗 (Section→Chapter→Part→資格 完了率) の 4 階層サマリを算出する。
     */
    public function summarize(Enrollment $enrollment): ProgressSummary
    {
        $totals = $this->fetchSectionTotals($enrollment);

        $partsTotal = Part::query()
            ->where('certification_id', $enrollment->certification_id)
            ->where('status', ContentStatus::Published->value)
            ->count();

        $chaptersTotal = Chapter::query()
            ->whereHas('part', function ($q) use ($enrollment) {
                $q->where('certification_id', $enrollment->certification_id)
                    ->where('status', ContentStatus::Published->value);
            })
            ->where('status', ContentStatus::Published->value)
            ->count();

        $sectionsTotal = (int) $totals->sections_total;
        $sectionsCompleted = (int) $totals->sections_completed;
        $sectionRatio = $this->ratio($sectionsCompleted, $sectionsTotal);

        $chaptersCompleted = $this->countCompletedChapters($enrollment);
        $partsCompleted = $this->countCompletedParts($enrollment);

        $chapterRatio = $this->ratio($chaptersCompleted, $chaptersTotal);
        $partRatio = $this->ratio($partsCompleted, $partsTotal);

        return new ProgressSummary(
            sectionsTotal: $sectionsTotal,
            sectionsCompleted: $sectionsCompleted,
            sectionCompletionRatio: $sectionRatio,
            chaptersTotal: $chaptersTotal,
            chaptersCompleted: $chaptersCompleted,
            chapterCompletionRatio: $chapterRatio,
            partsTotal: $partsTotal,
            partsCompleted: $partsCompleted,
            partCompletionRatio: $partRatio,
            overallCompletionRatio: $sectionRatio,
        );
    }

    private function fetchSectionTotals(Enrollment $enrollment): object
    {
        return $this->publishedSectionsQuery()
            ->leftJoin('section_progresses', function ($join) use ($enrollment) {
                $join->on('section_progresses.section_id', '=', 'sections.id')
                    ->where('section_progresses.enrollment_id', '=', $enrollment->id);
            })
            ->where('parts.certification_id', $enrollment->certification_id)
            ->selectRaw('COUNT(sections.id) AS sections_total, COUNT(section_progresses.id) AS sections_completed')
            ->first() ?? (object) ['sections_total' => 0, 'sections_completed' => 0];
    }

    private function countCompletedChapters(Enrollment $enrollment): int
    {
        // 公開済 Chapter のうち、配下の公開済 Section が全て読了済かを Chapter 単位で判定。
        $rows = DB::table('chapters')
            ->join('parts', 'parts.id', '=', 'chapters.part_id')
            ->leftJoin('sections', function ($join) {
                $join->on('sections.chapter_id', '=', 'chapters.id')
                    ->where('sections.status', ContentStatus::Published->value);
            })
            ->leftJoin('section_progresses', function ($join) use ($enrollment) {
                $join->on('section_progresses.section_id', '=', 'sections.id')
                    ->where('section_progresses.enrollment_id', '=', $enrollment->id);
            })
            ->where('parts.certification_id', $enrollment->certification_id)
            ->where('parts.status', ContentStatus::Published->value)
            ->where('chapters.status', ContentStatus::Published->value)
            ->groupBy('chapters.id')
            ->selectRaw('chapters.id AS chapter_id, COUNT(sections.id) AS total, COUNT(section_progresses.id) AS done')
            ->get();

        return $this->countFullyCompleted($rows);
    }

    private function countCompletedParts(Enrollment $enrollment): int
    {
        $rows = DB::table('parts')
            ->leftJoin('chapters', function ($join) {
                $join->on('chapters.part_id', '=', 'parts.id')
                    ->where('chapters.status', ContentStatus::Published->value);
            })
            ->leftJoin('sections', function ($join) {
                $join->on('sections.chapter_id', '=', 'chapters.id')
                    ->where('sections.status', ContentStatus::Published->value);
            })
            ->leftJoin('section_progresses', function ($join) use ($enrollment) {
                $join->on('section_progresses.section_id', '=', 'sections.id')
                    ->where('section_progresses.enrollment_id', '=', $enrollment->id);
            })
            ->where('parts.certification_id', $enrollment->certification_id)
            ->where('parts.status', ContentStatus::Published->value)
            ->groupBy('parts.id')
            ->selectRaw('parts.id AS part_id, COUNT(sections.id) AS total, COUNT(section_progresses.id) AS done')
            ->get();

        return $this->countFullyCompleted($rows);
    }

    /**
     * 受講中の各 Enrollment の Section 単位完了率を 1 クエリでまとめて算出する (N+1 回避)。
     * 戻り値のキーは Enrollment.id、値は Section 単位の完了率(0.0〜1.0、未集計時 0.0)。
     *
     * @param \Illuminate\Database\Eloquent\Collection<int, Enrollment> $enrollments
     *
     * @return array<string, float>
     */
    public function batchCalculateProgress(Collection $enrollments): array
    {
        if ($enrollments->isEmpty()) {
            return [];
        }

        $enrollmentIds = $enrollments->pluck('id')->all();
        $certificationIds = $enrollments->pluck('certification_id')->unique()->values()->all();

        $rows = $this->publishedSectionsQuery()
            ->join('enrollments', 'enrollments.certification_id', '=', 'parts.certification_id')
            ->leftJoin('section_progresses', function ($join): void {
                $join->on('section_progresses.section_id', '=', 'sections.id')
                    ->on('section_progresses.enrollment_id', '=', 'enrollments.id');
            })
            ->whereIn('enrollments.id', $enrollmentIds)
            ->whereIn('parts.certification_id', $certificationIds)
            ->groupBy('enrollments.id')
            ->selectRaw('enrollments.id AS enrollment_id, COUNT(sections.id) AS total, COUNT(section_progresses.id) AS done')
            ->get();

        $result = [];
        foreach ($enrollmentIds as $id) {
            $result[$id] = 0.0;
        }

        foreach ($rows as $row) {
            $total = (int) $row->total;
            $done = (int) $row->done;
            $result[(string) $row->enrollment_id] = $this->ratio($done, $total);
        }

        return $result;
    }

    /**
     * Part 内の公開 Chapter と読了数・表示用達成率を準備する。
     * 未登録時は読了数 0。既存の Chapter バッジ用の判定・整数丸めを維持する。
     *
     * @return array{chapters: \Illuminate\Database\Eloquent\Collection<int, Chapter>, completedByChapter: array<string, int>, chapterProgress: array<string, array{total: int, done: int, isCompleted: bool, percent: int}>}
     */
    public function chapterProgressForPart(Part $part, ?Enrollment $enrollment): array
    {
        $chapters = $part->chapters()
            ->where('status', ContentStatus::Published->value)
            ->ordered()
            ->withCount([
                'sections as sections_total_count' => fn ($q) => $q
                    ->where('status', ContentStatus::Published->value),
            ])
            ->get();

        $completedByChapter = [];
        if ($enrollment !== null && $chapters->isNotEmpty()) {
            $rows = DB::table('sections')
                ->join('section_progresses', function ($join) use ($enrollment) {
                    $join->on('section_progresses.section_id', '=', 'sections.id')
                        ->where('section_progresses.enrollment_id', '=', $enrollment->id);
                })
                ->whereIn('sections.chapter_id', $chapters->pluck('id'))
                ->where('sections.status', ContentStatus::Published->value)
                ->groupBy('sections.chapter_id')
                ->selectRaw('sections.chapter_id AS chapter_id, COUNT(*) AS done')
                ->get();

            foreach ($rows as $row) {
                $completedByChapter[(string) $row->chapter_id] = (int) $row->done;
            }
        }

        $chapterProgress = [];
        foreach ($chapters as $chapter) {
            $total = (int) ($chapter->sections_total_count ?? 0);
            $done = (int) ($completedByChapter[$chapter->id] ?? 0);
            $chapterProgress[$chapter->id] = [
                'total' => $total,
                'done' => $done,
                'isCompleted' => $total > 0 && $done >= $total,
                'percent' => $total > 0 ? (int) round($done / $total * 100) : 0,
            ];
        }

        return [
            'chapters' => $chapters,
            'completedByChapter' => $completedByChapter,
            'chapterProgress' => $chapterProgress,
        ];
    }

    /**
     * 受講登録単位の読了済 Section ID。対象 ID が指定された場合だけ範囲を絞る。
     *
     * @param Collection<int, string>|null $sectionIds
     *
     * @return array<int, string>
     */
    public function completedSectionIds(?Enrollment $enrollment, ?Collection $sectionIds = null): array
    {
        if ($enrollment === null || ($sectionIds !== null && $sectionIds->isEmpty())) {
            return [];
        }

        $query = $enrollment->sectionProgresses();
        if ($sectionIds !== null) {
            $query->whereIn('section_id', $sectionIds);
        }

        return $query->pluck('section_id')->all();
    }

    public function isSectionCompleted(?Enrollment $enrollment, Section $section): bool
    {
        return $enrollment !== null
            && $enrollment->sectionProgresses()->where('section_id', $section->id)->exists();
    }

    private function publishedSectionsQuery(): Builder
    {
        return DB::table('sections')
            ->join('chapters', 'chapters.id', '=', 'sections.chapter_id')
            ->join('parts', 'parts.id', '=', 'chapters.part_id')
            ->where('parts.status', ContentStatus::Published->value)
            ->where('chapters.status', ContentStatus::Published->value)
            ->where('sections.status', ContentStatus::Published->value);
    }

    private function ratio(int $done, int $total): float
    {
        return $total === 0 ? 0.0 : round($done / $total, 4);
    }

    private function countFullyCompleted(Collection $rows): int
    {
        $completed = 0;
        foreach ($rows as $row) {
            if ((int) $row->total > 0 && (int) $row->total === (int) $row->done) {
                $completed++;
            }
        }

        return $completed;
    }
}
