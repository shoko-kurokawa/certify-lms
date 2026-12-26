<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Announcement;

use App\Enums\AnnouncementTargetType;
use App\Enums\NotificationType;
use App\Mail\InteractionNotificationMail;
use App\Models\Announcement;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\User;
use Database\Seeders\AnnouncementSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class AnnouncementControllerTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'メンテナンスのお知らせ',
            'body' => "詳しいお知らせ本文です。\n".str_repeat('本文の続き。', 100),
            'target_type' => AnnouncementTargetType::AllStudents->value,
        ], $overrides);
    }

    private function assertReceipt(User $student, Announcement $announcement): void
    {
        $notice = $student->unreadNotifications()->sole();
        $this->assertSame(NotificationType::AdminAnnouncement->value, $notice->data['notification_type']);
        $this->assertSame($announcement->id, $notice->data['target_id']);
        $this->assertSame($announcement->title, $notice->data['title']);
        $this->assertSame($announcement->body, $notice->data['body']);
        Mail::assertSent(InteractionNotificationMail::class, fn ($mail) =>
            $mail->hasTo($student->email)
            && $mail->notificationType === NotificationType::AdminAnnouncement
            && $mail->title === $announcement->title
            && $mail->body === $announcement->body);
    }

    public function test_admin_can_view_history_create_and_detail_with_newest_first_and_pagination(): void
    {
        $admin = User::factory()->admin()->create();
        $older = Announcement::factory()->create(['dispatched_at' => now()->subDays(2)]);
        $newest = Announcement::factory()->create(['dispatched_at' => now()]);
        Announcement::factory()->count(20)->create(['dispatched_at' => now()->subDay()]);

        $this->actingAs($admin)->get(route('admin.announcements.index'))->assertOk()
            ->assertViewHas('announcements', fn ($rows) => $rows->total() === 22
                && $rows->count() === 20 && $rows->first()->id === $newest->id);
        $this->get(route('admin.announcements.index', ['page' => 2]))->assertOk()
            ->assertViewHas('announcements', fn ($rows) => $rows->last()->id === $older->id);
        $this->get(route('admin.announcements.create'))->assertOk();
        $this->get(route('admin.announcements.show', $newest))->assertOk()
            ->assertSee($newest->title)->assertSee($newest->body);
    }

    public function test_create_form_includes_all_certification_states_but_only_active_students(): void
    {
        $admin = User::factory()->admin()->create();
        $certifications = collect([
            Certification::factory()->draft()->create(),
            Certification::factory()->published()->create(),
            Certification::factory()->archived()->create(),
        ]);
        $active = User::factory()->student()->create();
        User::factory()->student()->graduated()->create();
        User::factory()->student()->invited()->create();
        User::factory()->student()->withdrawn()->create();
        User::factory()->coach()->create();
        User::factory()->student()->create()->delete();

        $this->actingAs($admin)->get(route('admin.announcements.create'))->assertOk()
            ->assertViewHas('certifications', fn ($rows) => $rows->pluck('id')->sort()->values()->all()
                === $certifications->pluck('id')->sort()->values()->all())
            ->assertViewHas('students', fn ($rows) => $rows->pluck('id')->all() === [$active->id]);
    }

    public function test_all_students_dispatch_only_to_active_students_and_records_count_and_creator(): void
    {
        Mail::fake();
        $admin = User::factory()->admin()->create();
        $students = User::factory()->student()->count(2)->create();
        $excluded = collect([
            User::factory()->student()->invited()->create(),
            User::factory()->student()->graduated()->create(),
            User::factory()->student()->withdrawn()->create(),
            User::factory()->coach()->create(),
            $admin,
        ]);
        $deleted = User::factory()->student()->create();
        $deleted->delete();
        $excluded->push($deleted);

        $response = $this->actingAs($admin)->post(route('admin.announcements.store'), $this->payload([
            'target_user_id' => $students->first()->id,
            'target_certification_id' => 'unused',
            'created_by_user_id' => $students->first()->id,
            'dispatched_count' => 999,
        ]));
        $announcement = Announcement::sole();
        $response->assertRedirect(route('admin.announcements.show', $announcement))->assertSessionHas('success');
        $this->assertSame($admin->id, $announcement->created_by_user_id);
        $this->assertSame(2, $announcement->dispatched_count);
        $this->assertNotNull($announcement->dispatched_at);
        $this->assertNull($announcement->target_certification_id);
        $this->assertNull($announcement->target_user_id);
        foreach ($students as $student) {
            $this->assertReceipt($student, $announcement);
        }
        foreach ($excluded as $student) {
            $this->assertSame(0, $student->notifications()->count());
        }
        Mail::assertSentCount(2);
    }

    public function test_certification_dispatch_only_to_learning_students_even_for_archived_and_draft(): void
    {
        Mail::fake();
        $admin = User::factory()->admin()->create();
        $archived = Certification::factory()->archived()->create();
        $draft = Certification::factory()->draft()->create();
        $learning = User::factory()->student()->create();
        $passed = User::factory()->student()->create();
        $failed = User::factory()->student()->create();
        $graduated = User::factory()->student()->graduated()->create();
        $other = User::factory()->student()->create();
        $deleted = User::factory()->student()->create();
        $coach = User::factory()->coach()->create();
        Enrollment::factory()->for($learning)->for($archived)->learning()->create();
        Enrollment::factory()->for($learning)->for($draft)->learning()->create();
        Enrollment::factory()->for($passed)->for($archived)->passed()->create();
        Enrollment::factory()->for($failed)->for($archived)->failed()->create();
        Enrollment::factory()->for($graduated)->for($archived)->learning()->create();
        Enrollment::factory()->for($other)->for($draft)->learning()->create();
        Enrollment::factory()->for($deleted)->for($archived)->learning()->create()->delete();
        Enrollment::factory()->for($coach)->for($archived)->learning()->create();

        $this->actingAs($admin)->post(route('admin.announcements.store'), $this->payload([
            'target_type' => 'certification', 'target_certification_id' => $archived->id,
        ]))->assertRedirect();
        $announcement = Announcement::sole();
        $this->assertSame(1, $announcement->dispatched_count);
        $this->assertReceipt($learning, $announcement);
        foreach ([$passed, $failed, $graduated, $other, $deleted, $coach] as $excluded) {
            $this->assertSame(0, $excluded->notifications()->count());
        }
        $this->post(route('admin.announcements.store'), $this->payload([
            'target_type' => 'certification', 'target_certification_id' => $draft->id,
        ]))->assertRedirect();
        $this->assertSame(2, Announcement::where('target_certification_id', $draft->id)->sole()->dispatched_count);
        Mail::assertSentCount(3);
    }

    public function test_user_target_delivers_only_to_selected_student(): void
    {
        Mail::fake();
        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->create();
        $other = User::factory()->student()->create();
        $this->actingAs($admin)->post(route('admin.announcements.store'), $this->payload([
            'target_type' => 'user', 'target_user_id' => $student->id,
        ]))->assertRedirect();
        $announcement = Announcement::sole();
        $this->assertSame($student->id, $announcement->target_user_id);
        $this->assertSame(1, $announcement->dispatched_count);
        $this->assertReceipt($student, $announcement);
        $this->assertSame(0, $other->notifications()->count());
        Mail::assertSentCount(1);
    }

    public function test_zero_recipient_dispatch_is_recorded_including_status_change_after_selection(): void
    {
        Mail::fake();
        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->graduated()->create();
        $certification = Certification::factory()->draft()->create();

        $this->actingAs($admin)->post(route('admin.announcements.store'), $this->payload())->assertRedirect();
        $this->post(route('admin.announcements.store'), $this->payload([
            'target_type' => 'certification', 'target_certification_id' => $certification->id,
        ]))->assertRedirect();
        $this->post(route('admin.announcements.store'), $this->payload([
            'target_type' => 'user', 'target_user_id' => $student->id,
        ]))->assertRedirect();
        $this->assertDatabaseCount('announcements', 3);
        $this->assertSame(3, Announcement::where('dispatched_count', 0)->count());
        $this->assertDatabaseCount('notifications', 0);
        Mail::assertNothingSent();
    }

    public function test_validation_rejects_missing_or_invalid_fields_and_non_student_user(): void
    {
        Mail::fake();
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->create();
        $this->actingAs($admin)->post(route('admin.announcements.store'), [])
            ->assertSessionHasErrors(['title', 'body', 'target_type']);
        $this->post(route('admin.announcements.store'), $this->payload([
            'title' => str_repeat('a', 201), 'body' => str_repeat('b', 5001), 'target_type' => 'invalid',
        ]))->assertSessionHasErrors(['title', 'body', 'target_type']);
        $this->post(route('admin.announcements.store'), $this->payload(['target_type' => 'certification']))
            ->assertSessionHasErrors('target_certification_id');
        $this->post(route('admin.announcements.store'), $this->payload([
            'target_type' => 'certification', 'target_certification_id' => (string) Str::ulid(),
        ]))->assertSessionHasErrors('target_certification_id');
        $this->post(route('admin.announcements.store'), $this->payload(['target_type' => 'user']))
            ->assertSessionHasErrors('target_user_id');
        $this->post(route('admin.announcements.store'), $this->payload([
            'target_type' => 'user', 'target_user_id' => $coach->id,
        ]))->assertSessionHasErrors('target_user_id');
        $this->assertDatabaseCount('announcements', 0);
        Mail::assertNothingSent();
    }

    public function test_only_admin_can_access_management_and_no_edit_delete_or_resend_routes(): void
    {
        Mail::fake();
        $announcement = Announcement::factory()->create();
        foreach ([User::factory()->student()->create(), User::factory()->coach()->create()] as $user) {
            $this->actingAs($user)->get(route('admin.announcements.index'))->assertForbidden();
            $this->get(route('admin.announcements.create'))->assertForbidden();
            $this->post(route('admin.announcements.store'), $this->payload())->assertForbidden();
            $this->get(route('admin.announcements.show', $announcement))->assertForbidden();
        }
        $this->actingAs(User::factory()->admin()->create());
        $url = route('admin.announcements.show', $announcement);
        $this->get($url.'/edit')->assertNotFound();
        $this->patch($url, ['body' => 'changed'])->assertStatus(405);
        $this->delete($url)->assertStatus(405);
        $this->post($url.'/resend')->assertNotFound();
        $this->assertDatabaseCount('announcements', 1);
        Mail::assertNothingSent();
    }

    public function test_guest_is_redirected_from_management_and_notification_detail(): void
    {
        $announcement = Announcement::factory()->create();
        $this->get(route('admin.announcements.index'))->assertRedirect(route('login'));
        $this->get(route('admin.announcements.create'))->assertRedirect(route('login'));
        $this->post(route('admin.announcements.store'), $this->payload())->assertRedirect(route('login'));
        $this->get(route('admin.announcements.show', $announcement))->assertRedirect(route('login'));
        $this->get(route('notifications.show', (string) Str::uuid()))->assertRedirect(route('login'));
    }

    public function test_recipient_click_opens_full_body_marks_read_and_other_users_are_forbidden(): void
    {
        Mail::fake();
        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->create();
        $other = User::factory()->student()->create();
        $contents = $this->payload(['target_type' => 'user', 'target_user_id' => $student->id,
            'body' => str_repeat('長い本文。', 200).'末尾の全文確認 <script>alert(1)</script>']);
        $this->actingAs($admin)->post(route('admin.announcements.store'), $contents)->assertRedirect();
        $notification = $student->unreadNotifications()->sole();
        $this->actingAs($other)->get(route('notifications.show', $notification))->assertForbidden();
        $this->post(route('notifications.markAsRead', $notification))->assertForbidden();
        $this->assertNull($notification->fresh()->read_at);
        $this->actingAs($student)->get(route('notifications.index'))->assertOk()
            ->assertSee($contents['title'])->assertViewHas('unreadCount', 1);
        $this->post(route('notifications.markAsRead', $notification))->assertRedirect(route('notifications.show', $notification));
        $this->get(route('notifications.show', $notification))->assertOk()
            ->assertSee($contents['body'])->assertDontSee('<script>alert(1)</script>', false);
        $this->assertNotNull($notification->fresh()->read_at);
        $this->get(route('notifications.index'))->assertViewHas('unreadCount', 0);
        $student->update(['status' => 'graduated']);
        $this->actingAs($student->fresh())->get(route('notifications.show', $notification))->assertOk();
    }

    public function test_mail_failure_keeps_database_notification_and_counts_it(): void
    {
        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->create();
        Mail::shouldReceive('to')->with($student->email)->once()->andThrow(new RuntimeException('mail failure'));
        $this->actingAs($admin)->post(route('admin.announcements.store'), $this->payload())
            ->assertRedirect()->assertSessionHas('success');
        $this->assertSame(1, Announcement::sole()->dispatched_count);
        $this->assertSame(1, $student->unreadNotifications()->count());
    }

    public function test_database_failure_does_not_count_failed_recipient_and_other_delivery_continues(): void
    {
        Mail::fake();
        $admin = User::factory()->admin()->create();
        $failed = User::factory()->student()->create();
        $succeeded = User::factory()->student()->create();
        Event::listen(NotificationSending::class, function ($event) use ($failed): void {
            if ($event->notifiable->id === $failed->id) {
                throw new RuntimeException('database failure');
            }
        });

        $this->actingAs($admin)->post(route('admin.announcements.store'), $this->payload())
            ->assertRedirect()->assertSessionHas('success');
        $announcement = Announcement::sole();
        $this->assertSame(1, $announcement->dispatched_count);
        $this->assertSame(0, $failed->notifications()->count());
        $this->assertReceipt($succeeded, $announcement);
        Mail::assertSentCount(1);
    }

    public function test_seeder_creates_all_three_types_and_notifications_without_email_or_duplicates(): void
    {
        Mail::fake();
        User::factory()->admin()->create(['email' => 'admin@certify-lms.test']);
        $student = User::factory()->student()->create(['email' => 'student@certify-lms.test']);
        $certification = Certification::factory()->published()->create();
        Enrollment::factory()->for($student)->for($certification)->learning()->create();
        $this->seed(AnnouncementSeeder::class);
        $this->seed(AnnouncementSeeder::class);
        $this->assertDatabaseCount('announcements', 3);
        $this->assertSame(3, $student->notifications()->count());
        $this->assertSame(3, Announcement::where('dispatched_count', 1)->count());
        Mail::assertNothingSent();
    }
}
