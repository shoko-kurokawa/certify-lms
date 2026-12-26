<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\MeetingStatus;
use App\Models\GoogleCalendarCredential;
use App\Models\Meeting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Google Calendar の OAuth・空き枠照会・予定登録を集約する。
 * 連携できない場合は LMS の面談処理を妨げない。認証情報や予定内容をログに出さない。
 */
class GoogleCalendarService
{
    public const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public const API_URL = 'https://www.googleapis.com/calendar/v3';

    private const SCOPES = [
        'https://www.googleapis.com/auth/calendar.freebusy',
        'https://www.googleapis.com/auth/calendar.events.owned',
        'https://www.googleapis.com/auth/calendar.calendars.readonly',
    ];

    public function configured(): bool
    {
        return filled(config('services.google_calendar.client_id'))
            && filled(config('services.google_calendar.client_secret'))
            && filled(config('services.google_calendar.redirect_uri'));
    }

    public function authorizationUrl(string $state, string $verifier): string
    {
        return self::AUTH_URL.'?'.http_build_query([
            'client_id' => config('services.google_calendar.client_id'),
            'redirect_uri' => config('services.google_calendar.redirect_uri'),
            'response_type' => 'code',
            'scope' => implode(' ', self::SCOPES),
            'access_type' => 'offline',
            'prompt' => 'consent select_account',
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** 認可コードの交換・primary の実 ID の取得に成功した場合のみ連携を保存する。 */
    public function connect(User $coach, string $code, string $verifier): void
    {
        if (! $this->configured()) {
            throw new RuntimeException('Google Calendar OAuth is not configured.');
        }

        $token = $this->requestToken([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => config('services.google_calendar.redirect_uri'),
            'code_verifier' => $verifier,
        ]);

        if (isset($token['scope']) && (! is_string($token['scope'])
            || array_diff(self::SCOPES, explode(' ', $token['scope'])) !== [])) {
            throw new RuntimeException('Google Calendar permissions were not fully granted.');
        }

        $calendarId = $this->http()->withToken($token['access_token'])
            ->get(self::API_URL.'/calendars/primary')->throw()->json('id');

        if (! is_string($calendarId) || $calendarId === '' || $calendarId === 'primary') {
            throw new RuntimeException('Primary calendar ID was not returned.');
        }

        // Google が refresh_token を返さない場合、同一カレンダーの旧 token のみ再利用可。
        $previous = $coach->googleCredential()->first();
        $refresh = $token['refresh_token'] ?? null;
        if (! is_string($refresh) || $refresh === '') {
            $refresh = $previous?->calendar_id === $calendarId ? $previous->refresh_token : null;
        }
        if (! is_string($refresh) || $refresh === '') {
            throw new RuntimeException('Google did not return an offline refresh token.');
        }

        $coach->googleCredential()->updateOrCreate(['user_id' => $coach->id], [
            'calendar_id' => $calendarId,
            'access_token' => $token['access_token'],
            'refresh_token' => $refresh,
            'expires_at' => now()->addSeconds((int) $token['expires_in']),
            'connected_at' => now(),
            'requires_reconnect' => false,
            'is_demo' => false,
        ]);
    }

    /** @return array<int, array{start: CarbonImmutable, end: CarbonImmutable}> */
    public function busyPeriods(User $coach, CarbonInterface $start, CarbonInterface $end): array
    {
        try {
            $credential = $coach->googleCredential;
            if ($credential === null || $credential->is_demo) {
                return [];
            }

            $body = $this->authenticatedRequest($credential, fn (PendingRequest $http) => $http->post(self::API_URL.'/freeBusy', [
                    'timeMin' => $start->toRfc3339String(),
                    'timeMax' => $end->toRfc3339String(),
                    'items' => [['id' => $credential->calendar_id]],
                ]))->throw()->json();

            $calendar = $body['calendars'][$credential->calendar_id] ?? null;
            if (! is_array($calendar) || ! empty($calendar['errors']) || ! is_array($calendar['busy'] ?? null)) {
                throw new RuntimeException('Google Calendar free/busy response was incomplete.');
            }

            return array_map(function (array $item): array {
                if (! is_string($item['start'] ?? null) || ! is_string($item['end'] ?? null)) {
                    throw new RuntimeException('Invalid Google Calendar busy period.');
                }

                return [
                    'start' => CarbonImmutable::parse($item['start']),
                    'end' => CarbonImmutable::parse($item['end']),
                ];
            }, $calendar['busy']);
        } catch (Throwable $e) {
            $this->logFailure('freebusy', $coach->id, $e);

            return [];
        }
    }

    /** 開始・終了が接するだけなら重複としない。終日予定も freeBusy の区間で判定する。 */
    public function overlaps(array $busy, CarbonInterface $start, CarbonInterface $end): bool
    {
        foreach ($busy as $period) {
            if ($period['start']->lt($end) && $period['end']->gt($start)) {
                return true;
            }
        }

        return false;
    }

    /** @param Collection<int, User> $coaches */
    public function availableCoaches(Collection $coaches, CarbonInterface $start): Collection
    {
        $end = $start->copy()->addHour();

        return $coaches->filter(fn (User $coach) => ! $this->overlaps(
            $this->busyPeriods($coach, $start, $end), $start, $end,
        ))->values();
    }

    /** 予約・残数消費の DB 確定後に呼び出す。例外を HTTP 操作へ伝播させない。 */
    public function meetingReserved(Meeting $meeting): void
    {
        try {
            $meeting->refresh();
            if ($meeting->status !== MeetingStatus::Reserved || $meeting->google_event_id !== null) {
                return;
            }

            $credential = $meeting->coach?->googleCredential;
            if ($credential === null || $credential->is_demo) {
                return;
            }

            $url = $meeting->meeting_url_snapshot;
            $body = [
                'summary' => $meeting->student->name.' / '.$meeting->enrollment->certification->name,
                'description' => "相談内容：".$meeting->topic."\n面談URL：".($url ?: '未設定'),
                'start' => ['dateTime' => $meeting->scheduled_at->toRfc3339String()],
                'end' => ['dateTime' => $meeting->scheduled_at->copy()->addHour()->toRfc3339String()],
                'visibility' => 'private',
            ];
            if (filled($url)) {
                $body['location'] = $url;
            }

            $eventId = $this->authenticatedRequest($credential, fn (PendingRequest $http) => $http
                ->post($this->eventUrl($credential->calendar_id).'?sendUpdates=none', $body))
                ->throw()->json('id');

            if (! is_string($eventId) || $eventId === '') {
                throw new RuntimeException('Google Calendar event ID was not returned.');
            }

            $meeting->update(['google_calendar_id' => $credential->calendar_id, 'google_event_id' => $eventId]);

            // 登録 API 応答までに別リクエストでキャンセルされていた場合も削除を試みる。
            if ($meeting->fresh()->status === MeetingStatus::Canceled) {
                $this->meetingCanceled($meeting);
            }
        } catch (Throwable $e) {
            $this->logFailure('insert', $meeting->coach_id, $e, $meeting->id);
        }
    }

    public function meetingCanceled(Meeting $meeting): void
    {
        try {
            $meeting->refresh();
            if ($meeting->status !== MeetingStatus::Canceled || ! $meeting->google_event_id || ! $meeting->google_calendar_id) {
                return;
            }

            $credential = $meeting->coach?->googleCredential;
            // 解除済み・別 Google アカウントへ再連携した場合、旧アカウントの予定には触れない。
            if ($credential === null || $credential->is_demo || $credential->calendar_id !== $meeting->google_calendar_id) {
                return;
            }

            $response = $this->authenticatedRequest($credential, fn (PendingRequest $http) => $http
                ->delete($this->eventUrl($meeting->google_calendar_id).'/'.rawurlencode($meeting->google_event_id).'?sendUpdates=none'));

            if (! in_array($response->status(), [404, 410], true)) {
                $response->throw();
            }
            // 予定識別子は履歴として保持する。
        } catch (Throwable $e) {
            $this->logFailure('delete', $meeting->coach_id, $e, $meeting->id);
        }
    }

    private function eventUrl(string $calendarId): string
    {
        return self::API_URL.'/calendars/'.rawurlencode($calendarId).'/events';
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->connectTimeout(3)->timeout(5);
    }

    private function requestToken(array $parameters): array
    {
        $token = $this->http()->asForm()->post(self::TOKEN_URL, $parameters + [
            'client_id' => config('services.google_calendar.client_id'),
            'client_secret' => config('services.google_calendar.client_secret'),
        ])->throw()->json();

        if (! is_array($token) || ! is_string($token['access_token'] ?? null) || $token['access_token'] === ''
            || ! is_numeric($token['expires_in'] ?? null) || (int) $token['expires_in'] <= 0) {
            throw new RuntimeException('Invalid Google token response.');
        }

        return $token;
    }

    /** 有効期限内でも 401 が返った場合は、一度だけ更新して再照会する。 */
    private function authenticatedRequest(GoogleCalendarCredential $credential, callable $request): Response
    {
        $response = $request($this->http()->withToken($this->accessToken($credential)));
        if ($response->status() === 401) {
            $response = $request($this->http()->withToken($this->accessToken($credential, forceRefresh: true)));
            if ($response->status() === 401) {
                $credential->update(['requires_reconnect' => true]);
            }
        }

        return $response;
    }

    private function accessToken(GoogleCalendarCredential $credential, bool $forceRefresh = false): string
    {
        if (! $this->configured()) {
            throw new RuntimeException('Google Calendar OAuth is not configured.');
        }

        if (! $forceRefresh && filled($credential->access_token) && $credential->expires_at?->gt(now()->addMinute())) {
            return $credential->access_token;
        }

        try {
            if (! filled($credential->refresh_token)) {
                throw new RuntimeException('Google refresh token is missing.');
            }
            $token = $this->requestToken([
                'grant_type' => 'refresh_token',
                'refresh_token' => $credential->refresh_token,
            ]);
            $credential->update([
                'access_token' => $token['access_token'],
                'refresh_token' => filled($token['refresh_token'] ?? null) ? $token['refresh_token'] : $credential->refresh_token,
                'expires_at' => now()->addSeconds((int) $token['expires_in']),
                'requires_reconnect' => false,
            ]);

            return $token['access_token'];
        } catch (Throwable $e) {
            $credential->update(['requires_reconnect' => true]);

            throw $e;
        }
    }

    private function logFailure(string $operation, string $coachId, Throwable $e, ?string $meetingId = null): void
    {
        Log::warning('Google カレンダー連携に失敗しました。LMS 内の処理を継続します。', [
            'operation' => $operation,
            'coach_id' => $coachId,
            'meeting_id' => $meetingId,
            'exception' => $e::class,
            'http_status' => $e instanceof RequestException ? $e->response->status() : null,
        ]);
    }
}
