<?php

declare(strict_types=1);

namespace Tests\Support;

/** Stripe SDK に渡す実際の署名を、テスト専用の秘密値と raw body から生成する。通信は行わない。 */
final class StripeWebhookSignature
{
    public static function make(string $payload, string $secret, ?int $timestamp = null): string
    {
        $timestamp ??= time();

        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
    }
}
