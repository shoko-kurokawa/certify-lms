<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaBoard;

use App\Enums\QaThreadStatus;
use App\Models\Certification;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class QaBoardTest extends TestCase
{
    use RefreshDatabase;

    private function assignCoach(Certification $certification, User $coach): void
    {
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $certification->created_by_user_id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
    }

    public function test_student_can_post_to_published_certification_without_enrollment(): void
    {
        $student = User::factory()->student()->create();
        $certification = Certification::factory()->published()->create();
        $this->actingAs($student)->get(route('qa-board.create'))->assertOk();
        $response = $this->post(route('qa-board.store'), [
            'certification_id' => $certification->id,
            'title' => '質問タイトル',
            'body' => '質問本文',
        ]);
        $thread = QaThread::sole();
        $response->assertRedirect(route('qa-board.show', $thread));
        $this->assertSame($student->id, $thread->user_id);
        $this->assertSame($certification->id, $thread->certification_id);
        $this->assertSame(QaThreadStatus::Open, $thread->status);
        $this->get(route('qa-board.show', $thread))->assertOk()->assertSee('質問タイトル');
    }

    public function test_student_can_read_other_students_threads_but_cannot_edit_or_resolve(): void
    {
        $student = User::factory()->student()->create();
        $thread = QaThread::factory()->create();
        $this->actingAs($student)->get(route('qa-board.show', $thread))->assertOk();
        $this->get(route('qa-board.edit', $thread))->assertForbidden();
        $this->patchJson(route('qa-board.update', $thread), ['title' => '改変', 'body' => '改変'])->assertForbidden();
        $this->post(route('qa-board.resolve', $thread))->assertForbidden();
        $this->post(route('qa-board.unresolve', $thread))->assertForbidden();
        $this->delete(route('qa-board.destroy', $thread))->assertForbidden();
    }

    public function test_author_can_edit_resolve_and_unresolve_even_when_replies_exist(): void
    {
        $thread = QaThread::factory()->create();
        $this->actingAs($thread->user)->get(route('qa-board.edit', $thread))->assertOk();
        $this->patch(route('qa-board.update', $thread), [
            'title' => '変更後',
            'body' => '本文変更',
        ])->assertRedirect(route('qa-board.show', $thread));
        $this->assertSame('変更後', $thread->fresh()->title);
        $this->post(route('qa-board.resolve', $thread))->assertRedirect(route('qa-board.show', $thread));
        $this->assertSame(QaThreadStatus::Resolved, $thread->fresh()->status);
        $this->assertNotNull($thread->fresh()->resolved_at);

        $this->post(route('qa-board.replies.store', $thread), ['body' => '解決後の補足'])
            ->assertRedirect(route('qa-board.show', $thread));
        $this->patch(route('qa-board.update', $thread), ['title' => '解決後の編集', 'body' => '本文'])
            ->assertRedirect(route('qa-board.show', $thread));
        $this->post(route('qa-board.unresolve', $thread))->assertRedirect(route('qa-board.show', $thread));
        $this->assertSame(QaThreadStatus::Open, $thread->fresh()->status);
        $this->assertNull($thread->fresh()->resolved_at);
    }

    public function test_thread_certification_cannot_be_changed(): void
    {
        $thread = QaThread::factory()->create();
        $another = Certification::factory()->published()->create();
        $this->actingAs($thread->user)->patchJson(route('qa-board.update', $thread), [
            'certification_id' => $another->id,
            'title' => '変更',
            'body' => '変更',
        ])->assertUnprocessable()->assertJsonValidationErrors('certification_id');
        $this->assertSame($thread->certification_id, $thread->fresh()->certification_id);
    }

    public function test_thread_author_can_delete_only_when_unanswered(): void
    {
        $thread = QaThread::factory()->create();
        $reply = QaReply::factory()->for($thread, 'thread')->create();
        $this->actingAs($thread->user)
            ->deleteJson(route('qa-board.destroy', $thread))
            ->assertStatus(409);

        $this->from(route('qa-board.show', $thread))
            ->delete(route('qa-board.destroy', $thread))
            ->assertRedirect(route('qa-board.show', $thread))
            ->assertSessionHas('error', '回答がある質問は削除できません。');

        $this->assertDatabaseHas('qa_threads', ['id' => $thread->id]);
        $this->assertDatabaseHas('qa_replies', ['id' => $reply->id]);

        $reply->delete();
        $this->delete(route('qa-board.destroy', $thread))->assertRedirect(route('qa-board.index'));
        $this->assertDatabaseMissing('qa_threads', ['id' => $thread->id]);
    }

    public function test_student_can_reply_edit_and_delete_own_reply_only(): void
    {
        $thread = QaThread::factory()->create();
        $student = User::factory()->student()->create();
        $foreignReply = QaReply::factory()->for($thread, 'thread')->create();
        $this->actingAs($student)->post(route('qa-board.replies.store', $thread), ['body' => '自分の回答'])
            ->assertRedirect(route('qa-board.show', $thread));
        $reply = $thread->replies()->where('user_id', $student->id)->sole();
        $this->get(route('qa-board.replies.edit', [$thread, $reply]))->assertOk();
        $this->patch(route('qa-board.replies.update', [$thread, $reply]), ['body' => '編集後'])
            ->assertRedirect(route('qa-board.show', $thread));
        $this->assertSame('編集後', $reply->fresh()->body);
        $this->get(route('qa-board.replies.edit', [$thread, $foreignReply]))->assertForbidden();
        $this->patchJson(route('qa-board.replies.update', [$thread, $foreignReply]), ['body' => '改変'])->assertForbidden();
        $this->delete(route('qa-board.replies.destroy', [$thread, $foreignReply]))->assertForbidden();
        $this->delete(route('qa-board.replies.destroy', [$thread, $reply]))->assertRedirect(route('qa-board.show', $thread));
        $this->assertDatabaseMissing('qa_replies', ['id' => $reply->id]);
    }

    public function test_coach_can_view_and_reply_only_for_assigned_certifications(): void
    {
        $coach = User::factory()->coach()->create();
        $own = QaThread::factory()->create();
        $foreign = QaThread::factory()->create();
        $this->assignCoach($own->certification, $coach);
        $this->actingAs($coach)->get(route('qa-board.index'))->assertOk()
            ->assertViewHas('threads', fn ($threads) => $threads->pluck('id')->all() === [$own->id]);
        $this->get(route('qa-board.show', $own))->assertOk();
        $this->get(route('qa-board.show', $foreign))->assertForbidden();
        $this->post(route('qa-board.replies.store', $foreign), ['body' => '担当外'])->assertForbidden();
        $this->post(route('qa-board.replies.store', $own), ['body' => '回答'])
            ->assertRedirect(route('qa-board.show', $own));
        $reply = $own->replies()->sole();
        $this->patch(route('qa-board.replies.update', [$own, $reply]), ['body' => '編集'])
            ->assertRedirect(route('qa-board.show', $own));
        $this->delete(route('qa-board.replies.destroy', [$own, $reply]))->assertRedirect(route('qa-board.show', $own));
        $this->get(route('qa-board.create'))->assertForbidden();
        $this->postJson(route('qa-board.store'), ['certification_id' => $own->certification_id, 'title' => '質問', 'body' => '本文'])
            ->assertForbidden();
        $this->post(route('qa-board.resolve', $own))->assertForbidden();
    }

    public function test_unpublished_threads_hidden_and_return_404_for_students_and_coaches(): void
    {
        $coach = User::factory()->coach()->create();
        $student = User::factory()->student()->create();
        $certification = Certification::factory()->archived()->create();
        $thread = QaThread::factory()->for($certification)->for($student, 'user')->create();
        $this->assignCoach($certification, $coach);
        foreach ([$student, $coach] as $user) {
            $this->actingAs($user)->get(route('qa-board.index'))->assertOk()
                ->assertViewHas('threads', fn ($threads) => $threads->isEmpty());
            $this->get(route('qa-board.show', $thread))->assertNotFound();
            $this->postJson(route('qa-board.replies.store', $thread), ['body' => '回答'])->assertNotFound();
        }
        $this->actingAs($student)->get(route('qa-board.edit', $thread))->assertNotFound();
        $this->delete(route('qa-board.destroy', $thread))->assertNotFound();
    }

    public function test_admin_moderates_all_certifications_and_cascade_deletes_threads(): void
    {
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->archived()->create();
        $thread = QaThread::factory()->for($certification)->create();
        $reply = QaReply::factory()->for($thread, 'thread')->create();
        $anotherReply = QaReply::factory()->for($thread, 'thread')->create();
        $this->actingAs($admin)->get(route('admin.qa-board.index'))->assertOk()
            ->assertViewHas('threads', fn ($threads) => $threads->pluck('id')->contains($thread->id));
        $this->get(route('admin.qa-board.show', $thread))->assertOk();
        $this->post(route('qa-board.replies.store', $thread), ['body' => '管理者回答'])->assertForbidden();
        $this->patchJson(route('qa-board.update', $thread), ['title' => '管理編集', 'body' => '本文'])->assertForbidden();
        $this->post(route('qa-board.resolve', $thread))->assertForbidden();
        $this->delete(route('admin.qa-board.replies.destroy', [$thread, $reply]))
            ->assertRedirect(route('admin.qa-board.show', $thread));
        $this->assertDatabaseMissing('qa_replies', ['id' => $reply->id]);
        $this->delete(route('admin.qa-board.destroy', $thread))->assertRedirect(route('admin.qa-board.index'));
        $this->assertDatabaseMissing('qa_threads', ['id' => $thread->id]);
        $this->assertDatabaseMissing('qa_replies', ['id' => $anotherReply->id]);
    }

    public function test_reply_id_cannot_be_used_under_unrelated_thread(): void
    {
        $student = User::factory()->student()->create();
        $thread = QaThread::factory()->create();
        $other = QaThread::factory()->create();
        $reply = QaReply::factory()->for($other, 'thread')->for($student, 'user')->create();
        $this->actingAs($student)->get(route('qa-board.replies.edit', [$thread, $reply]))->assertNotFound();
        $this->patchJson(route('qa-board.replies.update', [$thread, $reply]), ['body' => '変更'])->assertNotFound();
        $this->delete(route('qa-board.replies.destroy', [$thread, $reply]))->assertNotFound();
        $this->actingAs(User::factory()->admin()->create())->delete(route('admin.qa-board.replies.destroy', [$thread, $reply]))->assertNotFound();
        $this->assertDatabaseHas('qa_replies', ['id' => $reply->id]);
    }

    public function test_graduated_user_and_guest_cannot_access_board(): void
    {
        $this->get(route('qa-board.index'))->assertRedirect('/login');
        $student = User::factory()->student()->graduated()->create();
        $thread = QaThread::factory()->for($student, 'user')->create();
        $this->actingAs($student)->get(route('qa-board.index'))->assertForbidden();
        $this->get(route('qa-board.show', $thread))->assertForbidden();
        $this->postJson(route('qa-board.replies.store', $thread), ['body' => '回答'])->assertForbidden();
    }

    public function test_non_admin_cannot_use_moderation_routes(): void
    {
        $thread = QaThread::factory()->create();
        $this->actingAs($thread->user)->get(route('admin.qa-board.index'))->assertForbidden();
        $this->delete(route('admin.qa-board.destroy', $thread))->assertForbidden();
    }

    public function test_validation_and_length_limits(): void
    {
        $student = User::factory()->student()->create();
        $cert = Certification::factory()->published()->create();
        $archived = Certification::factory()->archived()->create();
        $thread = QaThread::factory()->for($cert)->create();
        $this->actingAs($student)->postJson(route('qa-board.store'), [])
            ->assertUnprocessable()->assertJsonValidationErrors(['certification_id', 'title', 'body']);
        $this->postJson(route('qa-board.store'), [
            'certification_id' => $archived->id, 'title' => '質問', 'body' => '本文',
        ])->assertUnprocessable()->assertJsonValidationErrors('certification_id');
        $this->postJson(route('qa-board.store'), [
            'certification_id' => $cert->id, 'title' => str_repeat('あ', 201), 'body' => str_repeat('あ', 5001),
        ])->assertUnprocessable()->assertJsonValidationErrors(['title', 'body']);
        $this->postJson(route('qa-board.replies.store', $thread), [])->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->postJson(route('qa-board.replies.store', $thread), ['body' => str_repeat('あ', 5001)])
            ->assertUnprocessable()->assertJsonValidationErrors('body');
    }

    public function test_combined_filters_search_title_body_and_reply_body(): void
    {
        $cert = Certification::factory()->published()->create();
        $byTitle = QaThread::factory()->for($cert)->create(['title' => '固有キーワード', 'body' => '本文']);
        $byBody = QaThread::factory()->for($cert)->create(['title' => '質問', 'body' => '固有キーワード']);
        $byReply = QaThread::factory()->for($cert)->create(['title' => '質問', 'body' => '本文']);
        QaReply::factory()->for($byReply, 'thread')->create(['body' => '固有キーワード']);
        QaThread::factory()->for($cert)->resolved()->create(['title' => '固有キーワード']);
        QaThread::factory()->create(['title' => '固有キーワード']);
        $this->actingAs(User::factory()->student()->create())
            ->get(route('qa-board.index', ['certification_id' => $cert->id, 'status' => 'unresolved', 'keyword' => '固有キーワード']))
            ->assertOk()->assertViewHas('threads', function ($threads) use ($byTitle, $byBody, $byReply): bool {
                return $threads->total() === 3
                    && $threads->pluck('id')->contains($byTitle->id)
                    && $threads->pluck('id')->contains($byBody->id)
                    && $threads->pluck('id')->contains($byReply->id);
            });
    }

    public function test_search_cannot_leak_unpublished_or_foreign_thread_via_reply_match(): void
    {
        $coach = User::factory()->coach()->create();
        $own = QaThread::factory()->create(['title' => '検索語']);
        $this->assignCoach($own->certification, $coach);
        $foreign = QaThread::factory()->create();
        $archived = QaThread::factory()->for(Certification::factory()->archived())->create();
        $this->assignCoach($archived->certification, $coach);
        foreach ([$foreign, $archived] as $thread) {
            QaReply::factory()->for($thread, 'thread')->create(['body' => '検索語']);
        }
        $this->actingAs($coach)->get(route('qa-board.index', ['keyword' => '検索語']))->assertOk()
            ->assertViewHas('threads', fn ($threads) => $threads->pluck('id')->all() === [$own->id]);
    }

    public function test_pagination_and_newest_thread_first_oldest_reply_first(): void
    {
        $cert = Certification::factory()->published()->create();
        $student = User::factory()->student()->create();
        $old = QaThread::factory()->for($cert)->for($student, 'user')->create(['created_at' => now()->subDays(2)]);
        QaThread::factory()->for($cert)->for($student, 'user')->count(20)->create(['created_at' => now()->subDay()]);
        $new = QaThread::factory()->for($cert)->for($student, 'user')->create(['created_at' => now()]);
        $late = QaReply::factory()->for($new, 'thread')->create(['created_at' => now()]);
        $early = QaReply::factory()->for($new, 'thread')->create(['created_at' => now()->subMinute()]);
        $this->actingAs($student)->get(route('qa-board.index', ['certification_id' => $cert->id]))->assertOk()
            ->assertViewHas('threads', fn ($threads) => $threads->total() === 22 && $threads->count() === 20 && $threads->first()->id === $new->id);
        $this->get(route('qa-board.index', ['certification_id' => $cert->id, 'page' => 2]))->assertOk()
            ->assertViewHas('threads', fn ($threads) => $threads->count() === 2 && $threads->last()->id === $old->id);
        $this->get(route('qa-board.show', $new))->assertOk()
            ->assertViewHas('thread', fn ($thread) => $thread->replies->pluck('id')->all() === [$early->id, $late->id]);
    }

    public function test_coach_dashboard_summarizes_only_published_assigned_unanswered_threads(): void
    {
        $coach = User::factory()->coach()->create();
        $own = QaThread::factory()->create();
        $this->assignCoach($own->certification, $coach);
        $answered = QaThread::factory()->for($own->certification)->create();
        QaReply::factory()->for($answered, 'thread')->create();
        QaThread::factory()->for($own->certification)->resolved()->create();
        QaThread::factory()->create();
        $archived = QaThread::factory()->for(Certification::factory()->archived())->create();
        $this->assignCoach($archived->certification, $coach);

        $this->actingAs($coach)->get(route('dashboard.index'))->assertOk()
            ->assertViewHas('viewModel', fn ($viewModel) => $viewModel->unansweredQaCount === 1
                && $viewModel->recentQaThreads?->pluck('id')->all() === [$own->id]);
    }

    public function test_list_queries_do_not_grow_with_number_of_threads(): void
    {
        $student = User::factory()->student()->create();
        $cert = Certification::factory()->published()->create();
        QaThread::factory()->for($cert)->for($student, 'user')->count(2)->create();
        $this->actingAs($student);

        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $this->get(route('qa-board.index'))->assertOk();

                return count(DB::getQueryLog());
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
        };

        $baseline = $count();
        QaThread::factory()->for($cert)->for($student, 'user')->count(10)->create();
        $this->assertLessThanOrEqual($baseline + 2, $count());
    }
}
