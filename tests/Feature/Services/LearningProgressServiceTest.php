<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Models\Certification;
use App\Models\Chapter;
use App\Models\Enrollment;
use App\Models\Part;
use App\Models\Section;
use App\Models\SectionProgress;
use App\Models\User;
use App\Services\Learning\ProgressSummary;
use App\Services\LearningProgressService;
use App\UseCases\Dashboard\FetchStudentDashboardAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class LearningProgressServiceTest extends TestCase
{
    use RefreshDatabase;

    private function enrollment(string $name = '進捗検証資格'): Enrollment
    {
        $student = User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->published()->create(['name' => $name]);

        return Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();
    }

    private function mark(Enrollment $enrollment, Section $section): SectionProgress
    {
        return SectionProgress::factory()->forEnrollment($enrollment)->forSection($section)->create();
    }

    /**
     * 公開 Part 3 件、Chapter 4 件（うち空 1 件）、Section 5 件（うち読了 3 件）。
     * Part 1 の Chapter 1 は部分読了、Chapter 2 は全読了、Part 2 は全読了、Part 3 は空。
     */
    private function fixture(): array
    {
        $enrollment = $this->enrollment();
        $certification = $enrollment->certification;
        $part1 = Part::factory()->forCertification($certification)->published()->create(['order' => 1]);
        $part2 = Part::factory()->forCertification($certification)->published()->create(['order' => 2]);
        $part3 = Part::factory()->forCertification($certification)->published()->create(['order' => 3]);
        $chapter1 = Chapter::factory()->forPart($part1)->published()->create(['order' => 1]);
        $chapter2 = Chapter::factory()->forPart($part1)->published()->create(['order' => 2]);
        $chapter3 = Chapter::factory()->forPart($part2)->published()->create(['order' => 1]);
        $emptyChapter = Chapter::factory()->forPart($part3)->published()->create(['order' => 1]);
        $s1 = Section::factory()->forChapter($chapter1)->published()->create(['order' => 1]);
        $s2 = Section::factory()->forChapter($chapter1)->published()->create(['order' => 2]);
        Section::factory()->forChapter($chapter1)->published()->create(['order' => 3]);
        $s4 = Section::factory()->forChapter($chapter2)->published()->create(['order' => 1]);
        $s5 = Section::factory()->forChapter($chapter3)->published()->create(['order' => 1]);
        foreach ([$s1, $s4, $s5] as $section) {
            $this->mark($enrollment, $section);
        }

        return compact('enrollment', 'part1', 'part2', 'part3', 'chapter1', 'chapter2', 'chapter3', 'emptyChapter', 's1', 's2', 's4', 's5');
    }

    private function assertPartialProgress(ProgressSummary $summary): void
    {
        $this->assertSame([
            'sectionsTotal' => 5,
            'sectionsCompleted' => 3,
            'sectionCompletionRatio' => 0.6,
            'chaptersTotal' => 4,
            'chaptersCompleted' => 2,
            'chapterCompletionRatio' => 0.5,
            'partsTotal' => 3,
            'partsCompleted' => 1,
            'partCompletionRatio' => 0.3333,
            'overallCompletionRatio' => 0.6,
        ], get_object_vars($summary));
    }

    public function test_summary_preserves_all_four_levels_and_excludes_non_public_content_and_other_enrollments(): void
    {
        ['enrollment' => $enrollment, 'part1' => $part, 'chapter1' => $chapter, 's2' => $s2] = $this->fixture();

        // Section 自身、Chapter、Part の各非公開条件を個別に確認する。
        $draftSection = Section::factory()->forChapter($chapter)->draft()->create(['order' => 4]);
        $draftChapter = Chapter::factory()->forPart($part)->draft()->create(['order' => 3]);
        $sectionUnderDraftChapter = Section::factory()->forChapter($draftChapter)->published()->create(['order' => 1]);
        $draftPart = Part::factory()->forCertification($enrollment->certification)->draft()->create(['order' => 4]);
        $chapterUnderDraftPart = Chapter::factory()->forPart($draftPart)->published()->create(['order' => 1]);
        $sectionUnderDraftPart = Section::factory()->forChapter($chapterUnderDraftPart)->published()->create(['order' => 1]);
        foreach ([$draftSection, $sectionUnderDraftChapter, $sectionUnderDraftPart] as $section) {
            $this->mark($enrollment, $section);
        }

        $otherEnrollment = Enrollment::factory()->for($enrollment->certification)->learning()->create();
        $this->mark($otherEnrollment, $s2);

        $service = app(LearningProgressService::class);
        $this->assertPartialProgress($service->summarize($enrollment));
        $this->assertSame(0.6, $service->batchCalculateProgress(collect([$enrollment]))[$enrollment->id]);
    }

    public function test_empty_content_and_empty_published_hierarchies_do_not_count_as_completed(): void
    {
        $enrollment = $this->enrollment();
        $service = app(LearningProgressService::class);
        $empty = $service->summarize($enrollment);
        $this->assertSame(0, $empty->sectionsTotal);
        $this->assertSame(0, $empty->chaptersTotal);
        $this->assertSame(0, $empty->partsTotal);
        $this->assertSame(0.0, $empty->overallCompletionRatio);
        $this->assertSame([$enrollment->id => 0.0], $service->batchCalculateProgress(collect([$enrollment])));

        $part = Part::factory()->forCertification($enrollment->certification)->published()->create(['order' => 1]);
        Chapter::factory()->forPart($part)->published()->create(['order' => 1]);
        $summary = $service->summarize($enrollment);
        $this->assertSame(1, $summary->chaptersTotal);
        $this->assertSame(1, $summary->partsTotal);
        $this->assertSame(0, $summary->chaptersCompleted);
        $this->assertSame(0, $summary->partsCompleted);
        $this->assertSame(0.0, $summary->chapterCompletionRatio);
        $this->assertSame(0.0, $summary->partCompletionRatio);
        $this->assertSame(0.0, $summary->overallCompletionRatio);
    }

    public function test_full_completion_and_unmark_are_reflected_on_next_read_without_cache(): void
    {
        $enrollment = $this->enrollment();
        $part = Part::factory()->forCertification($enrollment->certification)->published()->create(['order' => 1]);
        $chapter = Chapter::factory()->forPart($part)->published()->create(['order' => 1]);
        $section = Section::factory()->forChapter($chapter)->published()->create(['order' => 1]);
        $service = app(LearningProgressService::class);

        $this->assertSame(0.0, $service->summarize($enrollment)->overallCompletionRatio);
        $record = $this->mark($enrollment, $section);
        $complete = $service->summarize($enrollment);
        $this->assertSame(1, $complete->sectionsCompleted);
        $this->assertSame(1, $complete->chaptersCompleted);
        $this->assertSame(1, $complete->partsCompleted);
        $this->assertSame(1.0, $complete->sectionCompletionRatio);
        $this->assertSame(1.0, $complete->chapterCompletionRatio);
        $this->assertSame(1.0, $complete->partCompletionRatio);
        $this->assertSame(1.0, $complete->overallCompletionRatio);
        $this->assertTrue($service->isSectionCompleted($enrollment, $section));

        $record->delete();
        $this->assertSame(0.0, $service->summarize($enrollment)->overallCompletionRatio);
        $this->assertFalse($service->isSectionCompleted($enrollment, $section));
        $this->assertSame([], $service->completedSectionIds($enrollment));
    }

    public function test_batch_ratios_keep_enrollments_separate_and_use_one_query(): void
    {
        ['enrollment' => $enrollment, 's2' => $s2] = $this->fixture();
        $other = Enrollment::factory()->for($enrollment->certification)->learning()->create();
        $this->mark($other, $s2);
        $empty = $this->enrollment('教材なし資格');
        $service = app(LearningProgressService::class);
        $this->assertSame([], $service->batchCalculateProgress(collect()));

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $ratios = $service->batchCalculateProgress(collect([$enrollment, $other, $empty]));
            $queries = count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertSame([$enrollment->id => 0.6, $other->id => 0.2, $empty->id => 0.0], $ratios);
        $this->assertSame(1, $queries);
        foreach ([$enrollment, $other, $empty] as $item) {
            $this->assertSame($service->summarize($item)->overallCompletionRatio, $ratios[$item->id]);
        }
    }

    public function test_chapter_card_counts_percent_and_completion_badges_match_existing_values(): void
    {
        $f = $this->fixture();
        $service = app(LearningProgressService::class);
        $result = $service->chapterProgressForPart($f['part1'], $f['enrollment']);
        $this->assertSame([$f['chapter1']->id, $f['chapter2']->id], $result['chapters']->pluck('id')->all());
        $this->assertSame(['total' => 3, 'done' => 1, 'isCompleted' => false, 'percent' => 33], $result['chapterProgress'][$f['chapter1']->id]);
        $this->assertSame(['total' => 1, 'done' => 1, 'isCompleted' => true, 'percent' => 100], $result['chapterProgress'][$f['chapter2']->id]);
        $this->assertSame(1, $result['completedByChapter'][$f['chapter1']->id]);

        $empty = $service->chapterProgressForPart($f['part3'], $f['enrollment']);
        $this->assertSame(['total' => 0, 'done' => 0, 'isCompleted' => false, 'percent' => 0], $empty['chapterProgress'][$f['emptyChapter']->id]);

        $unregistered = $service->chapterProgressForPart($f['part1'], null);
        $this->assertSame([], $unregistered['completedByChapter']);
        $this->assertSame(['total' => 3, 'done' => 0, 'isCompleted' => false, 'percent' => 0], $unregistered['chapterProgress'][$f['chapter1']->id]);
    }

    public function test_section_read_states_can_be_filtered_and_do_not_leak_other_students_progress(): void
    {
        $f = $this->fixture();
        $service = app(LearningProgressService::class);
        $other = Enrollment::factory()->for($f['enrollment']->certification)->learning()->create();
        $this->mark($other, $f['s2']);

        $this->assertEqualsCanonicalizing([$f['s1']->id, $f['s4']->id, $f['s5']->id], $service->completedSectionIds($f['enrollment']));
        $this->assertSame([$f['s1']->id], $service->completedSectionIds($f['enrollment'], collect([$f['s1']->id, $f['s2']->id])));
        $this->assertSame([], $service->completedSectionIds($f['enrollment'], collect()));
        $this->assertSame([], $service->completedSectionIds(null));
        $this->assertTrue($service->isSectionCompleted($f['enrollment'], $f['s1']));
        $this->assertFalse($service->isSectionCompleted($f['enrollment'], $f['s2']));
        $this->assertFalse($service->isSectionCompleted(null, $f['s1']));
    }

    public function test_student_learning_pages_and_dashboard_return_same_progress_as_staff_details(): void
    {
        $f = $this->fixture();
        $enrollment = $f['enrollment'];
        $student = $enrollment->user;

        $learning = $this->actingAs($student)->get(route('learning.enrollments.show', $enrollment))->assertOk();
        $this->assertPartialProgress($learning->viewData('progress'));
        $this->get(route('learning.parts.show', $f['part1']))->assertOk()
            ->assertViewHas('chapterProgress', fn (array $progress) => $progress[$f['chapter1']->id]['percent'] === 33);
        $this->get(route('learning.chapters.show', $f['chapter1']))->assertOk()
            ->assertViewHas('completedSectionIds', [$f['s1']->id]);
        $this->get(route('learning.sections.show', $f['s1']))->assertOk()
            ->assertViewHas('completed', true);
        $this->get(route('learning.sections.show', $f['s2']))->assertOk()
            ->assertViewHas('completed', false);

        $dashboard = app(FetchStudentDashboardAction::class)($student);
        $card = $dashboard->enrollmentCards->firstWhere('enrollmentId', $enrollment->id);
        $this->assertSame(0.6, $card->progressRatio);

        $admin = User::factory()->admin()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $enrollment->certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);

        foreach ([$admin, $coach] as $staff) {
            $detail = $this->actingAs($staff)->get(route('enrollments.show', $enrollment))->assertOk();
            $this->assertPartialProgress($detail->viewData('progress'));
        }
    }
}
