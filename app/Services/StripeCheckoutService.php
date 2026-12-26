<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

final class StripeCheckoutService
{
    public function configured(): bool
    {
        return filled(config('services.stripe.secret')) && filled(config('services.stripe.webhook_secret'));
    }

    /**
     * Stripe-hosted Checkout へ委譲。API 失敗時も面談回数には触れない。
     * 通信切断など結果が不明な場合は pending を維持し、署名済 Webhook による確定を許す。
     */
    public function create(Payment $payment): ?string
    {
        try {
            $response = Http::asForm()
                ->withToken((string) config('services.stripe.secret'))
                ->withHeaders(['Idempotency-Key' => 'meeting-pack-'.$payment->id])
                ->withOptions(['allow_redirects' => false])
                ->connectTimeout(5)->timeout(15)
                ->post('https://api.stripe.com/v1/checkout/sessions', [
                    'mode' => 'payment',
                    'line_items' => [[
                        'price_data' => [
                            'currency' => 'jpy',
                            'unit_amount' => $payment->amount,
                            'product_data' => ['name' => $payment->pack_name],
                        ],
                        'quantity' => 1,
                    ]],
                    'adaptive_pricing' => ['enabled' => 'false'],
                    'client_reference_id' => $payment->id,
                    'metadata' => ['payment_id' => $payment->id],
                    'success_url' => route('meeting-quota.success').'?session_id={CHECKOUT_SESSION_ID}',
                    'cancel_url' => route('dashboard.index'),
                ]);
        } catch (ConnectionException $e) {
            Log::warning('Stripe Checkout connection failed', ['payment_id' => $payment->id]);

            return null;
        }

        if (! $response->successful()) {
            // 確定的なリクエスト拒否のみ失敗とし、タイムアウト・一時エラーは pending のまま。
            if (in_array($response->status(), [400, 401, 403, 404, 422], true)) {
                Payment::query()->whereKey($payment->id)
                    ->where('status', PaymentStatus::Pending->value)
                    ->whereNull('stripe_checkout_session_id')
                    ->update(['status' => PaymentStatus::Failed->value]);
            }

            Log::warning('Stripe Checkout request failed', ['payment_id' => $payment->id, 'http_status' => $response->status()]);

            return null;
        }

        $id = $response->json('id');
        $url = $response->json('url');
        if (! self::validSessionId($id) || ! is_string($url)
            || parse_url($url, PHP_URL_SCHEME) !== 'https'
            || parse_url($url, PHP_URL_HOST) !== 'checkout.stripe.com') {
            Log::warning('Stripe Checkout returned an invalid session', ['payment_id' => $payment->id]);

            return null;
        }

        return DB::transaction(function () use ($payment, $id, $url) {
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($locked->stripe_checkout_session_id !== null && $locked->stripe_checkout_session_id !== $id) {
                return null;
            }

            $locked->update(['stripe_checkout_session_id' => $id]);

            return $url;
        });
    }

    public static function validSessionId(mixed $id): bool
    {
        return is_string($id) && strlen($id) <= 255 && preg_match('/^cs_(test|live)_[A-Za-z0-9_]+$/D', $id) === 1;
    }
}
