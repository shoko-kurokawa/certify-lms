<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Meeting;

use App\Enums\MeetingStatus;
use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use App\Services\MeetingAvailabilityService;
use App\Services\MeetingQuotaService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class MeetingBookingConflictTest extends TestCase
{
    use RefreshDatabase;

    private const ERROR = '指定された時刻には空きコーチがいません。別の時刻をお選びください。';

    private function attachCoach(Certification $certification): User
    {
        $coach = User::factory()->coach()->inProgress()->create([
            'meeting_url' => 'https://meet.example.com/coach-room',
        ]);
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => User::factory()->admin()->create()->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();

        return $coach;
    }

    private function context(): array
    {
        Mail::fake();
        $certification = Certification::factory()->published()->create();
        $coach = $this->attachCoach($certification);
        $first = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $second = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $firstEnrollment = Enrollment::factory()->for($first, 'user')->for($certification)->learning()->create();
        $secondEnrollment = Enrollment::factory()->for($second, 'user')->for($certification)->learning()->create();
        $slot = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0);
        $payload = ['scheduled_at' => $slot->format('Y-m-d\TH:i:s'), 'topic' => '相談したい'];

        return [$certification, $coach, $first, $second, $firstEnrollment, $secondEnrollment, $slot, $payload];
    }

    public function test_second_booking_returns_conflict_and_only_first_consumes_quota(): void
    {
        [, $coach, $first, $second, $firstEnrollment, $secondEnrollment, , $payload] = $this->context();

        $this->actingAs($first)->post(route('meetings.store', $firstEnrollment), $payload)->assertRedirect();
        $meeting = Meeting::query()->sole();
        $this->assertSame($first->id, $meeting->student_id);
        $this->assertSame(MeetingStatus::Reserved, $meeting->status);

        $this->actingAs($second)->postJson(route('meetings.store', $secondEnrollment), $payload)
            ->assertStatus(409)
            ->assertJsonPath('message', self::ERROR);

        $this->from(route('meetings.create', $secondEnrollment))
            ->post(route('meetings.store', $secondEnrollment), $payload)
            ->assertRedirect(route('meetings.create', $secondEnrollment))
            ->assertSessionHas('error', self::ERROR);

        $this->assertDatabaseCount('meetings', 1);
        $this->assertDatabaseHas('meeting_quota_transactions', [
            'user_id' => $first->id, 'related_meeting_id' => $meeting->id, 'type' => 'consumed', 'amount' => -1,
        ]);
        $this->assertDatabaseMissing('meeting_quota_transactions', [
            'user_id' => $second->id, 'type' => 'consumed',
        ]);
        $this->assertSame(2, app(MeetingQuotaService::class)->remaining($first));
        $this->assertSame(3, app(MeetingQuotaService::class)->remaining($second));
        $this->assertSame(1, $coach->notifications()->count());
    }

    public function test_canceled_slot_is_not_offered_and_cannot_be_booked_again_for_same_coach(): void
    {
        [$certification, $coach, , $second, $firstEnrollment, $secondEnrollment, $slot, $payload] = $this->context();
        $canceled = Meeting::factory()->canceled()->forEnrollment($firstEnrollment)->forCoach($coach)->create([
            'scheduled_at' => $slot,
        ]);

        $slots = app(MeetingAvailabilityService::class)->slotsForCertification($certification, $slot);
        $this->assertFalse($slots->contains(fn (array $item) => $item['slot_start']->equalTo($slot)));

        $this->actingAs($second)->postJson(route('meetings.store', $secondEnrollment), $payload)
            ->assertStatus(409)
            ->assertJsonPath('message', self::ERROR);

        $this->assertDatabaseCount('meetings', 1);
        $this->assertSame(MeetingStatus::Canceled, $canceled->fresh()->status);
        $this->assertSame(3, app(MeetingQuotaService::class)->remaining($second));
    }

    public function test_another_coach_can_be_booked_at_same_time(): void
    {
        [$certification, $coach, , $second, $firstEnrollment, $secondEnrollment, $slot, $payload] = $this->context();
        $otherCoach = $this->attachCoach($certification);
        Meeting::factory()->reserved()->forEnrollment($firstEnrollment)->forCoach($coach)->create([
            'scheduled_at' => $slot,
        ]);

        $this->actingAs($second)->post(route('meetings.store', $secondEnrollment), $payload)->assertRedirect();

        $this->assertDatabaseHas('meetings', [
            'student_id' => $second->id,
            'coach_id' => $otherCoach->id,
            'scheduled_at' => $slot->toDateTimeString(),
            'status' => MeetingStatus::Reserved->value,
        ]);
        $this->assertDatabaseCount('meetings', 2);
    }

    public function test_insert_conflict_is_converted_to_409_and_transaction_is_rolled_back(): void
    {
        [, $coach, $first, $second, $firstEnrollment, $secondEnrollment, $slot, $payload] = $this->context();

        // 候補抽出の後、INSERT 直前に衝突行を同一トランザクション内へ注入する。
        // 本テストは例外変換とロールバックを検証する(独立接続での競合は別テスト)。
        Meeting::creating(function () use ($coach, $first, $firstEnrollment, $slot) {
            DB::table('meetings')->insert([
                'id' => (string) Str::ulid(),
                'coach_id' => $coach->id,
                'student_id' => $first->id,
                'enrollment_id' => $firstEnrollment->id,
                'scheduled_at' => $slot->toDateTimeString(),
                'status' => MeetingStatus::Reserved->value,
                'topic' => '競合テスト',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $this->actingAs($second)->postJson(route('meetings.store', $secondEnrollment), $payload)
            ->assertStatus(409)
            ->assertJsonPath('message', self::ERROR);

        $this->assertDatabaseCount('meetings', 0);
        $this->assertDatabaseMissing('meeting_quota_transactions', [
            'user_id' => $second->id, 'type' => 'consumed',
        ]);
        $this->assertSame(3, app(MeetingQuotaService::class)->remaining($second));
        $this->assertSame(0, $coach->notifications()->count());
        Mail::assertNothingSent();
    }
}
