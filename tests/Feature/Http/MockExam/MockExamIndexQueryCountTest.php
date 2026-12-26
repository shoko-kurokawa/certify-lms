<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MockExam;

use App\Models\Certification;
use App\Models\MockExam;
use App\Models\MockExamQuestion;
use App\Models\QuestionCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 模試マスタ一覧の N+1 非回帰と、表示内容・検索・並び順・認可の維持を検証する。
 */
class MockExamIndexQueryCountTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_query_count_does_not_grow_with_mock_exam_count(): void
    {
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->published()->create();
        $this->createMockExams($certification, 2);
        $this->actingAs($admin);

        $baseline = $this->countQueriesFor(
            fn () => $this->get(route('admin.mock-exams.index'))->assertOk()
                ->assertViewHas('mockExams', fn ($rows) => $rows->count() === 2)
        );
        $this->createMockExams($certification, 10);
        $scaled = $this->countQueriesFor(
            fn () => $this->get(route('admin.mock-exams.index'))->assertOk()
                ->assertViewHas('mockExams', fn ($rows) => $rows->count() === 12)
        );

        fwrite(STDOUT, sprintf("\nMock exam index queries: 2 rows = %d, 12 rows = %d\n", $baseline, $scaled));

        $this->assertLessThanOrEqual(
            $baseline + 3,
            $scaled,
            "模試マスタ一覧で N+1 が再発している (基準 {$baseline} → 増加後 {$scaled})。所属資格 / 作成者 / 更新者 / 問題数を一括取得すること",
        );
    }

    public function test_index_eager_loads_relations_and_returns_actual_question_counts(): void
    {
        $admin = User::factory()->admin()->create();
        $creator = User::factory()->admin()->create(['name' => '作成者A']);
        $updater = User::factory()->admin()->create(['name' => '更新者B']);
        $cert = Certification::factory()->published()->create(['name' => 'T-A-01 確認用資格']);
        $category = QuestionCategory::factory()->forCertification($cert)->create();
        $exam = MockExam::factory()->forCertification($cert)->published()->create([
            'title' => '問題あり模試',
            'passing_score' => 75,
            'created_by_user_id' => $creator->id,
            'updated_by_user_id' => $updater->id,
        ]);
        MockExamQuestion::factory()->forMockExam($exam)->forCategory($category)->count(3)->create();
        $empty = MockExam::factory()->forCertification($cert)->draft()->create([
            'title' => '問題なし模試',
            'created_by_user_id' => $creator->id,
            'updated_by_user_id' => $updater->id,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.mock-exams.index'))->assertOk()
            ->assertSee($cert->name)->assertSee($updater->name)->assertSee('75%')
            ->assertSee($exam->title)->assertSee($empty->title);
        $rows = $response->viewData('mockExams')->getCollection()->keyBy('id');

        foreach ([$exam, $empty] as $source) {
            $row = $rows->get($source->id);
            $this->assertNotNull($row);
            foreach (['certification', 'createdBy', 'updatedBy'] as $relation) {
                $this->assertTrue($row->relationLoaded($relation));
            }
            $this->assertSame($cert->id, $row->certification->id);
            $this->assertSame($creator->id, $row->createdBy->id);
            $this->assertSame($updater->id, $row->updatedBy->id);
            $this->assertSame($source->passing_score, $row->passing_score);
            $this->assertSame($source->is_published, $row->is_published);
            $this->assertFalse($row->relationLoaded('mockExamQuestions'), '問題本体は一覧に不要');
        }
        $this->assertEquals(3, $rows[$exam->id]->mock_exam_questions_count);
        $this->assertEquals(0, $rows[$empty->id]->mock_exam_questions_count);
    }

    public function test_index_preserves_filters_order_and_twenty_row_pagination(): void
    {
        $admin = User::factory()->admin()->create();
        [$cert, $otherCert] = Certification::factory()->published()->count(2)->create()->sortBy('id')->values()->all();
        $factory = MockExam::factory()->forCertification($cert)->published()->state([
            'created_by_user_id' => $admin->id,
            'updated_by_user_id' => $admin->id,
        ]);
        $older = $factory->create(['title' => '対象 旧', 'order' => 0, 'updated_at' => now()->subDay()]);
        $newer = $factory->create(['title' => '対象 新', 'order' => 0, 'updated_at' => now()]);
        $expectedIds = [$newer->id, $older->id];
        for ($i = 1; $i <= 20; $i++) {
            $expectedIds[] = $factory->create(['title' => '対象 '.$i, 'order' => $i])->id;
        }
        $factory->create(['title' => 'キーワード外']);
        $draft = $factory->draft()->create(['title' => '対象 下書き']);
        $other = $factory->forCertification($otherCert)->create(['title' => '対象 別資格', 'order' => 0]);

        $this->actingAs($admin);
        $filters = ['keyword' => '対象', 'certification_id' => $cert->id, 'is_published' => '1'];
        $firstPage = $this->get(route('admin.mock-exams.index', $filters))->assertOk()->viewData('mockExams');
        $this->assertSame(22, $firstPage->total());
        $this->assertSame(20, $firstPage->perPage());
        $this->assertSame(array_slice($expectedIds, 0, 20), $firstPage->pluck('id')->all());
        $secondPage = $this->get(route('admin.mock-exams.index', $filters + ['page' => 2]))->assertOk()->viewData('mockExams');
        $this->assertSame(array_slice($expectedIds, 20), $secondPage->pluck('id')->all());
        $this->assertStringContainsString('certification_id='.$cert->id, $firstPage->nextPageUrl());

        $drafts = $this->get(route('admin.mock-exams.index', array_replace($filters, ['is_published' => '0'])))
            ->assertOk()->viewData('mockExams');
        $this->assertSame([$draft->id], $drafts->pluck('id')->all());

        $all = $this->get(route('admin.mock-exams.index', ['keyword' => '対象', 'is_published' => '1', 'page' => 2]))
            ->assertOk()->viewData('mockExams');
        $this->assertSame(23, $all->total());
        $this->assertSame([$expectedIds[20], $expectedIds[21], $other->id], $all->pluck('id')->all());
    }

    public function test_coach_index_still_returns_only_assigned_certification_exams(): void
    {
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->create();
        $assigned = Certification::factory()->published()->create();
        $other = Certification::factory()->published()->create();
        $assigned->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
        $allowed = MockExam::factory()->forCertification($assigned)->create();
        MockExam::factory()->forCertification($other)->create();

        $rows = $this->actingAs($coach)->get(route('admin.mock-exams.index'))->assertOk()->viewData('mockExams');
        $this->assertSame([$allowed->id], $rows->pluck('id')->all());
        $this->assertSame(0, $this->get(route('admin.mock-exams.index', ['certification_id' => $other->id]))
            ->assertOk()->viewData('mockExams')->total());
    }

    private function createMockExams(Certification $certification, int $count): void
    {
        MockExam::factory()->count($count)->forCertification($certification)->create();
    }

    private function countQueriesFor(\Closure $closure): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $closure();

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }
}
