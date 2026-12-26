<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\UseCases\MeetingQuota\ProcessStripeWebhookAction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use UnexpectedValueException;

class StripeWebhookController extends Controller
{
    public function __invoke(Request $request, ProcessStripeWebhookAction $process): JsonResponse
    {
        $secret = config('services.stripe.webhook_secret');
        if (! is_string($secret) || trim($secret) === '') {
            return response()->json(['message' => 'Webhook is not configured.'], 503);
        }

        try {
            $event = Webhook::constructEvent($request->getContent(), (string) $request->header('Stripe-Signature'), $secret);
        } catch (UnexpectedValueException | SignatureVerificationException $e) {
            return response()->json(['message' => 'Invalid webhook.'], 400);
        }

        if (! $process($event->toArray())) {
            return response()->json(['message' => 'Invalid session.'], 422);
        }

        return response()->json(['received' => true]);
    }
}
