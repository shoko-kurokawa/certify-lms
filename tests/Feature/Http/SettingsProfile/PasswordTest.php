<?php

declare(strict_types=1);

namespace Tests\Feature\Http\SettingsProfile;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PasswordTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_roles_and_graduated_student_can_change_password_while_staying_logged_in(): void
    {
        $users = [
            User::factory()->student()->create(),
            User::factory()->coach()->create(),
            User::factory()->admin()->create(),
            User::factory()->student()->graduated()->create(),
        ];
        $unrelated = User::factory()->student()->create();
        $oldHash = $unrelated->password;

        foreach ($users as $user) {
            $response = $this->actingAs($user)->put(route('settings.password.update'), [
                'current_password' => 'password',
                'password' => 'New-password-123',
                'password_confirmation' => 'New-password-123',
                'user_id' => $unrelated->id,
            ]);

            $response->assertRedirect(route('settings.profile.edit', ['tab' => 'password']))
                ->assertSessionHas('success');
            $this->assertAuthenticatedAs($user);
            $this->assertTrue(Hash::check('New-password-123', $user->fresh()->password));
            $this->assertFalse(Hash::check('password', $user->fresh()->password));
        }
        $this->assertSame($oldHash, $unrelated->fresh()->password);
    }

    public function test_incorrect_current_password_returns_to_password_tab_and_keeps_hash(): void
    {
        $user = User::factory()->student()->create();
        $oldHash = $user->password;

        $this->actingAs($user)->put(route('settings.password.update'), [
            'current_password' => 'wrong-password',
            'password' => 'New-password-123',
            'password_confirmation' => 'New-password-123',
        ])->assertRedirect(route('settings.profile.edit', ['tab' => 'password']))
            ->assertSessionHasErrors(['current_password'], null, 'updatePassword')
            ->assertSessionMissing('_old_input.password')
            ->assertSessionMissing('_old_input.current_password');

        $this->assertSame($oldHash, $user->fresh()->password);
        $this->assertAuthenticatedAs($user);
    }

    public function test_short_password_and_mismatched_confirmation_are_rejected(): void
    {
        $user = User::factory()->student()->create();
        $oldHash = $user->password;
        $this->actingAs($user)->put(route('settings.password.update'), [
            'current_password' => 'password',
            'password' => 'short',
            'password_confirmation' => 'short',
        ])->assertRedirect(route('settings.profile.edit', ['tab' => 'password']))
            ->assertSessionHasErrors(['password'], null, 'updatePassword');

        $this->put(route('settings.password.update'), [
            'current_password' => 'password',
            'password' => 'New-password-123',
            'password_confirmation' => 'different-password',
        ])->assertRedirect(route('settings.profile.edit', ['tab' => 'password']))
            ->assertSessionHasErrors(['password'], null, 'updatePassword');

        $this->assertSame($oldHash, $user->fresh()->password);
    }

    public function test_changed_password_can_be_used_to_log_in_again(): void
    {
        $user = User::factory()->student()->create();

        $this->actingAs($user)->put(route('settings.password.update'), [
            'current_password' => 'password',
            'password' => 'New-password-123',
            'password_confirmation' => 'New-password-123',
        ])->assertRedirect();

        $this->post(route('logout'))->assertRedirect();
        $this->assertGuest();

        $this->post(route('login'), ['email' => $user->email, 'password' => 'New-password-123'])
            ->assertRedirect(config('fortify.home'));
        $this->assertAuthenticatedAs($user);
    }
}
