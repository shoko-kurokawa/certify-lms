<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Plan;

use App\Enums\PlanStatus;
use App\Models\Plan;
use App\Models\User;
use App\Models\UserPlanLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlanControllerTest extends TestCase
{
    use RefreshDatabase;

    private function validInput(array $overrides = []): array
    {
        return array_replace([
            'name' => '確認用プラン',
            'description' => '確認用説明',
            'duration_days' => 180,
            'default_meeting_quota' => 12,
            'sort_order' => 10,
        ], $overrides);
    }

    public function test_admin_can_view_list_create_show_and_edit_pages(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->draft()->create();
        $this->actingAs($admin)->get(route('admin.plans.index'))->assertOk()
            ->assertViewIs('plan.management.index')->assertSee($plan->name);
        $this->get(route('admin.plans.create'))->assertOk();
        $this->get(route('admin.plans.show', $plan))->assertOk()->assertSee($plan->name);
        $this->get(route('admin.plans.edit', $plan))->assertOk();
    }

    public function test_search_status_order_and_pagination(): void
    {
        $admin = User::factory()->admin()->create();
        $first = Plan::factory()->published()->create(['name' => '検索用プランA', 'sort_order' => 1]);
        $last = Plan::factory()->published()->create(['name' => '検索用プランB', 'sort_order' => 3]);
        Plan::factory()->published()->count(19)->create(['name' => '検索用プランC', 'sort_order' => 2]);
        Plan::factory()->draft()->create(['name' => '検索用プランD']);
        Plan::factory()->published()->create(['name' => '対象外']);
        $filter = ['keyword' => '検索用', 'status' => 'published'];
        $this->actingAs($admin)->get(route('admin.plans.index', $filter))
            ->assertOk()->assertViewHas('plans', fn ($plans) => $plans->total() === 21
                && $plans->count() === 20 && $plans->first()->id === $first->id);
        $this->get(route('admin.plans.index', $filter + ['page' => 2]))
            ->assertOk()->assertViewHas('plans', fn ($plans) => $plans->count() === 1 && $plans->first()->id === $last->id);
    }

    public function test_store_forces_draft_sets_audit_ids_and_accepts_zero_quota(): void
    {
        $admin = User::factory()->admin()->create();
        $other = User::factory()->admin()->create();
        $response = $this->actingAs($admin)->post(route('admin.plans.store'), [
            'name' => '面談なしプラン',
            'duration_days' => 1,
            'default_meeting_quota' => 0,
            'status' => 'published',
            'created_by_user_id' => $other->id,
            'updated_by_user_id' => $other->id,
        ]);
        $plan = Plan::sole();
        $response->assertRedirect(route('admin.plans.show', $plan))->assertSessionHas('success');
        $this->assertSame(PlanStatus::Draft, $plan->status);
        $this->assertSame(0, $plan->default_meeting_quota);
        $this->assertSame(1, $plan->duration_days);
        $this->assertSame(0, $plan->sort_order);
        $this->assertNull($plan->description);
        $this->assertSame($admin->id, $plan->created_by_user_id);
        $this->assertSame($admin->id, $plan->updated_by_user_id);
    }

    public function test_updates_basic_info_in_all_states_without_changing_status_or_creator(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        foreach (PlanStatus::cases() as $status) {
            $plan = Plan::factory()->create(['status' => $status->value]);
            $creator = $plan->created_by_user_id;
            $this->put(route('admin.plans.update', $plan), $this->validInput([
                'duration_days' => 365, 'default_meeting_quota' => 0, 'status' => 'draft', 'created_by_user_id' => $admin->id,
            ]))->assertRedirect(route('admin.plans.show', $plan));

            $fresh = $plan->fresh();
            $this->assertSame($status, $fresh->status);
            $this->assertSame($creator, $fresh->created_by_user_id);
            $this->assertSame($admin->id, $fresh->updated_by_user_id);
            $this->assertSame('確認用プラン', $fresh->name);
            $this->assertSame(0, $fresh->default_meeting_quota);
            $this->assertSame(365, $fresh->duration_days);
        }
    }

    public function test_admin_can_transition_draft_to_published_to_archived_to_draft(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->draft()->create();
        $this->actingAs($admin);
        foreach ([
            'publish' => PlanStatus::Published,
            'archive' => PlanStatus::Archived,
            'unarchive' => PlanStatus::Draft,
        ] as $action => $expected) {
            $this->post(route('admin.plans.'.$action, $plan))
                ->assertRedirect(route('admin.plans.show', $plan))->assertSessionHas('success');
            $this->assertSame($expected, $plan->fresh()->status);
            $this->assertSame($admin->id, $plan->fresh()->updated_by_user_id);
        }
    }

    public function test_invalid_status_transitions_return_conflict_and_preserve_state(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        foreach ([
            'draft' => ['archive', 'unarchive'],
            'published' => ['publish', 'unarchive'],
            'archived' => ['publish', 'archive'],
        ] as $status => $actions) {
            $plan = Plan::factory()->create(['status' => $status]);
            foreach ($actions as $action) {
                $this->postJson(route('admin.plans.'.$action, $plan))->assertStatus(409);
                $this->assertSame($status, $plan->fresh()->status->value);
            }
        }
    }

    public function test_delete_only_allows_unreferenced_draft(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        foreach ([PlanStatus::Published, PlanStatus::Archived] as $status) {
            $plan = Plan::factory()->create(['status' => $status->value]);
            $this->deleteJson(route('admin.plans.destroy', $plan))->assertStatus(409);
            $this->from(route('admin.plans.show', $plan))
                ->delete(route('admin.plans.destroy', $plan))
                ->assertRedirect(route('admin.plans.show', $plan))
                ->assertSessionHas('error', '下書き状態のプランのみ削除できます。');
            $this->assertDatabaseHas('plans', ['id' => $plan->id]);
        }

        $draft = Plan::factory()->draft()->create();
        $this->delete(route('admin.plans.destroy', $draft))
            ->assertRedirect(route('admin.plans.index'))->assertSessionHas('success');
        $this->assertDatabaseMissing('plans', ['id' => $draft->id]);
    }

    public function test_draft_with_users_including_soft_deleted_or_invitations_cannot_be_deleted(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $draft = Plan::factory()->draft()->create();
        $student = User::factory()->student()->withPlan($draft)->create();
        $this->deleteJson(route('admin.plans.destroy', $draft))->assertStatus(409);
        $student->delete();
        $this->deleteJson(route('admin.plans.destroy', $draft))->assertStatus(409);
        $this->assertDatabaseHas('plans', ['id' => $draft->id]);

        $another = Plan::factory()->draft()->create();
        User::factory()->student()->invited()->withPlan($another)->create();
        $this->deleteJson(route('admin.plans.destroy', $another))->assertStatus(409);
        $this->assertDatabaseHas('plans', ['id' => $another->id]);
    }

    public function test_draft_with_history_but_no_current_users_cannot_be_deleted(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $draft = Plan::factory()->draft()->create();
        $log = UserPlanLog::factory()->for($draft, 'plan')->create();
        $this->assertFalse($draft->users()->exists());

        $this->deleteJson(route('admin.plans.destroy', $draft))->assertStatus(409);
        $this->assertDatabaseHas('plans', ['id' => $draft->id]);
        $this->assertDatabaseHas('user_plan_logs', ['id' => $log->id]);
    }

    public function test_index_and_detail_count_linked_students_regardless_of_status(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->published()->create();
        $active = User::factory()->student()->inProgress()->withPlan($plan)->create();
        $invited = User::factory()->student()->invited()->withPlan($plan)->create();
        $graduated = User::factory()->student()->graduated()->withPlan($plan)->create();
        $withdrawn = User::factory()->student()->withdrawn()->withPlan($plan)->create();
        $withdrawn->delete();
        User::factory()->student()->create();

        $this->actingAs($admin)->get(route('admin.plans.index'))->assertOk()
            ->assertViewHas('plans', fn ($plans) => (int) $plans->getCollection()->firstWhere('id', $plan->id)->users_count === 3);
        $this->get(route('admin.plans.show', $plan))->assertOk()
            ->assertViewHas('plan', fn ($loaded) => $loaded->users->count() === 3
                && $loaded->users->contains('id', $active->id)
                && $loaded->users->contains('id', $invited->id)
                && $loaded->users->contains('id', $graduated->id)
                && ! $loaded->users->contains('id', $withdrawn->id));
    }

    public function test_update_and_archive_preserve_existing_user_contract_and_logs(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::factory()->published()->create(['duration_days' => 90, 'default_meeting_quota' => 5]);
        $student = User::factory()->student()->withPlan($plan)->create();
        $log = UserPlanLog::factory()->for($plan)->for($student, 'user')->create();
        $originalStudent = $student->only(['plan_id', 'plan_started_at', 'plan_expires_at', 'max_meetings']);
        $originalLog = $log->fresh()->getAttributes();

        $this->actingAs($admin)->put(route('admin.plans.update', $plan), $this->validInput([
            'duration_days' => 365,
            'default_meeting_quota' => 20,
        ]))->assertRedirect(route('admin.plans.show', $plan));
        $this->post(route('admin.plans.archive', $plan))->assertRedirect(route('admin.plans.show', $plan));
        $this->assertEquals($originalStudent, $student->fresh()->only(['plan_id', 'plan_started_at', 'plan_expires_at', 'max_meetings']));
        $this->assertSame($originalLog, $log->fresh()->getAttributes());

        // 招待・延長画面の既存の published scope により選択肢から外れる。
        $this->get(route('admin.users.index'))->assertOk()
            ->assertViewHas('inviteFormPlans', fn ($plans) => ! $plans->contains('id', $plan->id));
        $this->get(route('admin.users.show', $student))->assertOk()
            ->assertViewHas('plans', fn ($plans) => ! $plans->contains('id', $plan->id));
    }

    public function test_student_and_coach_cannot_access_any_management_routes(): void
    {
        $plan = Plan::factory()->draft()->create();
        foreach ([User::factory()->student()->create(), User::factory()->coach()->create()] as $user) {
            $this->actingAs($user);
            $this->get(route('admin.plans.index'))->assertForbidden();
            $this->get(route('admin.plans.create'))->assertForbidden();
            $this->postJson(route('admin.plans.store'), $this->validInput())->assertForbidden();
            $this->get(route('admin.plans.show', $plan))->assertForbidden();
            $this->get(route('admin.plans.edit', $plan))->assertForbidden();
            $this->putJson(route('admin.plans.update', $plan), $this->validInput())->assertForbidden();
            $this->deleteJson(route('admin.plans.destroy', $plan))->assertForbidden();
            foreach (['publish', 'archive', 'unarchive'] as $action) {
                $this->postJson(route('admin.plans.'.$action, $plan))->assertForbidden();
            }
        }
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('admin.plans.index'))->assertRedirect('/login');
    }

    public function test_invalid_values_are_rejected_on_create_and_update(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $this->postJson(route('admin.plans.store'), [])
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'duration_days', 'default_meeting_quota']);
        $invalid = $this->validInput([
            'name' => str_repeat('あ', 101),
            'description' => str_repeat('あ', 2001),
            'duration_days' => 3651,
            'default_meeting_quota' => 1001,
            'sort_order' => -1,
        ]);
        $fields = array_keys($invalid);
        $this->postJson(route('admin.plans.store'), $invalid)
            ->assertUnprocessable()->assertJsonValidationErrors($fields);
        $plan = Plan::factory()->create();
        $this->putJson(route('admin.plans.update', $plan), $invalid)
            ->assertUnprocessable()->assertJsonValidationErrors($fields);
        $this->postJson(route('admin.plans.store'), $this->validInput(['duration_days' => 0, 'default_meeting_quota' => -1, 'sort_order' => 65536]))
            ->assertUnprocessable()->assertJsonValidationErrors(['duration_days', 'default_meeting_quota', 'sort_order']);
        $this->postJson(route('admin.plans.store'), $this->validInput(['duration_days' => 1.5, 'default_meeting_quota' => 1.5]))
            ->assertUnprocessable()->assertJsonValidationErrors(['duration_days', 'default_meeting_quota']);
    }
}
