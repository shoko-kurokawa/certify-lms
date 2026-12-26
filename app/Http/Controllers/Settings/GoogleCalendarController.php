<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Services\GoogleCalendarService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class GoogleCalendarController extends Controller
{
    private const SESSION_KEY = 'google_calendar_oauth';

    public function redirect(Request $request, GoogleCalendarService $calendar): RedirectResponse
    {
        if (! $calendar->configured()) {
            return redirect()->route('settings.availability.index')
                ->with('error', 'Google カレンダー連携の環境設定がされていません。');
        }

        $state = Str::random(64);
        $verifier = Str::random(64);
        $request->session()->put(self::SESSION_KEY, [
            'state' => $state,
            'verifier' => $verifier,
            'user_id' => $request->user()->id,
            'expires_at' => now()->addMinutes(10)->timestamp,
        ]);

        return redirect()->away($calendar->authorizationUrl($state, $verifier));
    }

    public function callback(Request $request, GoogleCalendarService $calendar): RedirectResponse
    {
        // 一度使った state は破棄し、開始したコーチ本人のセッションのみ許可する。
        $pending = $request->session()->pull(self::SESSION_KEY);
        $state = $request->query('state');
        abort_unless(is_array($pending)
            && is_string($state)
            && is_string($pending['state'] ?? null)
            && hash_equals($pending['state'], $state)
            && ($pending['user_id'] ?? null) === $request->user()->id
            && ($pending['expires_at'] ?? 0) >= now()->timestamp
            && is_string($pending['verifier'] ?? null), 403);

        $code = $request->query('code');
        if ($request->query('error') !== null || ! is_string($code) || $code === '') {
            return redirect()->route('settings.availability.index')->with('error', 'Google カレンダー連携が許可されませんでした。');
        }

        try {
            $calendar->connect($request->user(), $code, $pending['verifier']);
        } catch (Throwable $e) {
            Log::warning('Google カレンダーの認可に失敗しました。', [
                'coach_id' => $request->user()->id,
                'exception' => $e::class,
            ]);

            return redirect()->route('settings.availability.index')->with('error', 'Google カレンダー連携に失敗しました。再度お試しください。');
        }

        return redirect()->route('settings.availability.index')->with('success', 'Google カレンダーと連携しました。');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $request->session()->forget(self::SESSION_KEY);
        $request->user()->googleCredential()->delete();

        return redirect()->route('settings.availability.index')->with('success', 'Google カレンダー連携を解除しました。');
    }
}
