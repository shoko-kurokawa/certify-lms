<?php

declare(strict_types=1);

namespace Tests\Feature\Http\EnrollmentNote;

use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\EnrollmentNote;
use App\Models\User;
use Database\Seeders\EnrollmentNoteSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class EnrollmentNoteControllerTest extends TestCase
{
    use RefreshDatabase;

    private function assignCoach(Certification $certification, User $coach, User $admin): void
    {
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
    }

    public function test_assigned_coach_can_create_note_and_author_and_parent_are_server_controlled(): void
    {
        $enrollment = Enrollment::factory()->create();
        $coach = User::factory()->coach()->create();
        $admin = User::factory()->admin()->create();
        $other = Enrollment::factory()->create();
        $this->assignCoach($enrollment->certification, $coach, $admin);

        $this->actingAs($coach)->post(route('enrollments.notes.store', $enrollment), [
            'body' => "次回面談で確認する。\n学習内容を振り返る。",
            'author_user_id' => $admin->id,
            'enrollment_id' => $other->id,
        ])->assertRedirect(route('enrollments.show', $enrollment))->assertSessionHas('success');

        $note = $enrollment->notes()->sole();
        $this->assertSame($coach->id, $note->author_user_id);
        $this->assertSame($enrollment->id, $note->enrollment_id);
        $this->assertSame("次回面談で確認する。\n学習内容を振り返る。", $note->body);
        $this->assertDatabaseCount('enrollment_notes', 1);
    }

    public function test_admin_can_create_note_for_any_enrollment(): void
    {
        $enrollment = Enrollment::factory()->create();
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->post(route('enrollments.notes.store', $enrollment), ['body' => '運営メモ'])
            ->assertRedirect(route('enrollments.show', $enrollment));

        $this->assertDatabaseHas('enrollment_notes', [
            'enrollment_id' => $enrollment->id, 'author_user_id' => $admin->id, 'body' => '運営メモ',
        ]);
    }

    public function test_assigned_coach_can_read_all_notes_newest_first_but_only_sees_own_edit_and_delete_controls(): void
    {
        $enrollment = Enrollment::factory()->create();
        $coach = User::factory()->coach()->create();
        $second = User::factory()->coach()->create();
        $admin = User::factory()->admin()->create();
        $this->assignCoach($enrollment->certification, $coach, $admin);
        $this->assignCoach($enrollment->certification, $second, $admin);
        $old = EnrollmentNote::factory()->for($enrollment)->for($coach, 'author')->create([
            'body' => '過去の自分のメモ', 'created_at' => now()->subDays(3),
        ]);
        $middle = EnrollmentNote::factory()->for($enrollment)->for($second, 'author')->create([
            'body' => '他コーチのメモ', 'created_at' => now()->subDays(2),
        ]);
        $latest = EnrollmentNote::factory()->for($enrollment)->for($admin, 'author')->create([
            'body' => '管理者のメモ', 'created_at' => now()->subDay(),
        ]);
        $other = EnrollmentNote::factory()->create(['body' => '別の受講登録の秘密メモ']);

        $this->actingAs($coach)->get(route('enrollments.show', $enrollment))->assertOk()
            ->assertViewHas('enrollment', fn ($model) => $model->relationLoaded('notes')
                && $model->notes->pluck('id')->all() === [$latest->id, $middle->id, $old->id])
            ->assertSeeInOrder([$latest->body, $middle->body, $old->body])
            ->assertSee(route('enrollments.notes.store', $enrollment))
            ->assertSee(route('enrollment-notes.edit', $old))
            ->assertSee(route('enrollment-notes.destroy', $old))
            ->assertDontSee(route('enrollment-notes.edit', $middle))
            ->assertDontSee(route('enrollment-notes.destroy', $middle))
            ->assertDontSee(route('enrollment-notes.edit', $latest))
            ->assertDontSee(route('enrollment-notes.destroy', $latest))
            ->assertDontSee($other->body);
    }

    public function test_coach_can_edit_and_physically_delete_own_note(): void
    {
        $note = EnrollmentNote::factory()->create();
        $coach = $note->author;
        $this->assignCoach($note->enrollment->certification, $coach, User::factory()->admin()->create());

        $this->actingAs($coach)->get(route('enrollment-notes.edit', $note))->assertOk()
            ->assertViewIs('enrollment-note.edit');
        $this->patch(route('enrollment-notes.update', $note), ['body' => '編集後の自分のメモ'])
            ->assertRedirect(route('enrollments.show', $note->enrollment_id))->assertSessionHas('success');
        $this->assertSame('編集後の自分のメモ', $note->fresh()->body);
        $this->assertSame($coach->id, $note->fresh()->author_user_id);
        $this->delete(route('enrollment-notes.destroy', $note))->assertRedirect(route('enrollments.show', $note->enrollment_id));
        $this->assertDatabaseMissing('enrollment_notes', ['id' => $note->id]);
    }

    public function test_assigned_coach_cannot_edit_or_delete_other_authors_note(): void
    {
        $note = EnrollmentNote::factory()->create();
        $coach = User::factory()->coach()->create();
        $admin = User::factory()->admin()->create();
        $this->assignCoach($note->enrollment->certification, $coach, $admin);
        $this->assignCoach($note->enrollment->certification, $note->author, $admin);

        $this->actingAs($coach)->get(route('enrollments.show', $note->enrollment))->assertOk()
            ->assertSee($note->body);
        $this->assertNoteMutationForbidden($note);
        $this->assertSame($note->body, $note->fresh()->body);
    }

    public function test_admin_can_edit_and_delete_any_note_without_changing_original_author_or_parent(): void
    {
        $note = EnrollmentNote::factory()->create();
        $admin = User::factory()->admin()->create();
        $otherEnrollment = Enrollment::factory()->create();
        $this->actingAs($admin)->get(route('enrollments.show', $note->enrollment))->assertOk()
            ->assertSee($note->body)->assertSee(route('enrollment-notes.edit', $note))
            ->assertSee(route('enrollment-notes.destroy', $note));

        $this->get(route('enrollment-notes.edit', $note))->assertOk();
        $this->patch(route('enrollment-notes.update', $note), [
            'body' => '管理者による修正', 'author_user_id' => $admin->id, 'enrollment_id' => $otherEnrollment->id,
        ])->assertRedirect(route('enrollments.show', $note->enrollment_id));
        $this->assertDatabaseHas('enrollment_notes', [
            'id' => $note->id,
            'author_user_id' => $note->author_user_id,
            'enrollment_id' => $note->enrollment_id,
            'body' => '管理者による修正',
        ]);

        $this->delete(route('enrollment-notes.destroy', $note))->assertRedirect();
        $this->assertDatabaseMissing('enrollment_notes', ['id' => $note->id]);
    }

    public function test_unassigned_and_former_coach_cannot_access_even_own_previous_notes(): void
    {
        $note = EnrollmentNote::factory()->create();
        $coach = $note->author;
        $other = User::factory()->coach()->create();
        $admin = User::factory()->admin()->create();
        $this->assignCoach($note->enrollment->certification, $coach, $admin);

        $this->actingAs($coach)->get(route('enrollments.show', $note->enrollment))->assertOk()->assertSee($note->body);
        DB::table('certification_coach_assignments')
            ->where('certification_id', $note->enrollment->certification_id)
            ->where('user_id', $coach->id)->update(['unassigned_at' => now()]);

        foreach ([$coach, $other] as $viewer) {
            $this->actingAs($viewer)->get(route('enrollments.show', $note->enrollment))->assertForbidden();
            $this->postJson(route('enrollments.notes.store', $note->enrollment), ['body' => '追加不可'])->assertForbidden();
            $this->assertNoteMutationForbidden($note);
        }
        $this->assertDatabaseCount('enrollment_notes', 1);
        $this->actingAs($admin)->get(route('enrollments.show', $note->enrollment))->assertOk()->assertSee($note->body);
    }

    public function test_student_cannot_see_or_load_notes_and_all_note_operations_are_forbidden(): void
    {
        $note = EnrollmentNote::factory()->create(['body' => '受講生に非公開の業務記録']);
        $owner = $note->enrollment->user;
        $other = User::factory()->student()->create();
        $this->actingAs($owner)->get(route('enrollments.show', $note->enrollment))->assertOk()
            ->assertViewHas('enrollment', fn ($model) => ! $model->relationLoaded('notes'))
            ->assertDontSee('コーチメモ')->assertDontSee($note->body)
            ->assertDontSee(route('enrollments.notes.store', $note->enrollment));

        foreach ([$owner, $other] as $viewer) {
            $this->actingAs($viewer)->postJson(route('enrollments.notes.store', $note->enrollment), ['body' => '追加不可'])->assertForbidden();
            $this->assertNoteMutationForbidden($note);
        }
        $this->get(route('enrollments.show', $note->enrollment))->assertForbidden();
        $this->assertSame('受講生に非公開の業務記録', $note->fresh()->body);
    }

    public function test_validation_rejects_missing_blank_and_overlong_body_on_create_and_update(): void
    {
        $note = EnrollmentNote::factory()->create();
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $store = route('enrollments.notes.store', $note->enrollment);
        $update = route('enrollment-notes.update', $note);

        foreach ([[], ['body' => '   '], ['body' => str_repeat('a', 2001)]] as $invalid) {
            $this->postJson($store, $invalid)->assertUnprocessable()->assertJsonValidationErrors('body');
            $this->patchJson($update, $invalid)->assertUnprocessable()->assertJsonValidationErrors('body');
        }
        $this->assertDatabaseCount('enrollment_notes', 1);
        $this->assertSame($note->body, $note->fresh()->body);
        $this->post($store, ['body' => str_repeat('a', 2000)])->assertRedirect(route('enrollments.show', $note->enrollment));
        $this->assertDatabaseCount('enrollment_notes', 2);
    }

    public function test_all_enrollment_statuses_allow_note_management_by_assigned_coach_and_admin(): void
    {
        $coach = User::factory()->coach()->create();
        $admin = User::factory()->admin()->create();

        foreach ([
            Enrollment::factory()->learning()->create(),
            Enrollment::factory()->passed()->create(),
            Enrollment::factory()->failed()->create(),
        ] as $enrollment) {
            $this->assignCoach($enrollment->certification, $coach, $admin);
            foreach ([$coach, $admin] as $staff) {
                $this->actingAs($staff)->post(route('enrollments.notes.store', $enrollment), ['body' => '状態に関係なくメモ'])
                    ->assertRedirect(route('enrollments.show', $enrollment));
                $note = $enrollment->notes()->sole();
                $this->get(route('enrollments.show', $enrollment))->assertOk()->assertSee($note->body);
                $this->get(route('enrollment-notes.edit', $note))->assertOk();
                $this->patch(route('enrollment-notes.update', $note), ['body' => '編集後'])->assertRedirect();
                $this->delete(route('enrollment-notes.destroy', $note))->assertRedirect();
                $this->assertDatabaseMissing('enrollment_notes', ['id' => $note->id]);
            }
        }
    }

    public function test_soft_deleted_enrollment_hides_notes_and_prevents_management_but_keeps_internal_records(): void
    {
        $note = EnrollmentNote::factory()->create(['body' => '解除済み受講登録の業務記録']);
        $enrollment = $note->enrollment;
        $coach = $note->author;
        $admin = User::factory()->admin()->create();
        $this->assignCoach($enrollment->certification, $coach, $admin);

        $enrollment->delete();
        $this->assertSoftDeleted('enrollments', ['id' => $enrollment->id]);
        $this->assertDatabaseHas('enrollment_notes', ['id' => $note->id]);

        $this->actingAs($admin)->get(route('enrollments.show', $enrollment))->assertOk()
            ->assertViewHas('enrollment', fn ($model) => ! $model->relationLoaded('notes'))
            ->assertDontSee($note->body)->assertDontSee('コーチメモ');

        foreach ([$admin, $coach] as $staff) {
            $this->actingAs($staff)->postJson(route('enrollments.notes.store', $enrollment), ['body' => '追加不可'])->assertNotFound();
            $this->assertNoteMutationForbidden($note);
        }
        $this->assertDatabaseHas('enrollment_notes', ['id' => $note->id]);
    }

    public function test_hard_deleted_parent_removes_its_notes_and_soft_deleted_author_remains_attributed(): void
    {
        $note = EnrollmentNote::factory()->create();
        $author = $note->author;
        $admin = User::factory()->admin()->create();
        $author->delete();
        $this->assertSame($author->id, $note->fresh()->author->id);

        $this->actingAs($admin)->get(route('enrollments.show', $note->enrollment))
            ->assertOk()->assertSee($note->body)->assertSee($author->name);
        $note->enrollment->forceDelete();
        $this->assertDatabaseMissing('enrollment_notes', ['id' => $note->id]);
    }

    public function test_guest_cannot_access_note_routes(): void
    {
        $note = EnrollmentNote::factory()->create();
        $this->get(route('enrollment-notes.edit', $note))->assertRedirect(route('login'));
        $this->post(route('enrollments.notes.store', $note->enrollment), ['body' => '未ログイン'])->assertRedirect(route('login'));
        $this->patch(route('enrollment-notes.update', $note), ['body' => '未ログイン'])->assertRedirect(route('login'));
        $this->delete(route('enrollment-notes.destroy', $note))->assertRedirect(route('login'));
    }

    public function test_seeder_provides_multiple_authors_and_enrollments_without_duplicate_rows(): void
    {
        $fixed = User::factory()->student()->create(['email' => 'student@certify-lms.test']);
        // 固定ユーザーの受講登録に複数担当、別受講生には別の担当資格を用意する。
        $enrollment = Enrollment::factory()->for($fixed)->create();
        $demo = Enrollment::factory()->create();
        $admin = User::factory()->admin()->create(['email' => 'admin@certify-lms.test']);
        $coach1 = User::factory()->coach()->create();
        $coach2 = User::factory()->coach()->create();
        $this->assignCoach($enrollment->certification, $coach1, $admin);
        $this->assignCoach($enrollment->certification, $coach2, $admin);
        $this->assignCoach($demo->certification, $coach2, $admin);

        $this->seed(EnrollmentNoteSeeder::class);
        $this->seed(EnrollmentNoteSeeder::class);

        $this->assertEqualsCanonicalizing([$admin->id, $coach1->id, $coach2->id], $enrollment->notes()->pluck('author_user_id')->all());
        $this->assertEqualsCanonicalizing([$admin->id, $coach2->id], $demo->notes()->pluck('author_user_id')->all());
        $this->assertDatabaseCount('enrollment_notes', 5);
    }

    private function assertNoteMutationForbidden(EnrollmentNote $note): void
    {
        $this->get(route('enrollment-notes.edit', $note))->assertForbidden();
        $this->patchJson(route('enrollment-notes.update', $note), ['body' => '不正な編集'])->assertForbidden();
        $this->deleteJson(route('enrollment-notes.destroy', $note))->assertForbidden();
    }
}
