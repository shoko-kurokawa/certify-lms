<?php

declare(strict_types=1);

namespace Tests\Feature\Http\SettingsProfile;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_roles_and_graduated_student_can_view_own_profile_and_password_tabs(): void
    {
        $users = [
            User::factory()->student()->create(),
            User::factory()->coach()->create(),
            User::factory()->admin()->create(),
            User::factory()->student()->graduated()->create(),
        ];

        foreach ($users as $user) {
            $response = $this->actingAs($user)->get(route('settings.profile.edit'));
            $response->assertOk()->assertViewIs('settings.profile')
                ->assertViewHas('user', fn ($person) => $person->id === $user->id)
                ->assertSee($user->email)->assertSee($user->role->label())
                ->assertSee($user->status->label())->assertSee('アイコン画像');

            if ($user->role === UserRole::Coach) {
                $response->assertSee('name="meeting_url"', false);
            } else {
                $response->assertDontSee('name="meeting_url"', false);
            }

            $this->get(route('settings.profile.edit', ['tab' => 'password']))
                ->assertOk()->assertSee('現在のパスワード')->assertSee('新しいパスワード');
            $this->get(route('settings.profile.edit', ['tab' => 'invalid']))
                ->assertOk()->assertSee('プロフィール情報');
        }
    }

    public function test_profile_update_only_changes_authenticated_users_allowed_fields(): void
    {
        $owner = User::factory()->student()->create(['bio' => '旧自己紹介']);
        $other = User::factory()->student()->create(['name' => '別の受講生']);
        $email = $owner->email;

        $this->actingAs($owner)->patch(route('settings.profile.update'), [
            'name' => '新しい氏名',
            'bio' => '新しい自己紹介',
            'email' => 'not-allowed@example.test',
            'user_id' => $other->id,
            'id' => $other->id,
            'role' => UserRole::Admin->value,
            'status' => UserStatus::Graduated->value,
            'avatar_url' => '/storage/not-allowed.png',
            'max_meetings' => 999,
        ])->assertRedirect(route('settings.profile.edit'))->assertSessionHas('success');

        $owner->refresh();
        $this->assertSame('新しい氏名', $owner->name);
        $this->assertSame('新しい自己紹介', $owner->bio);
        $this->assertSame($email, $owner->email);
        $this->assertSame(UserRole::Student, $owner->role);
        $this->assertSame(UserStatus::InProgress, $owner->status);
        $this->assertNull($owner->avatar_url);
        $this->assertSame('別の受講生', $other->fresh()->name);
        $this->assertNotEquals(999, $owner->max_meetings);
    }

    public function test_admin_coach_and_graduated_student_can_update_profile(): void
    {
        foreach ([
            User::factory()->admin()->create(),
            User::factory()->coach()->create(),
            User::factory()->student()->graduated()->create(),
        ] as $user) {
            $this->actingAs($user)->patch(route('settings.profile.update'), [
                'name' => 'プロフィール更新後', 'bio' => '',
            ])->assertRedirect(route('settings.profile.edit'));

            $this->assertSame('プロフィール更新後', $user->fresh()->name);
            $this->assertNull($user->fresh()->bio);
        }
    }

    public function test_coach_can_change_and_clear_optional_meeting_url_without_modifying_other_users(): void
    {
        $coach = User::factory()->coach()->create(['meeting_url' => 'https://meet.example.com/old']);
        $otherCoach = User::factory()->coach()->create(['meeting_url' => 'https://meet.example.com/other']);

        $this->actingAs($coach)->patch(route('settings.profile.update'), [
            'name' => $coach->name,
            'meeting_url' => 'https://meet.example.com/new',
            'user_id' => $otherCoach->id,
        ])->assertRedirect(route('settings.profile.edit'));
        $this->assertSame('https://meet.example.com/new', $coach->fresh()->meeting_url);

        $this->patch(route('settings.profile.update'), [
            'name' => $coach->name, 'meeting_url' => '',
        ])->assertRedirect(route('settings.profile.edit'));
        $this->assertNull($coach->fresh()->meeting_url);
        $this->assertSame('https://meet.example.com/other', $otherCoach->fresh()->meeting_url);
    }

    public function test_non_coach_cannot_set_meeting_url(): void
    {
        foreach ([User::factory()->student()->create(), User::factory()->admin()->create()] as $user) {
            $this->actingAs($user)->patchJson(route('settings.profile.update'), [
                'name' => $user->name, 'meeting_url' => 'https://meet.example.com/forged',
            ])->assertUnprocessable()->assertJsonValidationErrors('meeting_url');
            $this->assertNull($user->fresh()->meeting_url);
        }
    }

    public function test_profile_validation_rejects_invalid_values_without_saving(): void
    {
        $coach = User::factory()->coach()->create(['name' => '元の氏名', 'meeting_url' => null]);
        $this->actingAs($coach)->patchJson(route('settings.profile.update'), [
            'name' => '',
        ])->assertUnprocessable()->assertJsonValidationErrors('name');

        $this->patchJson(route('settings.profile.update'), [
            'name' => str_repeat('a', 51),
            'bio' => str_repeat('b', 1001),
            'meeting_url' => 'invalid',
        ])->assertUnprocessable()->assertJsonValidationErrors(['name', 'bio', 'meeting_url']);

        $this->patchJson(route('settings.profile.update'), [
            'name' => '妥当な氏名',
            'meeting_url' => 'https://example.com/'.str_repeat('a', 500),
        ])->assertUnprocessable()->assertJsonValidationErrors('meeting_url');
        $this->assertSame('元の氏名', $coach->fresh()->name);
        $this->assertNull($coach->fresh()->meeting_url);
    }

    public function test_fortify_default_profile_route_cannot_be_used_to_change_email(): void
    {
        $user = User::factory()->student()->create();
        $email = $user->email;

        $this->actingAs($user)->putJson('/user/profile-information', [
            'name' => $user->name, 'email' => 'not-allowed@example.test',
        ])->assertNotFound();

        $this->assertSame($email, $user->fresh()->email);
    }

    public function test_guest_cannot_access_settings_mutation_or_profile_routes(): void
    {
        $this->get(route('settings.profile.edit'))->assertRedirect(route('login'));
        $this->patch(route('settings.profile.update'), ['name' => '不可'])->assertRedirect(route('login'));
        $this->post(route('settings.avatar.store'))->assertRedirect(route('login'));
        $this->delete(route('settings.avatar.destroy'))->assertRedirect(route('login'));
        $this->put(route('settings.password.update'))->assertRedirect(route('login'));
    }
}
