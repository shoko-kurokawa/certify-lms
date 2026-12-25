<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingPack;

use App\Enums\MeetingPackStatus;
use App\Models\MeetingPack;
use App\Models\User;
use App\Policies\MeetingPackPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MeetingPackControllerTest extends TestCase
{
    use RefreshDatabase;

    private function validInput(array $overrides = []): array
    {
        return array_replace([
            'name' => '確認用5回パック',
            'description' => '確認用説明',
            'meeting_count' => 5,
            'price' => 12000,
            'stripe_price_id' => 'price_example',
            'sort_order' => 10,
        ], $overrides);
    }

    public function test_admin_can_view_list_create_show_and_edit_pages(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = MeetingPack::factory()->draft()->create();
        $this->actingAs($admin)->get(route('admin.meeting-packs.index'))->assertOk()
            ->assertViewIs('meeting-pack.management.index')->assertSee($plan->name);
        $this->get(route('admin.meeting-packs.create'))->assertOk();
        $this->get(route('admin.meeting-packs.show', $plan))->assertOk()->assertSee($plan->name);
        $this->get(route('admin.meeting-packs.edit', $plan))->assertOk();
    }

    public function test_search_status_order_and_pagination(): void
    {
        $admin = User::factory()->admin()->create();
        $first = MeetingPack::factory()->published()->create(['name' => '検索用パックA', 'sort_order' => 1]);
        $last = MeetingPack::factory()->published()->create(['name' => '検索用パックB', 'sort_order' => 3]);
        MeetingPack::factory()->published()->count(19)->create(['name' => '検索用パックC', 'sort_order' => 2]);
        MeetingPack::factory()->draft()->create(['name' => '検索用パックD']);
        MeetingPack::factory()->published()->create(['name' => '対象外']);
        $filter = ['keyword' => '検索用', 'status' => 'published'];
        $this->actingAs($admin)->get(route('admin.meeting-packs.index', $filter))
            ->assertOk()->assertViewHas('plans', fn ($plans) => $plans->total() === 21
                && $plans->count() === 20 && $plans->first()->id === $first->id);
        $this->get(route('admin.meeting-packs.index', $filter + ['page' => 2]))
            ->assertOk()->assertViewHas('plans', fn ($plans) => $plans->count() === 1 && $plans->first()->id === $last->id);
    }

    public function test_store_forces_draft_and_sets_audit_ids_with_zero_price_and_optional_fields(): void
    {
        $admin = User::factory()->admin()->create();
        $other = User::factory()->admin()->create();
        $response = $this->actingAs($admin)->post(route('admin.meeting-packs.store'), [
            'name' => '無料パック',
            'meeting_count' => 1,
            'price' => 0,
            'status' => 'published',
            'created_by_user_id' => $other->id,
            'updated_by_user_id' => $other->id,
        ]);
        $plan = MeetingPack::sole();
        $response->assertRedirect(route('admin.meeting-packs.show', $plan))->assertSessionHas('success');
        $this->assertSame(MeetingPackStatus::Draft, $plan->status);
        $this->assertSame(0, $plan->price);
        $this->assertSame(0, $plan->sort_order);
        $this->assertNull($plan->stripe_price_id);
        $this->assertSame($admin->id, $plan->created_by_user_id);
        $this->assertSame($admin->id, $plan->updated_by_user_id);
    }

    public function test_updates_basic_info_in_all_states_without_changing_status_or_creator(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        foreach (MeetingPackStatus::cases() as $status) {
            $plan = MeetingPack::factory()->create(['status' => $status->value]);
            $creator = $plan->created_by_user_id;
            $this->patch(route('admin.meeting-packs.update', $plan), $this->validInput([
                'price' => 0, 'status' => 'draft', 'created_by_user_id' => $admin->id,
            ]))->assertRedirect(route('admin.meeting-packs.show', $plan));

            $fresh = $plan->fresh();
            $this->assertSame($status, $fresh->status);
            $this->assertSame($creator, $fresh->created_by_user_id);
            $this->assertSame($admin->id, $fresh->updated_by_user_id);
            $this->assertSame('確認用5回パック', $fresh->name);
            $this->assertSame(0, $fresh->price);
            $this->assertSame('price_example', $fresh->stripe_price_id);
        }
    }

    public function test_admin_can_transition_draft_to_published_to_archived_to_draft(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = MeetingPack::factory()->draft()->create();
        $this->actingAs($admin);
        foreach ([
            'publish' => MeetingPackStatus::Published,
            'archive' => MeetingPackStatus::Archived,
            'unarchive' => MeetingPackStatus::Draft,
        ] as $action => $expected) {
            $this->post(route('admin.meeting-packs.'.$action, $plan))
                ->assertRedirect(route('admin.meeting-packs.show', $plan))->assertSessionHas('success');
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
            $plan = MeetingPack::factory()->create(['status' => $status]);
            foreach ($actions as $action) {
                $this->postJson(route('admin.meeting-packs.'.$action, $plan))->assertStatus(409);
                $this->assertSame($status, $plan->fresh()->status->value);
            }
        }
    }

    public function test_delete_allows_draft_and_archived_but_blocks_published(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $published = MeetingPack::factory()->published()->create();
        $this->deleteJson(route('admin.meeting-packs.destroy', $published))->assertStatus(409);
        $this->from(route('admin.meeting-packs.show', $published))
            ->delete(route('admin.meeting-packs.destroy', $published))
            ->assertRedirect(route('admin.meeting-packs.show', $published))
            ->assertSessionHas('error', '公開中の面談パックは削除できません。');
        $this->assertDatabaseHas('meeting_packs', ['id' => $published->id]);

        foreach ([MeetingPackStatus::Draft, MeetingPackStatus::Archived] as $status) {
            $plan = MeetingPack::factory()->create(['status' => $status->value]);
            $this->delete(route('admin.meeting-packs.destroy', $plan))
                ->assertRedirect(route('admin.meeting-packs.index'))->assertSessionHas('success');
            $this->assertDatabaseMissing('meeting_packs', ['id' => $plan->id]);
        }
    }

    public function test_policy_blocks_deletion_if_purchase_history_exists(): void
    {
        // Payment 未実装のため、購入履歴が存在するケースをスタブで検証する。
        $plan = new class extends MeetingPack
        {
            public function hasPurchaseHistory(): bool
            {
                return true;
            }
        };
        $admin = User::factory()->admin()->create();

        foreach ([MeetingPackStatus::Draft, MeetingPackStatus::Archived] as $status) {
            $plan->status = $status;
            $decision = (new MeetingPackPolicy)->delete($admin, $plan);
            $this->assertTrue($decision->denied());
            $this->assertSame(409, $decision->status());
        }
    }

    public function test_student_and_coach_cannot_access_any_management_routes(): void
    {
        $plan = MeetingPack::factory()->draft()->create();
        foreach ([User::factory()->student()->create(), User::factory()->coach()->create()] as $user) {
            $this->actingAs($user);
            $this->get(route('admin.meeting-packs.index'))->assertForbidden();
            $this->get(route('admin.meeting-packs.create'))->assertForbidden();
            $this->postJson(route('admin.meeting-packs.store'), $this->validInput())->assertForbidden();
            $this->get(route('admin.meeting-packs.show', $plan))->assertForbidden();
            $this->get(route('admin.meeting-packs.edit', $plan))->assertForbidden();
            $this->patchJson(route('admin.meeting-packs.update', $plan), $this->validInput())->assertForbidden();
            $this->deleteJson(route('admin.meeting-packs.destroy', $plan))->assertForbidden();
            foreach (['publish', 'archive', 'unarchive'] as $action) {
                $this->postJson(route('admin.meeting-packs.'.$action, $plan))->assertForbidden();
            }
        }
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('admin.meeting-packs.index'))->assertRedirect('/login');
    }

    public function test_invalid_values_are_rejected_on_create_and_update(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $this->postJson(route('admin.meeting-packs.store'), [])
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'meeting_count', 'price']);
        $invalid = $this->validInput([
            'name' => str_repeat('あ', 101),
            'description' => str_repeat('あ', 2001),
            'meeting_count' => 101,
            'price' => 1000001,
            'stripe_price_id' => str_repeat('a', 256),
            'sort_order' => -1,
        ]);
        $fields = array_keys($invalid);
        $this->postJson(route('admin.meeting-packs.store'), $invalid)
            ->assertUnprocessable()->assertJsonValidationErrors($fields);
        $plan = MeetingPack::factory()->create();
        $this->patchJson(route('admin.meeting-packs.update', $plan), $invalid)
            ->assertUnprocessable()->assertJsonValidationErrors($fields);
        $this->postJson(route('admin.meeting-packs.store'), $this->validInput(['meeting_count' => 0, 'price' => -1, 'sort_order' => 65536]))
            ->assertUnprocessable()->assertJsonValidationErrors(['meeting_count', 'price', 'sort_order']);
        $this->postJson(route('admin.meeting-packs.store'), $this->validInput(['meeting_count' => 1.5, 'price' => 1.5]))
            ->assertUnprocessable()->assertJsonValidationErrors(['meeting_count', 'price']);
    }
}
