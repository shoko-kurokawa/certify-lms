<?php

declare(strict_types=1);

namespace Tests\Feature\Http\SettingsProfile;

use App\Models\User;
use Database\Seeders\ProfileAvatarSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AvatarTest extends TestCase
{
    use RefreshDatabase;

    private function path(User $user): string
    {
        return substr($user->fresh()->avatar_url, strlen('/storage/'));
    }

    public function test_png_jpg_and_webp_upload_replace_and_remove_old_managed_files(): void
    {
        Storage::fake('public');
        $user = User::factory()->student()->create();
        $other = User::factory()->student()->create();
        $this->actingAs($user);
        $files = [
            UploadedFile::fake()->image('my-png.png', 16, 16),
            UploadedFile::fake()->image('my-jpeg.jpg', 16, 16),
            UploadedFile::fake()->createWithContent('my-webp.webp', base64_decode('UklGRjYAAABXRUJQVlA4ICoAAADwAQCdASoIAAgAAUAmJaACdLoB+AAETAAA/ttR//G7IVD7ef++9AbwMAA=')),
        ];
        $oldPath = null;

        foreach ($files as $file) {
            $this->post(route('settings.avatar.store'), ['avatar' => $file, 'user_id' => $other->id])
                ->assertRedirect(route('settings.profile.edit'))->assertSessionHas('success');
            $path = $this->path($user);
            $this->assertStringStartsWith('avatars/'.$user->id.'/', $path);
            $this->assertStringNotContainsString($file->getClientOriginalName(), $path);
            Storage::disk('public')->assertExists($path);
            if ($oldPath !== null) {
                $this->assertNotSame($oldPath, $path);
                Storage::disk('public')->assertMissing($oldPath);
            }
            $oldPath = $path;
        }
        $this->assertNull($other->fresh()->avatar_url);
        $this->get(route('settings.profile.edit'))->assertOk()->assertSee($user->fresh()->avatar_url);

        $this->delete(route('settings.avatar.destroy'))->assertRedirect(route('settings.profile.edit'));
        $this->assertNull($user->fresh()->avatar_url);
        Storage::disk('public')->assertMissing($oldPath);
        $this->get(route('settings.profile.edit'))->assertOk()->assertDontSee('画像を削除する');
    }

    public function test_all_other_roles_and_graduated_student_can_upload_and_delete_avatar(): void
    {
        Storage::fake('public');
        foreach ([
            User::factory()->coach()->create(),
            User::factory()->admin()->create(),
            User::factory()->student()->graduated()->create(),
        ] as $user) {
            $this->actingAs($user)->post(route('settings.avatar.store'), [
                'avatar' => UploadedFile::fake()->image('icon.png'),
            ])->assertRedirect(route('settings.profile.edit'));
            $path = $this->path($user);
            Storage::disk('public')->assertExists($path);
            $this->delete(route('settings.avatar.destroy'))->assertRedirect(route('settings.profile.edit'));
            $this->assertNull($user->fresh()->avatar_url);
            Storage::disk('public')->assertMissing($path);
        }
    }

    public function test_invalid_type_and_oversized_avatar_are_rejected_without_losing_current_image(): void
    {
        Storage::fake('public');
        $user = User::factory()->student()->create();
        $this->actingAs($user)->post(route('settings.avatar.store'), [
            'avatar' => UploadedFile::fake()->image('original.png'),
        ])->assertRedirect();
        $originalUrl = $user->fresh()->avatar_url;

        $this->postJson(route('settings.avatar.store'), [])->assertUnprocessable()->assertJsonValidationErrors('avatar');
        $this->post(route('settings.avatar.store'), [
            'avatar' => UploadedFile::fake()->image('unsupported.gif'),
        ])->assertSessionHasErrors('avatar');
        $this->post(route('settings.avatar.store'), [
            'avatar' => UploadedFile::fake()->image('too-large.png')->size(2049),
        ])->assertSessionHasErrors('avatar');
        $this->assertSame($originalUrl, $user->fresh()->avatar_url);
        Storage::disk('public')->assertExists($this->path($user));
    }

    public function test_deleting_avatar_cannot_delete_another_users_file_or_external_path(): void
    {
        Storage::fake('public');
        $owner = User::factory()->student()->create();
        $other = User::factory()->student()->create();
        $otherPath = 'avatars/'.$other->id.'/demo.png';
        Storage::disk('public')->put($otherPath, 'existing');
        $owner->update(['avatar_url' => '/storage/'.$otherPath]);
        $other->update(['avatar_url' => '/storage/'.$otherPath]);

        $this->actingAs($owner)->delete(route('settings.avatar.destroy'), ['user_id' => $other->id])->assertRedirect();
        Storage::disk('public')->assertExists($otherPath);
        $this->assertNull($owner->fresh()->avatar_url);
        $this->assertSame('/storage/'.$otherPath, $other->fresh()->avatar_url);

        $owner->update(['avatar_url' => 'https://example.com/external.png']);
        $this->delete(route('settings.avatar.destroy'))->assertRedirect();
        $this->assertNull($owner->fresh()->avatar_url);
        $this->delete(route('settings.avatar.destroy'))->assertRedirect();
    }

    public function test_avatar_seeder_creates_fixed_coach_sample_without_overwriting_existing_avatar(): void
    {
        Storage::fake('public');
        $coach = User::factory()->coach()->create(['email' => 'coach@certify-lms.test']);
        $student = User::factory()->student()->create(['email' => 'student@certify-lms.test']);

        $this->seed(ProfileAvatarSeeder::class);
        $this->assertNotNull($coach->fresh()->avatar_url);
        Storage::disk('public')->assertExists($this->path($coach));
        $this->assertNull($student->fresh()->avatar_url);
        $coach->update(['avatar_url' => 'https://example.com/other.png']);
        $this->seed(ProfileAvatarSeeder::class);
        $this->assertSame('https://example.com/other.png', $coach->fresh()->avatar_url);
    }
}
