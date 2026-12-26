<?php

declare(strict_types=1);

namespace Tests\Feature\ExternalApi;

use App\Enums\MeetingStatus;
use App\Models\Meeting;
use App\Models\User;
use App\Services\GoogleCalendarService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

#[Group('external-api')]
class GoogleCalendarServiceMockTest extends TestCase
{
    use RefreshDatabase;

    private const CALENDAR = 'calendar@example.test';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.google_calendar.client_id' => 'fixture-client',
            'services.google_calendar.client_secret' => 'fixture-secret',
            'services.google_calendar.redirect_uri' => 'http://localhost:8000/settings/google-calendar/callback',
        ]);
    }

    private function coach(): User
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $coach->googleCredential()->create([
            'calendar_id' => self::CALENDAR,
            'access_token' => 'old-access',
            'refresh_token' => 'old-refresh',
            'expires_at' => now()->addHour(),
            'connected_at' => now(),
        ]);

        return $coach;
    }

    public function test_reconnect_without_new_refresh_token_reuses_only_same_calendar_token(): void
    {
        $coach = $this->coach();
        $calendar = app(GoogleCalendarService::class);
        Http::fake([
            GoogleCalendarService::TOKEN_URL => Http::sequence()
                ->push(['access_token' => 'new-access', 'expires_in' => 3600])
                ->push(['access_token' => 'different-access', 'expires_in' => 3600]),
            GoogleCalendarService::API_URL.'/calendars/primary' => Http::sequence()
                ->push(['id' => self::CALENDAR])
                ->push(['id' => 'different@example.test']),
        ]);

        $calendar->connect($coach, 'code-one', 'fixture-verifier');
        $this->assertSame('new-access', $coach->googleCredential()->firstOrFail()->access_token);
        $this->assertSame('old-refresh', $coach->googleCredential()->firstOrFail()->refresh_token);

        try {
            $calendar->connect($coach, 'code-two', 'fixture-verifier');
            $this->fail('A different calendar must not reuse the previous refresh token');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('refresh token', $exception->getMessage());
        }

        $current = $coach->googleCredential()->firstOrFail();
        $this->assertSame(self::CALENDAR, $current->calendar_id);
        $this->assertSame('new-access', $current->access_token);
        $this->assertSame('old-refresh', $current->refresh_token);
        Http::assertSentCount(4);
    }

    public function test_partial_permission_grant_does_not_overwrite_existing_credential(): void
    {
        $coach = $this->coach();
        Http::fake([GoogleCalendarService::TOKEN_URL => Http::response([
            'access_token' => 'restricted-access',
            'refresh_token' => 'restricted-refresh',
            'expires_in' => 3600,
            'scope' => 'https://www.googleapis.com/auth/calendar.freebusy',
        ])]);

        try {
            app(GoogleCalendarService::class)->connect($coach, 'fixture-code', 'fixture-verifier');
            $this->fail('Expected incomplete calendar permission rejection');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('permissions', $exception->getMessage());
        }

        $this->assertSame('old-access', $coach->googleCredential()->firstOrFail()->access_token);
        $this->assertSame('old-refresh', $coach->googleCredential()->firstOrFail()->refresh_token);
        Http::assertSentCount(1);
    }

    public function test_second_401_stops_retry_and_marks_reconnect_required(): void
    {
        $coach = $this->coach();
        Http::fake([
            GoogleCalendarService::API_URL.'/freeBusy' => Http::sequence()->pushStatus(401)->pushStatus(401),
            GoogleCalendarService::TOKEN_URL => Http::response([
                'access_token' => 'renewed-access',
                'expires_in' => 3600,
            ]),
        ]);

        $start = now()->addDay()->startOfDay();
        $this->assertSame([], app(GoogleCalendarService::class)->busyPeriods($coach, $start, $start->copy()->addDay()));
        $credential = $coach->googleCredential()->firstOrFail();
        $this->assertTrue($credential->requires_reconnect);
        $this->assertSame('renewed-access', $credential->access_token);
        $this->assertSame('old-refresh', $credential->refresh_token);
        Http::assertSent(fn (Request $r) => $r->url() === GoogleCalendarService::TOKEN_URL
            && $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === 'old-refresh');
        Http::assertSentCount(3);
    }

    public function test_already_deleted_events_404_and_410_are_handled_as_successful_cleanup(): void
    {
        $coach = $this->coach();
        $eventUrl = GoogleCalendarService::API_URL.'/calendars/'.rawurlencode(self::CALENDAR).'/events/';
        Http::fake([$eventUrl.'*' => Http::sequence()->pushStatus(404)->pushStatus(410)]);
        Log::spy();

        foreach (['deleted-event', 'gone-event'] as $index => $eventId) {
            $meeting = Meeting::factory()->forCoach($coach)->canceled()->create([
                'scheduled_at' => now()->addDays(2 + $index),
                'google_calendar_id' => self::CALENDAR,
                'google_event_id' => $eventId,
            ]);

            app(GoogleCalendarService::class)->meetingCanceled($meeting);
            $this->assertSame(MeetingStatus::Canceled, $meeting->fresh()->status);
            $this->assertSame($eventId, $meeting->fresh()->google_event_id);
            $this->assertSame(self::CALENDAR, $meeting->fresh()->google_calendar_id);
            Http::assertSent(fn (Request $r) => $r->method() === 'DELETE'
                && $r->url() === $eventUrl.$eventId.'?sendUpdates=none');
        }

        Log::shouldNotHaveReceived('warning');
        Http::assertSentCount(2);
    }
}
