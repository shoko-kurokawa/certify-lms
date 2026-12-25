<?php

declare(strict_types=1);

namespace Tests\Feature\Http\EnrollmentGoal;

use App\Enums\UserStatus;
use App\Models\Enrollment;
use App\Models\EnrollmentGoal;
use App\Models\User;
use Database\Seeders\EnrollmentGoalSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class EnrollmentGoalControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_create_goal_with_title_only_and_past_due_date(): void
    {
        $student = User::factory()->student()->create();
        $enrollment = Enrollment::factory()->for($student)->create();

        $this->actingAs($student)->post(route('enrollments.goals.store', $enrollment), ['title' => '基礎学習'])
            ->assertRedirect(route('enrollments.show', $enrollment))->assertSessionHas('success');
        $goal = $enrollment->goals()->sole();
        $this->assertNull($goal->description);
        $this->assertNull($goal->target_date);
        $this->assertNull($goal->achieved_at);

        $past = now()->subDays(3)->toDateString();
        $this->post(route('enrollments.goals.store', $enrollment), [
            'title' => '過去の目標',
            'description' => '振り返り',
            'target_date' => $past,
            'achieved_at' => now()->toDateTimeString(),
            'enrollment_id' => Enrollment::factory()->create()->id,
        ])->assertRedirect(route('enrollments.show', $enrollment));

        $this->assertDatabaseHas('enrollment_goals', [
            'enrollment_id' => $enrollment->id,
            'title' => '過去の目標',
            'description' => '振り返り',
            'target_date' => $past,
            'achieved_at' => null,
        ]);
    }

    public function test_owner_can_edit_achieved_goal_without_changing_achievement_or_parent(): void
    {
        $goal = EnrollmentGoal::factory()->achieved()->create();
        $enrollment = $goal->enrollment;
        $student = $enrollment->user;
        $achievedAt = $goal->fresh()->achieved_at;

        $this->actingAs($student)->get(route('enrollment-goals.edit', $goal))->assertOk()
            ->assertViewIs('enrollment-goal.edit');
        $this->patch(route('enrollment-goals.update', $goal), [
            'title' => '編集後の目標',
            'description' => '編集した詳細',
            'target_date' => now()->addDays(2)->toDateString(),
            'achieved_at' => null,
            'enrollment_id' => Enrollment::factory()->create()->id,
        ])->assertRedirect(route('enrollments.show', $enrollment))->assertSessionHas('success');

        $updated = $goal->fresh();
        $this->assertSame('編集後の目標', $updated->title);
        $this->assertSame('編集した詳細', $updated->description);
        $this->assertSame($enrollment->id, $updated->enrollment_id);
        $this->assertEquals($achievedAt, $updated->achieved_at);
    }

    public function test_owner_can_mark_unmark_and_mark_again_without_overwriting_first_achievement(): void
    {
        $goal = EnrollmentGoal::factory()->create();
        $student = $goal->enrollment->user;
        $url = route('enrollment-goals.markAchieved', $goal);

        $this->actingAs($student)->post($url)->assertRedirect(route('enrollments.show', $goal->enrollment));
        $achievedAt = $goal->fresh()->achieved_at;
        $this->assertNotNull($achievedAt);

        $this->travel(1)->minutes();
        $this->post($url)->assertRedirect();
        $this->assertEquals($achievedAt, $goal->fresh()->achieved_at);

        $this->delete(route('enrollment-goals.unmarkAchieved', $goal))->assertRedirect();
        $this->assertNull($goal->fresh()->achieved_at);
        $this->delete(route('enrollment-goals.unmarkAchieved', $goal))->assertRedirect();
        $this->post($url)->assertRedirect();
        $this->assertTrue($goal->fresh()->achieved_at->greaterThan($achievedAt));
        $this->travelBack();
    }

    public function test_owner_can_physically_delete_achieved_goal(): void
    {
        $goal = EnrollmentGoal::factory()->achieved()->create();

        $this->actingAs($goal->enrollment->user)->delete(route('enrollment-goals.destroy', $goal))
            ->assertRedirect(route('enrollments.show', $goal->enrollment))->assertSessionHas('success');
        $this->assertDatabaseMissing('enrollment_goals', ['id' => $goal->id]);
    }

    public function test_validation_rejects_blank_long_and_invalid_values_on_create_and_update(): void
    {
        $goal = EnrollmentGoal::factory()->create();
        $originalTitle = $goal->title;
        $this->actingAs($goal->enrollment->user);
        $store = route('enrollments.goals.store', $goal->enrollment);
        $update = route('enrollment-goals.update', $goal);

        $this->postJson($store, ['title' => ''])->assertUnprocessable()->assertJsonValidationErrors('title');
        $invalid = [
            'title' => str_repeat('a', 101),
            'description' => str_repeat('b', 1001),
            'target_date' => 'not-a-date',
        ];
        $this->postJson($store, $invalid)->assertUnprocessable()
            ->assertJsonValidationErrors(['title', 'description', 'target_date']);
        $this->patchJson($update, $invalid)->assertUnprocessable()
            ->assertJsonValidationErrors(['title', 'description', 'target_date']);
        $this->assertSame($originalTitle, $goal->fresh()->title);
        $this->assertDatabaseCount('enrollment_goals', 1);
    }

    public function test_owner_sees_only_goals_for_that_enrollment_in_required_order(): void
    {
        $student = User::factory()->student()->create();
        $enrollment = Enrollment::factory()->for($student)->create();
        $otherEnrollment = Enrollment::factory()->for($student)->create();

        $early = now()->addDay()->toDateString();
        $later = now()->addDays(5)->toDateString();
        $older = EnrollmentGoal::factory()->for($enrollment)->create([
            'title' => '同一期日・古い目標', 'target_date' => $early, 'created_at' => now()->subDays(2),
        ]);
        $newer = EnrollmentGoal::factory()->for($enrollment)->create([
            'title' => '同一期日・新しい目標', 'target_date' => $early, 'created_at' => now()->subDay(),
        ]);
        $late = EnrollmentGoal::factory()->for($enrollment)->create(['title' => '後の期日', 'target_date' => $later]);
        $undated = EnrollmentGoal::factory()->for($enrollment)->create(['title' => '期日なし未達成']);
        $achievedLate = EnrollmentGoal::factory()->for($enrollment)->achieved()->create([
            'title' => '後の期日達成済', 'target_date' => $later,
        ]);
        $achievedEarly = EnrollmentGoal::factory()->for($enrollment)->achieved()->create([
            'title' => '早い期日達成済', 'target_date' => $early, 'achieved_at' => now()->subDay(),
        ]);
        $achievedUndated = EnrollmentGoal::factory()->for($enrollment)->achieved()->create(['title' => '期日なし達成済']);
        $other = EnrollmentGoal::factory()->for($otherEnrollment)->create(['title' => '別資格の目標']);

        $expected = [$newer, $older, $late, $undated, $achievedEarly, $achievedLate, $achievedUndated];
        $this->actingAs($student)->get(route('enrollments.show', $enrollment))->assertOk()
            ->assertViewHas('enrollment', fn ($model) => $model->relationLoaded('goals') && $model->goals->pluck('id')->all() === array_map(fn ($goal) => $goal->id, $expected))
            ->assertSee('目標を追加')
            ->assertSeeInOrder(array_map(fn ($goal) => $goal->title, $expected))
            ->assertDontSee($other->title);
    }

    public function test_staff_can_read_assigned_or_all_goals_but_never_modify(): void
    {
        $goal = EnrollmentGoal::factory()->create(['title' => '受講生の個人目標']);
        $enrollment = $goal->enrollment;
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->create();
        $enrollment->certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);

        foreach ([$admin, $coach] as $viewer) {
            $this->actingAs($viewer)->get(route('enrollments.show', $enrollment))
                ->assertOk()->assertSee($goal->title)->assertDontSee('目標を追加')
                ->assertDontSee(route('enrollment-goals.edit', $goal))
                ->assertDontSee(route('enrollment-goals.markAchieved', $goal));
            $this->assertAllMutationsForbidden($goal);
        }

        $this->assertDatabaseCount('enrollment_goals', 1);
        $this->assertSame('受講生の個人目標', $goal->fresh()->title);
        $this->assertNull($goal->fresh()->achieved_at);
    }

    public function test_unassigned_coach_and_other_student_cannot_view_or_modify_goal(): void
    {
        $goal = EnrollmentGoal::factory()->create();
        $otherStudent = User::factory()->student()->create();
        $unassignedCoach = User::factory()->coach()->create();

        foreach ([$otherStudent, $unassignedCoach] as $viewer) {
            $this->actingAs($viewer)->get(route('enrollments.show', $goal->enrollment))->assertForbidden();
            $this->assertAllMutationsForbidden($goal);
        }
        $this->assertDatabaseCount('enrollment_goals', 1);
    }

    public function test_owner_can_manage_goals_on_passed_and_failed_enrollments(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $passed = Enrollment::factory()->for($student)->passed()->create();
        $failed = Enrollment::factory()->for($student)->failed()->create();

        foreach ([$passed, $failed] as $enrollment) {
            $this->actingAs($student)->post(route('enrollments.goals.store', $enrollment), ['title' => '継続学習の目標'])
                ->assertRedirect(route('enrollments.show', $enrollment));
            $goal = $enrollment->goals()->sole();
            $this->get(route('enrollment-goals.edit', $goal))->assertOk();
            $this->patch(route('enrollment-goals.update', $goal), ['title' => '更新済み'])->assertRedirect();
            $this->post(route('enrollment-goals.markAchieved', $goal))->assertRedirect();
            $this->assertNotNull($goal->fresh()->achieved_at);
            $this->delete(route('enrollment-goals.unmarkAchieved', $goal))->assertRedirect();
            $this->assertNull($goal->fresh()->achieved_at);
            $this->delete(route('enrollment-goals.destroy', $goal))->assertRedirect();
            $this->assertDatabaseMissing('enrollment_goals', ['id' => $goal->id]);
        }
    }

    public function test_graduated_owner_can_read_but_not_operate_and_other_inactive_statuses_are_blocked(): void
    {
        $student = User::factory()->student()->create();
        $goal = EnrollmentGoal::factory()->for(Enrollment::factory()->for($student))->create();
        $student->update(['status' => UserStatus::Graduated->value]);

        $this->actingAs($student)->get(route('enrollments.show', $goal->enrollment))
            ->assertOk()->assertSee($goal->title)->assertDontSee('目標を追加')
            ->assertDontSee(route('enrollment-goals.edit', $goal));
        $this->assertAllMutationsForbidden($goal);

        foreach ([UserStatus::Invited, UserStatus::Withdrawn] as $status) {
            $student->update(['status' => $status->value]);
            $this->actingAs($student);
            $this->assertAllMutationsForbidden($goal);
        }
        $this->assertDatabaseCount('enrollment_goals', 1);
    }

    public function test_unenrollment_soft_deletes_parent_and_physically_deletes_goals(): void
    {
        $enrollment = Enrollment::factory()->learning()->create();
        $goal = EnrollmentGoal::factory()->for($enrollment)->create();
        $achieved = EnrollmentGoal::factory()->for($enrollment)->achieved()->create();
        $other = EnrollmentGoal::factory()->create();

        $this->actingAs($enrollment->user)->delete(route('enrollments.destroy', $enrollment))
            ->assertRedirect(route('enrollments.index'));
        $this->assertSoftDeleted('enrollments', ['id' => $enrollment->id]);
        $this->assertDatabaseMissing('enrollment_goals', ['id' => $goal->id]);
        $this->assertDatabaseMissing('enrollment_goals', ['id' => $achieved->id]);
        $this->assertDatabaseHas('enrollment_goals', ['id' => $other->id]);
        $this->postJson(route('enrollments.goals.store', $enrollment), ['title' => '削除済に追加'])->assertNotFound();
    }

    public function test_hard_deletion_of_parent_cascades_to_goals_in_database(): void
    {
        $goal = EnrollmentGoal::factory()->create();
        $goal->enrollment->forceDelete();

        $this->assertDatabaseMissing('enrollment_goals', ['id' => $goal->id]);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $goal = EnrollmentGoal::factory()->create();
        $this->get(route('enrollments.show', $goal->enrollment))->assertRedirect(route('login'));
        $this->get(route('enrollment-goals.edit', $goal))->assertRedirect(route('login'));
        $this->post(route('enrollments.goals.store', $goal->enrollment), ['title' => '未ログイン'])->assertRedirect(route('login'));
    }

    public function test_seeder_creates_mixed_examples_without_duplication(): void
    {
        $fixed = User::factory()->student()->create(['email' => 'student@certify-lms.test']);
        $enrollment = Enrollment::factory()->for($fixed)->create();
        $demo = Enrollment::factory()->for(User::factory()->student()->create())->create();

        $this->seed(EnrollmentGoalSeeder::class);
        $this->seed(EnrollmentGoalSeeder::class);

        $this->assertSame(3, $enrollment->goals()->count());
        $this->assertSame(1, $enrollment->goals()->whereNotNull('achieved_at')->count());
        $this->assertSame(2, $enrollment->goals()->whereNull('achieved_at')->count());
        $this->assertSame(1, $demo->goals()->count());
    }

    private function assertAllMutationsForbidden(EnrollmentGoal $goal): void
    {
        $this->postJson(route('enrollments.goals.store', $goal->enrollment), ['title' => '追加不可'])->assertForbidden();
        $this->get(route('enrollment-goals.edit', $goal))->assertForbidden();
        $this->patchJson(route('enrollment-goals.update', $goal), ['title' => '編集不可'])->assertForbidden();
        $this->deleteJson(route('enrollment-goals.destroy', $goal))->assertForbidden();
        $this->postJson(route('enrollment-goals.markAchieved', $goal))->assertForbidden();
        $this->deleteJson(route('enrollment-goals.unmarkAchieved', $goal))->assertForbidden();
    }
}
