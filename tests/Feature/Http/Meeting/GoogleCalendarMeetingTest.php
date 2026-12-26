<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Meeting;

use App\Enums\MeetingStatus;
use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use App\Services\GoogleCalendarService;
use App\Services\MeetingQuotaService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('external-api')]
class GoogleCalendarMeetingTest extends TestCase
{
    use RefreshDatabase;

    private const CALENDAR = 'coach@example.test';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.google_calendar.client_id' => 'test-client',
            'services.google_calendar.client_secret' => 'test-secret',
            'services.google_calendar.redirect_uri' => 'http://localhost:8000/settings/google-calendar/callback',
        ]);
        Mail::fake();
        Http::preventStrayRequests();
    }

    private function context(?string $meetingUrl = 'https://meet.example.com/coach-room'): array
    {
        $certification = Certification::factory()->published()->create();
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $coach = $this->attachCoach($certification, $meetingUrl);
        $credential = $coach->googleCredential()->create([
            'calendar_id' => self::CALENDAR,
            'access_token' => 'test-access',
            'refresh_token' => 'test-refresh',
            'expires_at' => now()->addHour(),
            'connected_at' => now(),
        ]);
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();
        $slot = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0);

        return [$student, $coach, $certification, $enrollment, $slot, $credential];
    }

    private function attachCoach(Certification $certification, ?string $meetingUrl = null): User
    {
        $coach = User::factory()->coach()->inProgress()->create(['meeting_url' => $meetingUrl]);
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => User::factory()->admin()->create()->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '13:00:00')->create();

        return $coach;
    }

    private function busyResponse(array $periods = []): array
    {
        return ['calendars' => [self::CALENDAR => ['busy' => $periods]]];
    }

    private function period(Carbon $start, Carbon $end): array
    {
        return ['start' => $start->toRfc3339String(), 'end' => $end->toRfc3339String()];
    }

    private function eventUrl(): string
    {
        return GoogleCalendarService::API_URL.'/calendars/'.rawurlencode(self::CALENDAR).'/events';
    }

    private function fakeCalendar(int $insertStatus = 200, int $deleteStatus = 204): void
    {
        Http::fake(fn (Request $request) => match (true) {
            $request->url() === GoogleCalendarService::API_URL.'/freeBusy' => Http::response($this->busyResponse()),
            $request->method() === 'POST' && str_starts_with($request->url(), $this->eventUrl()) => Http::response(['id' => 'test-event'], $insertStatus),
            $request->method() === 'DELETE' && str_starts_with($request->url(), $this->eventUrl().'/test-event') => Http::response(null, $deleteStatus),
            default => null,
        });
    }

    private function reserve(User $student, Enrollment $enrollment, Carbon $slot): Meeting
    {
        $this->actingAs($student)->post(route('meetings.store', $enrollment), [
            'scheduled_at' => $slot->format('Y-m-d\TH:i:s'), 'topic' => '模試の相談',
        ])->assertRedirect();
        $meeting = Meeting::query()->where('enrollment_id', $enrollment->id)->sole();
        $this->assertSame(MeetingStatus::Reserved, $meeting->status);

        return $meeting;
    }

    private function slots(User $student, Enrollment $enrollment, Carbon $date): array
    {
        return collect($this->actingAs($student)->getJson(route('meetings.availability', $enrollment).'?date='.$date->toDateString())
            ->assertOk()->json('slots'))->mapWithKeys(fn (array $slot) => [
                Carbon::parse($slot['slot_start'])->format('H:i') => $slot['available_coach_count'],
            ])->all();
    }

    public function test_partial_busy_period_excludes_only_linked_coach_and_touching_boundaries_are_available(): void
    {
        [$student, , $certification, $enrollment, $slot] = $this->context();
        $this->attachCoach($certification); // 未連携の別コーチは残る。
        Http::fake([GoogleCalendarService::API_URL.'/freeBusy' => Http::response($this->busyResponse([
            $this->period($slot->copy()->addMinutes(15), $slot->copy()->addHour()),
        ]))]);

        $this->assertSame(['09:00' => 2, '10:00' => 1, '11:00' => 2, '12:00' => 2], $this->slots($student, $enrollment, $slot));
        Http::assertSentCount(1);
    }

    public function test_all_day_busy_blocks_only_coach_and_empty_busy_keeps_slots(): void
    {
        [$student, , , $enrollment, $slot] = $this->context();
        Http::fake([GoogleCalendarService::API_URL.'/freeBusy' => Http::sequence()
            ->push($this->busyResponse([$this->period($slot->copy()->startOfDay(), $slot->copy()->startOfDay()->addDay())]))
            ->push($this->busyResponse())]);

        $this->assertSame([], $this->slots($student, $enrollment, $slot));
        $this->assertSame(['09:00' => 1, '10:00' => 1, '11:00' => 1, '12:00' => 1], $this->slots($student, $enrollment, $slot));
    }

    public function test_booking_rechecks_google_after_display_and_busy_slot_returns_409_without_quota_consumption(): void
    {
        [$student, , , $enrollment, $slot] = $this->context();
        Http::fake([GoogleCalendarService::API_URL.'/freeBusy' => Http::sequence()
            ->push($this->busyResponse())
            ->push($this->busyResponse([$this->period($slot, $slot->copy()->addHour())]))]);
        $this->assertArrayHasKey('10:00', $this->slots($student, $enrollment, $slot));

        $this->postJson(route('meetings.store', $enrollment), [
            'scheduled_at' => $slot->format('Y-m-d\TH:i:s'), 'topic' => '相談',
        ])->assertStatus(409);

        $this->assertDatabaseCount('meetings', 0);
        $this->assertSame(3, app(MeetingQuotaService::class)->remaining($student));
        Http::assertSentCount(2);
        Mail::assertNothingSent();
    }

    public function test_booking_selects_unlinked_coach_if_linked_coach_is_busy(): void
    {
        [$student, , $certification, $enrollment, $slot] = $this->context();
        $other = $this->attachCoach($certification);
        Http::fake([GoogleCalendarService::API_URL.'/freeBusy' => Http::response($this->busyResponse([
            $this->period($slot, $slot->copy()->addHour()),
        ]))]);

        $meeting = $this->reserve($student, $enrollment, $slot);
        $this->assertSame($other->id, $meeting->coach_id);
        $this->assertNull($meeting->google_event_id);
        Http::assertSentCount(1);
    }

    public function test_reservation_inserts_event_with_expected_content_and_cancel_deletes_it_after_lms_commit(): void
    {
        [$student, $coach, $certification, $enrollment, $slot] = $this->context();
        $this->fakeCalendar();

        $meeting = $this->reserve($student, $enrollment, $slot);
        $this->assertSame('test-event', $meeting->google_event_id);
        $this->assertSame(self::CALENDAR, $meeting->google_calendar_id);
        $this->assertSame(2, app(MeetingQuotaService::class)->remaining($student));

        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && $r->url() === $this->eventUrl().'?sendUpdates=none'
            && $r->hasHeader('Authorization', 'Bearer test-access')
            && $r['summary'] === $student->name.' / '.$certification->name
            && str_contains($r['description'], '模試の相談')
            && str_contains($r['description'], $coach->meeting_url)
            && $r['location'] === $coach->meeting_url
            && $r['start']['dateTime'] === $slot->toRfc3339String()
            && $r['end']['dateTime'] === $slot->copy()->addHour()->toRfc3339String()
            && ! isset($r['attendees']));

        $this->post(route('meetings.cancel', $meeting))->assertRedirect(route('meetings.show', $meeting));
        $this->assertSame(MeetingStatus::Canceled, $meeting->fresh()->status);
        $this->assertSame(3, app(MeetingQuotaService::class)->remaining($student));
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE'
            && $r->url() === $this->eventUrl().'/test-event?sendUpdates=none');
        $this->assertSame('test-event', $meeting->fresh()->google_event_id);
        Http::assertSentCount(3);
    }

    public function test_event_can_be_created_without_fixed_meeting_url(): void
    {
        [$student, , , $enrollment, $slot] = $this->context(null);
        $this->fakeCalendar();
        $meeting = $this->reserve($student, $enrollment, $slot);
        $this->assertSame('test-event', $meeting->google_event_id);
        Http::assertSent(fn (Request $r) => $r->url() === $this->eventUrl().'?sendUpdates=none'
            && ! isset($r['location']) && str_contains($r['description'], '未設定'));
    }

    public function test_disconnect_or_different_calendar_does_not_delete_previous_google_event(): void
    {
        [$student, $coach, , $enrollment, $slot] = $this->context();
        $this->fakeCalendar();
        $first = $this->reserve($student, $enrollment, $slot);
        $second = Meeting::factory()->forEnrollment($enrollment)->forCoach($coach)->reserved()->create([
            'scheduled_at' => $slot->copy()->addHour(),
            'google_calendar_id' => self::CALENDAR,
            'google_event_id' => 'other-old-event',
        ]);
        $coach->googleCredential()->delete();
        $this->post(route('meetings.cancel', $first))->assertRedirect();
        $this->assertSame('test-event', $first->fresh()->google_event_id);

        $coach->googleCredential()->create([
            'calendar_id' => 'different@example.test', 'access_token' => 'new-access', 'refresh_token' => 'new-refresh',
            'expires_at' => now()->addHour(), 'connected_at' => now(),
        ]);
        // 2 件目は別のテスト用予約。外部操作はキャンセル済み状態でのみ行う。
        $second->update(['status' => MeetingStatus::Canceled->value]);
        app(GoogleCalendarService::class)->meetingCanceled($second);
        $this->assertSame('other-old-event', $second->fresh()->google_event_id);
        Http::assertSentCount(2); // 予約確定時の freeBusy + insert のみ。
    }

    public function test_freebusy_and_event_insert_failure_fall_back_to_lms_booking(): void
    {
        [$student, , , $enrollment, $slot] = $this->context();
        Http::fake([
            GoogleCalendarService::API_URL.'/freeBusy' => Http::response([], 503),
            $this->eventUrl().'*' => Http::response([], 503),
        ]);

        $this->assertArrayHasKey('10:00', $this->slots($student, $enrollment, $slot));
        $meeting = $this->reserve($student, $enrollment, $slot);

        $this->assertNull($meeting->google_event_id);
        $this->assertSame(2, app(MeetingQuotaService::class)->remaining($student));
        Http::assertSentCount(3);
    }

    public function test_event_delete_failure_does_not_roll_back_cancellation_or_refund(): void
    {
        [$student, , , $enrollment, $slot] = $this->context();
        $this->fakeCalendar(deleteStatus: 503);

        $meeting = $this->reserve($student, $enrollment, $slot);
        $this->post(route('meetings.cancel', $meeting))->assertRedirect(route('meetings.show', $meeting));
        $this->assertSame(MeetingStatus::Canceled, $meeting->fresh()->status);
        $this->assertSame(3, app(MeetingQuotaService::class)->remaining($student));
        $this->assertSame('test-event', $meeting->fresh()->google_event_id);
        Http::assertSentCount(3);
    }

    public function test_expired_token_is_refreshed_before_freebusy(): void
    {
        [$student, , , $enrollment, $slot, $credential] = $this->context();
        $credential->update(['expires_at' => now()->subMinute()]);
        Http::fake([
            GoogleCalendarService::TOKEN_URL => Http::response(['access_token' => 'refreshed-access', 'expires_in' => 3600]),
            GoogleCalendarService::API_URL.'/freeBusy' => Http::response($this->busyResponse()),
        ]);

        $this->assertArrayHasKey('10:00', $this->slots($student, $enrollment, $slot));
        $this->assertSame('refreshed-access', $credential->fresh()->access_token);
        $this->assertSame('test-refresh', $credential->fresh()->refresh_token);
        Http::assertSent(fn (Request $r) => $r->url() === GoogleCalendarService::TOKEN_URL
            && $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === 'test-refresh');
        Http::assertSent(fn (Request $r) => $r->url() === GoogleCalendarService::API_URL.'/freeBusy'
            && $r->hasHeader('Authorization', 'Bearer refreshed-access'));
    }

    public function test_refresh_failure_falls_back_and_marks_reconnect_required(): void
    {
        [$student, , , $enrollment, $slot, $credential] = $this->context();
        $credential->update(['expires_at' => now()->subMinute()]);
        Http::fake([GoogleCalendarService::TOKEN_URL => Http::response(['error' => 'invalid_grant'], 400)]);

        $this->assertArrayHasKey('10:00', $this->slots($student, $enrollment, $slot));
        $this->assertTrue($credential->fresh()->requires_reconnect);
        Http::assertSentCount(1);
    }

    public function test_calendar_level_freebusy_error_falls_back_to_lms_slots(): void
    {
        [$student, , , $enrollment, $slot] = $this->context();
        Http::fake([GoogleCalendarService::API_URL.'/freeBusy' => Http::response([
            'calendars' => [self::CALENDAR => ['errors' => [['reason' => 'notFound']]]],
        ])]);

        $this->assertArrayHasKey('10:00', $this->slots($student, $enrollment, $slot));
        Http::assertSentCount(1);
    }

    public function test_401_refreshes_token_once_and_retries_the_calendar_request(): void
    {
        [$student, , , $enrollment, $slot, $credential] = $this->context();
        Http::fake([
            GoogleCalendarService::TOKEN_URL => Http::response(['access_token' => 'refreshed-access', 'expires_in' => 3600]),
            GoogleCalendarService::API_URL.'/freeBusy' => Http::sequence()
                ->push([], 401)->push($this->busyResponse()),
        ]);

        $this->assertArrayHasKey('10:00', $this->slots($student, $enrollment, $slot));
        $this->assertSame('refreshed-access', $credential->fresh()->access_token);
        Http::assertSentCount(3);
    }
}
