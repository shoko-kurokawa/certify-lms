<?php

declare(strict_types=1);

namespace Tests\Feature\ExternalApi;

use App\Enums\MeetingStatus;
use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use App\Services\GoogleCalendarService;
use App\Services\MeetingQuotaService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('external-api')]
class GoogleCalendarConsumerTest extends TestCase
{
    use RefreshDatabase;

    public function test_availability_booking_and_cancellation_use_calendar_operation_stubs(): void
    {
        Mail::fake();
        $certification = Certification::factory()->published()->create();
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 2]);
        $coach = User::factory()->coach()->inProgress()->create(['meeting_url' => 'https://meet.example.test/stub']);
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => User::factory()->admin()->create()->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '12:00:00')->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();
        $slot = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0);
        $transactionLevel = DB::transactionLevel();

        // Google HTTP の形式を意識せず、Service の操作単位をスタブ化して利用側を検証する。
        // 時間帯の境界判定 (overlaps) は実装をそのまま利用する。
        $this->partialMock(GoogleCalendarService::class, function (MockInterface $mock) use ($coach, $student, $slot, $transactionLevel) {
            $mock->shouldReceive('busyPeriods')->once()
                ->withArgs(fn (User $user, CarbonInterface $from, CarbonInterface $to) => $user->id === $coach->id
                    && $from->isSameDay($slot) && $to->equalTo($from->copy()->addDay()))
                ->andReturn([[
                    'start' => CarbonImmutable::instance($slot),
                    'end' => CarbonImmutable::instance($slot->copy()->addHour()),
                ]]);
            $mock->shouldReceive('availableCoaches')->once()
                ->withArgs(fn (Collection $candidates, CarbonInterface $start) => $candidates->pluck('id')->all() === [$coach->id]
                    && $start->equalTo($slot->copy()->subHour()))
                ->andReturn(collect([$coach]));
            $mock->shouldReceive('meetingReserved')->once()
                ->andReturnUsing(function (Meeting $meeting) use ($student, $transactionLevel): void {
                    $this->assertSame($transactionLevel, DB::transactionLevel());
                    $this->assertSame(MeetingStatus::Reserved, $meeting->fresh()->status);
                    $this->assertSame(1, app(MeetingQuotaService::class)->remaining($student));
                });
            $mock->shouldReceive('meetingCanceled')->once()
                ->andReturnUsing(function (Meeting $meeting) use ($student, $transactionLevel): void {
                    $this->assertSame($transactionLevel, DB::transactionLevel());
                    $this->assertSame(MeetingStatus::Canceled, $meeting->fresh()->status);
                    $this->assertSame(2, app(MeetingQuotaService::class)->remaining($student));
                });
        });

        $response = $this->actingAs($student)
            ->getJson(route('meetings.availability', $enrollment).'?date='.$slot->toDateString())->assertOk();
        $this->assertSame(['09:00', '11:00'], collect($response->json('slots'))
            ->map(fn (array $item) => Carbon::parse($item['slot_start'])->format('H:i'))->all());

        $this->post(route('meetings.store', $enrollment), [
            'scheduled_at' => $slot->copy()->subHour()->format('Y-m-d\TH:i:s'),
            'topic' => 'スタブ予約',
        ])->assertRedirect();
        $meeting = Meeting::query()->where('enrollment_id', $enrollment->id)->sole();
        $this->assertSame(MeetingStatus::Reserved, $meeting->status);
        $this->assertSame($coach->id, $meeting->coach_id);

        $this->post(route('meetings.cancel', $meeting))->assertRedirect(route('meetings.show', $meeting));
        $this->assertSame(MeetingStatus::Canceled, $meeting->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_settings_controller_uses_authorization_and_connect_stubs_then_disconnects_locally(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $this->partialMock(GoogleCalendarService::class, function (MockInterface $mock) use ($coach) {
            $mock->shouldReceive('configured')->once()->andReturn(true);
            $mock->shouldReceive('authorizationUrl')->once()
                ->withArgs(fn (string $state, string $verifier) => strlen($state) === 64 && strlen($verifier) === 64)
                ->andReturn('https://accounts.google.com/o/oauth2/v2/auth?fixture=1');
            $mock->shouldReceive('connect')->once()
                ->withArgs(fn (User $user, string $code, string $verifier) => $user->id === $coach->id
                    && $code === 'fixture-code' && strlen($verifier) === 64)
                ->andReturnUsing(function (User $user): void {
                    $user->googleCredential()->create([
                        'calendar_id' => 'stub@example.test',
                        'access_token' => 'stub-access',
                        'refresh_token' => 'stub-refresh',
                        'expires_at' => now()->addHour(),
                        'connected_at' => now(),
                    ]);
                });
        });

        $this->actingAs($coach)->get(route('settings.google-calendar.redirect'))
            ->assertRedirect('https://accounts.google.com/o/oauth2/v2/auth?fixture=1');
        $state = session('google_calendar_oauth.state');
        $this->assertIsString($state);
        $this->get(route('settings.google-calendar.callback', ['state' => $state, 'code' => 'fixture-code']))
            ->assertRedirect(route('settings.availability.index'))->assertSessionHas('success');
        $this->assertSame('stub@example.test', $coach->googleCredential()->firstOrFail()->calendar_id);

        $this->delete(route('settings.google-calendar.destroy'))
            ->assertRedirect(route('settings.availability.index'))->assertSessionHas('success');
        $this->assertNull($coach->googleCredential()->first());
        Http::assertNothingSent();
    }
}
