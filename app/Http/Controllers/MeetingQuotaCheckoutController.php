<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\MeetingPack;
use App\Models\Payment;
use App\Models\User;
use App\Services\StripeCheckoutService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class MeetingQuotaCheckoutController extends Controller
{
    public function select(Request $request, StripeCheckoutService $stripe): View
    {
        $this->ensureEligible($request->user());

        return view('meeting-quota.checkout-select', [
            'plans' => MeetingPack::query()->published()->ordered()->get(),
            'stripeConfigured' => $stripe->configured(),
        ]);
    }

    public function create(Request $request, StripeCheckoutService $stripe): RedirectResponse
    {
        $this->ensureEligible($request->user());
        $validated = $request->validate(['meeting_pack_id' => ['required', 'string', 'size:26']]);

        // 公開状態を DB 上で再確認し、購入時点のマスタ値をサーバー側で確定する。
        $payment = DB::transaction(function () use ($request, $stripe, $validated) {
            $user = User::query()->whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $this->ensureEligible($user);
            $pack = MeetingPack::query()->published()->whereKey($validated['meeting_pack_id'])
                ->lockForUpdate()->firstOrFail();
            abort_unless($pack->meeting_count > 0, 422);

            if (! $stripe->configured()) {
                return null;
            }

            return Payment::create([
                'user_id' => $user->id,
                'meeting_pack_id' => $pack->id,
                'pack_name' => $pack->name,
                'quantity' => $pack->meeting_count,
                'amount' => $pack->price,
                'currency' => 'jpy',
                'status' => PaymentStatus::Pending,
            ]);
        });

        if ($payment === null) {
            return redirect()->route('meeting-quota.checkout.select')
                ->with('error', '決済サービスが未設定です。管理者へお問い合わせください。');
        }

        $url = $stripe->create($payment);

        return $url !== null
            ? redirect()->away($url)
            : redirect()->route('meeting-quota.checkout.select')
                ->with('error', '決済画面を開始できませんでした。購入履歴をご確認ください。');
    }

    public function success(Request $request): View
    {
        $this->ensureEligible($request->user());
        $sessionId = $request->query('session_id');
        abort_unless(StripeCheckoutService::validSessionId($sessionId), 404);

        // 表示専用: GET やリロードから決済確定・付与を行わない。
        $payment = Payment::query()->where('user_id', $request->user()->id)
            ->where('stripe_checkout_session_id', $sessionId)->firstOrFail();

        return view('meeting-quota.success', ['payment' => $payment]);
    }

    private function ensureEligible(User $user): void
    {
        abort_unless($user->role === UserRole::Student && $user->status === UserStatus::InProgress, 403);
    }
}
