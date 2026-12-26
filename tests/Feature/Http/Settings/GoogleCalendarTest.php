<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Settings;

use App\Models\Meeting;
use App\Models\User;
use App\Services\GoogleCalendarService;
use Database\Seeders\GoogleCalendarCredentialSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('external-api')]
class GoogleCalendarTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.google_calendar.client_id' => 'test-client',
            'services.google_calendar.client_secret' => 'test-secret',
            'services.google_calendar.redirect_uri' => 'http://localhost:8000/settings/google-calendar/callback',
        ]);
        Http::preventStrayRequests();
    }

    private function begin(User $coach): array
    {
        $response = $this->actingAs($coach)->get(route('settings.google-calendar.redirect', [
            'redirect_path' => 'https://example.invalid/untrusted',
        ]));
        $response->assertRedirect();
        $url = $response->headers->get('Location');
        $this->assertStringStartsWith(GoogleCalendarService::AUTH_URL.'?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('offline', $query['access_type']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame('http://localhost:8000/settings/google-calendar/callback', $query['redirect_uri']);
        $response->assertSessionHas('google_calendar_oauth.user_id', $coach->id);

        return $query;
    }

    private function fakeOAuth(): void
    {
        Http::fake([
            GoogleCalendarService::TOKEN_URL => Http::response([
                'access_token' => 'test-access',
                'refresh_token' => 'test-refresh',
                'expires_in' => 3600,
            ]),
            GoogleCalendarService::API_URL.'/calendars/primary' => Http::response(['id' => 'primary@example.test']),
        ]);
    }

    public function test_coach_can_connect_with_state_and_pkce_and_tokens_are_not_exposed(): void
    {
        $coach = User::factory()->coach()->create();
        $this->fakeOAuth();
        $this->actingAs($coach)->get(route('settings.availability.index'))->assertOk()->assertSee('未連携');
        $query = $this->begin($coach);

        $this->get(route('settings.google-calendar.callback', ['state' => $query['state'], 'code' => 'test-code']))
            ->assertRedirect(route('settings.availability.index'))->assertSessionHas('success');

        $credential = $coach->googleCredential()->firstOrFail();
        $this->assertSame('primary@example.test', $credential->calendar_id);
        $this->assertSame('test-access', $credential->access_token);
        $this->assertSame('test-refresh', $credential->refresh_token);
        $this->assertArrayNotHasKey('access_token', $credential->toArray());
        $this->assertArrayNotHasKey('refresh_token', $credential->toArray());
        $this->assertNotSame('test-refresh', DB::table('google_calendar_credentials')->where('id', $credential->id)->value('refresh_token'));
        Http::assertSent(fn (Request $r) => $r->url() === GoogleCalendarService::TOKEN_URL
            && $r['grant_type'] === 'authorization_code'
            && $r['code'] === 'test-code'
            && rtrim(strtr(base64_encode(hash('sha256', $r['code_verifier'], true)), '+/', '-_'), '=') === $query['code_challenge']);
        Http::assertSent(fn (Request $r) => $r->url() === GoogleCalendarService::API_URL.'/calendars/primary'
            && $r->hasHeader('Authorization', 'Bearer test-access'));

        $this->get(route('settings.availability.index'))->assertOk()->assertSee('primary@example.test')->assertSee('連携中');

        // state は一回限り。リプレイしても通信しない。
        $this->get(route('settings.google-calendar.callback', ['state' => $query['state'], 'code' => 'test-code']))
            ->assertForbidden();
        Http::assertSentCount(2);
    }

    public function test_invalid_state_and_different_coach_are_rejected(): void
    {
        Http::fake();
        $coach = User::factory()->coach()->create();
        $other = User::factory()->coach()->create();
        $query = $this->begin($coach);
        $this->get(route('settings.google-calendar.callback', ['state' => 'tampered', 'code' => 'test-code']))
            ->assertForbidden();

        $query = $this->begin($coach);
        $this->actingAs($other)->get(route('settings.google-calendar.callback', ['state' => $query['state'], 'code' => 'test-code']))
            ->assertForbidden();

        $this->assertDatabaseCount('google_calendar_credentials', 0);
        Http::assertNothingSent();
    }

    public function test_access_is_only_for_coaches(): void
    {
        Http::fake();
        $this->get(route('settings.google-calendar.redirect'))->assertRedirect(route('login'));

        foreach ([User::factory()->student()->create(), User::factory()->admin()->create()] as $user) {
            $this->actingAs($user)->get(route('settings.google-calendar.redirect'))->assertForbidden();
            $this->get(route('settings.google-calendar.callback'))->assertForbidden();
            $this->delete(route('settings.google-calendar.destroy'))->assertForbidden();
        }

        Http::assertNothingSent();
    }

    public function test_missing_config_or_denied_authorization_is_handled(): void
    {
        Http::fake();
        $coach = User::factory()->coach()->create();
        config(['services.google_calendar.client_id' => null]);
        $this->actingAs($coach)->get(route('settings.google-calendar.redirect'))
            ->assertRedirect(route('settings.availability.index'))->assertSessionHas('error');

        config(['services.google_calendar.client_id' => 'test-client']);
        $query = $this->begin($coach);
        $this->get(route('settings.google-calendar.callback', ['state' => $query['state'], 'error' => 'access_denied']))
            ->assertRedirect(route('settings.availability.index'))->assertSessionHas('error');

        $this->assertDatabaseCount('google_calendar_credentials', 0);
        Http::assertNothingSent();
    }

    public function test_token_exchange_failure_keeps_previous_credential(): void
    {
        Http::fake([GoogleCalendarService::TOKEN_URL => Http::response(['error' => 'invalid_grant'], 400)]);
        $coach = User::factory()->coach()->create();
        $credential = $coach->googleCredential()->create([
            'calendar_id' => 'old@example.test', 'access_token' => 'old-access', 'refresh_token' => 'old-refresh',
            'expires_at' => now()->addHour(), 'connected_at' => now(),
        ]);
        $query = $this->begin($coach);

        $this->get(route('settings.google-calendar.callback', ['state' => $query['state'], 'code' => 'test-code']))
            ->assertRedirect(route('settings.availability.index'))->assertSessionHas('error');
        $this->assertSame('old-refresh', $credential->fresh()->refresh_token);
        $this->assertSame('old@example.test', $credential->fresh()->calendar_id);
    }

    public function test_disconnect_is_local_and_preserves_existing_google_event_identifiers(): void
    {
        Http::fake();
        $coach = User::factory()->coach()->create();
        $other = User::factory()->coach()->create();
        foreach ([$coach, $other] as $user) {
            $user->googleCredential()->create([
                'calendar_id' => $user->email, 'access_token' => 'fake-access', 'refresh_token' => 'fake-refresh',
                'expires_at' => now()->addHour(), 'connected_at' => now(),
            ]);
        }
        $meeting = Meeting::factory()->forCoach($coach)->create([
            'google_calendar_id' => $coach->email, 'google_event_id' => 'event-old',
        ]);

        $this->actingAs($coach)->delete(route('settings.google-calendar.destroy'))
            ->assertRedirect(route('settings.availability.index'))->assertSessionHas('success');
        $this->assertNull($coach->googleCredential()->first());
        $this->assertNotNull($other->googleCredential()->first());
        $this->assertSame('event-old', $meeting->fresh()->google_event_id);
        $this->assertSame($coach->email, $meeting->fresh()->google_calendar_id);
        $this->get(route('settings.availability.index'))->assertOk()->assertSee('未連携');
        Http::assertNothingSent();
    }

    public function test_demo_seeder_does_not_store_real_tokens_or_link_other_coach(): void
    {
        Http::fake();
        $coach = User::factory()->coach()->create(['email' => 'coach@certify-lms.test']);
        $demo = User::factory()->coach()->create(['email' => 'coach2@certify-lms.test']);
        $this->seed(GoogleCalendarCredentialSeeder::class);

        $this->assertNull($coach->googleCredential()->first());
        $credential = $demo->googleCredential()->firstOrFail();
        $this->assertTrue($credential->is_demo);
        $this->assertNull($credential->access_token);
        $this->assertNull($credential->refresh_token);
        $this->actingAs($demo)->get(route('settings.availability.index'))->assertOk()->assertSee('連携中（デモ）');
        Http::assertNothingSent();
    }

    public function test_expired_oauth_state_is_rejected(): void
    {
        Http::fake();
        $coach = User::factory()->coach()->create();
        $query = $this->begin($coach);
        $this->travel(11)->minutes();
        $this->get(route('settings.google-calendar.callback', ['state' => $query['state'], 'code' => 'test-code']))
            ->assertForbidden();
        $this->assertDatabaseCount('google_calendar_credentials', 0);
        Http::assertNothingSent();
    }
}
