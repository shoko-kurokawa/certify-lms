<?php

declare(strict_types=1);

namespace App\UseCases\MeetingQuota;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\PaymentStatus;
use App\Models\MeetingQuotaTransaction;
use App\Models\Payment;
use App\Models\User;
use App\Services\StripeCheckoutService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class ProcessStripeWebhookAction
{
    /**
     * 呼び出し元で署名検証済みの snapshot イベントのみ処理する。
     * 不明なイベント・他のシステムの決済は無視し、既知の決済との矛盾は 422 とする。
     */
    public function __invoke(array $event): bool
    {
        $type = $event['type'] ?? null;
        if (! in_array($type, [
            'checkout.session.completed',
            'checkout.session.async_payment_succeeded',
            'checkout.session.async_payment_failed',
            'checkout.session.expired',
        ], true)) {
            return true;
        }

        $session = $event['data']['object'] ?? null;
        if (! is_array($session) || ($session['object'] ?? null) !== 'checkout.session'
            || ! StripeCheckoutService::validSessionId($session['id'] ?? null)) {
            return false;
        }

        $id = $session['metadata']['payment_id'] ?? null;
        if (! is_string($id) || strlen($id) !== 26) {
            return true;
        }

        return DB::transaction(function () use ($id, $session, $type) {
            $payment = Payment::query()->whereKey($id)->lockForUpdate()->first();
            if ($payment === null) {
                return true;
            }

            $matching = ($session['client_reference_id'] ?? null) === $payment->id
                && ($session['mode'] ?? null) === 'payment'
                && ($session['currency'] ?? null) === $payment->currency
                && ($session['amount_total'] ?? null) === $payment->amount
                && ($payment->stripe_checkout_session_id === null || $payment->stripe_checkout_session_id === $session['id'])
                && ! str_starts_with((string) $payment->stripe_checkout_session_id, 'cs_test_demo_');

            if (! $matching) {
                Log::warning('Stripe payment snapshot mismatch', ['payment_id' => $payment->id]);

                return false;
            }

            // 後から到着した failed/expired や同じ/別イベント ID の再送では完了を取り消さない。
            if ($payment->status === PaymentStatus::Completed) {
                return true;
            }

            $payment->stripe_checkout_session_id = $session['id'];
            $paid = ($session['payment_status'] ?? null) === 'paid';
            $noPaymentRequired = ($session['payment_status'] ?? null) === 'no_payment_required' && $payment->amount === 0;

            if (($type === 'checkout.session.completed' && ($paid || $noPaymentRequired))
                || ($type === 'checkout.session.async_payment_succeeded' && $paid)) {
                $intent = $session['payment_intent'] ?? null;
                if ($intent !== null && (! is_string($intent) || strlen($intent) > 255 || ! str_starts_with($intent, 'pi_'))) {
                    return false;
                }

                // 決済開始後の卒業・退会・ソフトデリートでも、既に支払われた分は台帳に記録する。
                User::withTrashed()->whereKey($payment->user_id)->lockForUpdate()->firstOrFail();

                $payment->stripe_payment_intent_id = $intent;
                $payment->status = PaymentStatus::Completed;
                $payment->paid_at = now();
                $payment->save();

                MeetingQuotaTransaction::create([
                    'user_id' => $payment->user_id,
                    'type' => MeetingQuotaTransactionType::Purchased,
                    'amount' => $payment->quantity,
                    'related_payment_id' => $payment->id,
                    'note' => $payment->pack_name,
                    'occurred_at' => $payment->paid_at,
                ]);

                return true;
            }

            if ($type === 'checkout.session.async_payment_failed' && $payment->status !== PaymentStatus::Expired) {
                $payment->status = PaymentStatus::Failed;
            } elseif ($type === 'checkout.session.expired' && $payment->status !== PaymentStatus::Failed) {
                $payment->status = PaymentStatus::Expired;
            }
            // completed でも unpaid の場合は保留。すでに失敗/期限切れなら保留には戻さない。
            $payment->save();

            return true;
        }, 3);
    }
}
