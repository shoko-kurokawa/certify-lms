<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingQuota;

use App\Enums\MeetingPackStatus;
use App\Enums\MeetingQuotaTransactionType;
use App\Enums\PaymentStatus;
use App\Enums\UserStatus;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\MeetingPack;
use App\Models\MeetingQuotaTransaction;
use App\Models\Payment;
use App\Models\User;
use App\Services\MeetingQuotaService;
use Database\Seeders\PaymentDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\StripeWebhookSignature;
use Tests\TestCase;

#[Group('external-api')]
class StripeWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_local_test_fixture';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['services.stripe.webhook_secret' => self::SECRET]);
        Http::preventStrayRequests();
    }

    private function payment(array $overrides = []): Payment
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 0]);
        $pack = MeetingPack::factory()->published()->withCount(5)->withPrice(12000)->create();

        return Payment::create(array_replace([
            'user_id' => $student->id,
            'meeting_pack_id' => $pack->id,
            'pack_name' => $pack->name,
            'quantity' => $pack->meeting_count,
            'amount' => $pack->price,
            'currency' => 'jpy',
            'status' => PaymentStatus::Pending,
            'stripe_checkout_session_id' => 'cs_test_'.str_replace('-', '', fake()->uuid()),
        ], $overrides));
    }

    private function payload(Payment $payment, string $type = 'checkout.session.completed', array $session = []): string
    {
        return json_encode([
            'id' => 'evt_'.str_replace('-', '', fake()->uuid()),
            'object' => 'event',
            'type' => $type,
            'data' => ['object' => array_replace([
                'object' => 'checkout.session',
                'id' => $payment->stripe_checkout_session_id ?? 'cs_test_recovered',
                'mode' => 'payment',
                'amount_total' => $payment->amount,
                'currency' => 'jpy',
                'payment_status' => 'paid',
                'metadata' => ['payment_id' => $payment->id],
                'client_reference_id' => $payment->id,
                'payment_intent' => 'pi_'.str_replace('-', '', fake()->uuid()),
            ], $session)],
        ], JSON_THROW_ON_ERROR);
    }

    private function signature(string $payload, ?int $timestamp = null): string
    {
        return StripeWebhookSignature::make($payload, self::SECRET, $timestamp);
    }

    private function deliver(string $payload, ?string $signature = null): TestResponse
    {
        return $this->call('POST', route('webhooks.stripe'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $signature ?? $this->signature($payload),
        ], $payload);
    }

    private function remaining(Payment $payment): int
    {
        return app(MeetingQuotaService::class)->remaining($payment->user()->firstOrFail());
    }

    public function test_valid_completed_webhook_grants_once_even_if_same_or_different_event_is_replayed(): void
    {
        $payment = $this->payment();
        $payload = $this->payload($payment);

        // Stripe からの呼び出しはログインも CSRF トークンも不要（署名必須）。
        $this->deliver($payload)->assertOk();
        $this->deliver($payload)->assertOk();
        $event = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        $event['id'] = 'evt_retry_with_different_id';
        $this->deliver(json_encode($event, JSON_THROW_ON_ERROR))->assertOk();

        $payment->refresh();
        $this->assertSame(PaymentStatus::Completed, $payment->status);
        $this->assertNotNull($payment->paid_at);
        $this->assertNotNull($payment->stripe_payment_intent_id);
        $this->assertDatabaseHas('meeting_quota_transactions', [
            'user_id' => $payment->user_id,
            'type' => MeetingQuotaTransactionType::Purchased->value,
            'amount' => 5,
            'related_payment_id' => $payment->id,
        ]);
        $this->assertSame(1, MeetingQuotaTransaction::query()->where('related_payment_id', $payment->id)->count());
        $this->assertSame(5, $this->remaining($payment));
        $this->assertSame(0, $payment->user()->first()->max_meetings);

        $this->actingAs($payment->user)->get(route('meeting-quota.success', ['session_id' => $payment->stripe_checkout_session_id]))
            ->assertOk()->assertSee('お支払いが完了しました');
        $this->get(route('meeting-quota.history'))->assertOk()->assertSee('決済完了');
    }

    public function test_completed_purchase_is_reflected_in_dashboard_and_booking_views(): void
    {
        $payment = $this->payment();
        $student = $payment->user;
        $enrollment = Enrollment::factory()->for($student, 'user')
            ->for(Certification::factory()->published())->learning()->create();

        $this->actingAs($student)->get(route('dashboard.index'))->assertOk()
            ->assertViewHas('viewModel', fn ($vm) => $vm->planInfo?->meetingsRemaining === 0);
        $this->get(route('meetings.create', $enrollment))->assertOk()->assertViewHas('meetingsRemaining', 0);

        $this->deliver($this->payload($payment))->assertOk();

        $this->get(route('dashboard.index'))->assertOk()
            ->assertViewHas('viewModel', fn ($vm) => $vm->planInfo?->meetingsRemaining === 5);
        $this->get(route('meetings.create', $enrollment))->assertOk()->assertViewHas('meetingsRemaining', 5);
    }

    public function test_missing_bad_tampered_or_stale_signature_is_rejected(): void
    {
        $payment = $this->payment();
        $payload = $this->payload($payment);

        $this->deliver($payload, '')->assertStatus(400);
        $this->deliver($payload, 't='.time().',v1=invalid')->assertStatus(400);
        $this->deliver($payload.' ', $this->signature($payload))->assertStatus(400);
        $this->deliver($payload, $this->signature($payload, time() - 600))->assertStatus(400);
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(0, $this->remaining($payment));
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
    }

    public function test_absent_header_wrong_secret_and_signed_malformed_body_do_not_grant(): void
    {
        $payment = $this->payment();
        $payload = $this->payload($payment);

        $this->call('POST', route('webhooks.stripe'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $payload)->assertStatus(400);
        $this->deliver($payload, StripeWebhookSignature::make($payload, 'whsec_wrong_test_secret'))->assertStatus(400);
        $malformed = '{"object":';
        $this->deliver($malformed, $this->signature($malformed))->assertStatus(400);

        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(0, $this->remaining($payment));
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
        Http::assertNothingSent();
    }

    public function test_missing_webhook_secret_never_grants(): void
    {
        $payment = $this->payment();
        config(['services.stripe.webhook_secret' => '']);
        $this->deliver($this->payload($payment))->assertStatus(503);
        $this->assertSame(0, $this->remaining($payment));
    }

    public function test_amount_currency_reference_mode_and_session_mismatch_are_rejected(): void
    {
        $payment = $this->payment();
        foreach ([
            ['amount_total' => 1],
            ['currency' => 'usd'],
            ['client_reference_id' => 'wrong'],
            ['mode' => 'subscription'],
            ['id' => 'cs_test_wrong'],
        ] as $changes) {
            $this->deliver($this->payload($payment, session: $changes))->assertStatus(422);
        }
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(0, $this->remaining($payment));
    }

    public function test_unrelated_event_and_unknown_purchase_are_ignored(): void
    {
        $payment = $this->payment();
        $this->deliver($this->payload($payment, 'payment_intent.succeeded'))->assertOk();
        $this->deliver($this->payload($payment, session: ['metadata' => []]))->assertOk();
        $this->deliver($this->payload($payment, session: ['metadata' => ['payment_id' => (string) Str::ulid()]]))->assertOk();
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(0, $this->remaining($payment));
    }

    public function test_unpaid_checkout_waits_for_async_succeeded_event(): void
    {
        $payment = $this->payment();
        $this->deliver($this->payload($payment, session: ['payment_status' => 'unpaid']))->assertOk();
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(0, $this->remaining($payment));

        $this->deliver($this->payload($payment, 'checkout.session.async_payment_succeeded'))->assertOk();
        $this->assertSame(PaymentStatus::Completed, $payment->fresh()->status);
        $this->assertSame(5, $this->remaining($payment));
    }

    public function test_failure_expiration_and_unpaid_events_do_not_grant_and_do_not_overwrite_completed(): void
    {
        foreach ([
            'checkout.session.expired' => PaymentStatus::Expired,
            'checkout.session.async_payment_failed' => PaymentStatus::Failed,
        ] as $event => $status) {
            $payment = $this->payment();
            $this->deliver($this->payload($payment, $event, ['payment_status' => 'unpaid']))->assertOk();
            $this->assertSame($status, $payment->fresh()->status);
            $this->assertSame(0, $this->remaining($payment));

            // 順序が逆転した署名済み成功イベントも受け取れる。
            $this->deliver($this->payload($payment))->assertOk();
            $this->deliver($this->payload($payment, $event, ['payment_status' => 'unpaid']))->assertOk();
            $this->assertSame(PaymentStatus::Completed, $payment->fresh()->status);
            $this->assertSame(5, $this->remaining($payment));
        }
    }

    public function test_free_checkout_grants_only_if_snapshot_price_is_zero(): void
    {
        $zero = $this->payment(['amount' => 0]);
        $paid = $this->payment();
        foreach ([$zero, $paid] as $payment) {
            $this->deliver($this->payload($payment, session: [
                'payment_status' => 'no_payment_required',
                'payment_intent' => null,
            ]))->assertOk();
        }
        $this->assertSame(PaymentStatus::Completed, $zero->fresh()->status);
        $this->assertSame(5, $this->remaining($zero));
        $this->assertSame(PaymentStatus::Pending, $paid->fresh()->status);
        $this->assertSame(0, $this->remaining($paid));
    }

    public function test_purchase_snapshot_is_preserved_and_payment_can_complete_after_student_graduation(): void
    {
        $payment = $this->payment();
        $name = $payment->pack_name;
        $payment->meetingPack->update(['name' => '新名称', 'meeting_count' => 10, 'price' => 25000, 'status' => MeetingPackStatus::Archived]);
        $payment->user->update(['status' => UserStatus::Graduated]);

        $this->deliver($this->payload($payment))->assertOk();
        $this->assertSame($name, $payment->fresh()->pack_name);
        $this->assertSame(12000, $payment->fresh()->amount);
        $this->assertSame(5, $payment->fresh()->quantity);
        $this->assertSame(5, $this->remaining($payment));
    }

    public function test_signed_event_can_recover_session_if_checkout_response_was_lost(): void
    {
        $payment = $this->payment(['stripe_checkout_session_id' => null]);
        $this->deliver($this->payload($payment))->assertOk();
        $this->assertSame('cs_test_recovered', $payment->fresh()->stripe_checkout_session_id);
        $this->assertSame(5, $this->remaining($payment));
    }

    public function test_demo_seeder_is_idempotent_and_only_completed_demo_grants(): void
    {
        $fixed = User::factory()->student()->inProgress()->create(['email' => 'student@certify-lms.test', 'max_meetings' => 1]);
        $demo = User::factory()->student()->inProgress()->create(['max_meetings' => 1]);
        $noQuota = User::factory()->student()->inProgress()->create(['email' => 'student-noquota@certify-lms.test', 'max_meetings' => 0]);
        MeetingPack::factory()->published()->withCount(5)->create();

        $this->seed(PaymentDemoSeeder::class);
        $this->seed(PaymentDemoSeeder::class);
        $this->assertDatabaseCount('payments', 8);
        $this->assertSame(2, Payment::query()->where('status', PaymentStatus::Completed->value)->count());
        $this->assertDatabaseCount('meeting_quota_transactions', 2);
        $this->assertSame(6, app(MeetingQuotaService::class)->remaining($fixed));
        $this->assertSame(6, app(MeetingQuotaService::class)->remaining($demo));
        $this->assertSame(0, app(MeetingQuotaService::class)->remaining($noQuota));
        Http::assertNothingSent();
    }
}
