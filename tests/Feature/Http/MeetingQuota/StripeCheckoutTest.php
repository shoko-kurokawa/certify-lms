<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingQuota;

use App\Enums\MeetingPackStatus;
use App\Enums\PaymentStatus;
use App\Models\MeetingPack;
use App\Models\Payment;
use App\Models\User;
use App\Services\MeetingQuotaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('external-api')]
class StripeCheckoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['services.stripe.secret' => 'sk_test_fake', 'services.stripe.webhook_secret' => 'whsec_fake']);
        Http::preventStrayRequests();
    }

    private function makePayment(User $user, MeetingPack $pack, array $overrides = []): Payment
    {
        return Payment::create(array_replace([
            'user_id' => $user->id,
            'meeting_pack_id' => $pack->id,
            'pack_name' => $pack->name,
            'quantity' => $pack->meeting_count,
            'amount' => $pack->price,
            'currency' => 'jpy',
            'status' => PaymentStatus::Pending,
            'stripe_checkout_session_id' => 'cs_test_'.str_replace('-', '', fake()->uuid()),
        ], $overrides));
    }

    private function fakeCheckout(): void
    {
        Http::fake(['https://api.stripe.com/v1/checkout/sessions' => Http::response([
            'id' => 'cs_test_checkout123',
            'url' => 'https://checkout.stripe.com/c/pay/cs_test_checkout123',
        ])]);
    }

    public function test_only_published_packs_are_visible_for_students_with_or_without_remaining_quota(): void
    {
        $pack = MeetingPack::factory()->published()->create(['name' => '公開テストパック', 'meeting_count' => 5, 'price' => 12000]);
        MeetingPack::factory()->draft()->create(['name' => '下書き専用パック']);
        MeetingPack::factory()->archived()->create(['name' => 'アーカイブ専用パック']);

        foreach ([0, 3] as $remaining) {
            $student = User::factory()->student()->inProgress()->create(['max_meetings' => $remaining]);
            $this->actingAs($student)->get(route('meeting-quota.checkout.select'))->assertOk()
                ->assertSee($pack->name)->assertSee('12,000')->assertDontSee('下書き専用パック')->assertDontSee('アーカイブ専用パック');
        }
        Http::assertNothingSent();
    }

    public function test_checkout_uses_server_snapshot_and_jpy_and_does_not_grant_quota(): void
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 0]);
        $pack = MeetingPack::factory()->published()->create(['name' => '購入時の5回パック', 'meeting_count' => 5, 'price' => 12000, 'stripe_price_id' => 'price_not_used']);
        $this->fakeCheckout();

        $this->actingAs($student)->post(route('meeting-quota.checkout.create'), [
            'meeting_pack_id' => $pack->id, 'amount' => 1, 'quantity' => 99, 'user_id' => 'other',
        ])->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_checkout123');

        $payment = Payment::sole();
        $this->assertSame($student->id, $payment->user_id);
        $this->assertSame(12000, $payment->amount);
        $this->assertSame(5, $payment->quantity);
        $this->assertSame(PaymentStatus::Pending, $payment->status);
        $this->assertSame('cs_test_checkout123', $payment->stripe_checkout_session_id);
        $this->assertSame(0, app(MeetingQuotaService::class)->remaining($student));

        Http::assertSent(function (Request $request) use ($payment) {
            $data = $request->data();

            return $request->url() === 'https://api.stripe.com/v1/checkout/sessions'
                && $request->hasHeader('Idempotency-Key', 'meeting-pack-'.$payment->id)
                && $data['mode'] === 'payment'
                && $data['line_items'][0]['price_data']['currency'] === 'jpy'
                && (int) $data['line_items'][0]['price_data']['unit_amount'] === 12000
                && (int) $data['line_items'][0]['quantity'] === 1
                && $data['metadata']['payment_id'] === $payment->id
                && $data['client_reference_id'] === $payment->id
                && str_contains($data['success_url'], '{CHECKOUT_SESSION_ID}')
                && $data['cancel_url'] === route('dashboard.index')
                && ! array_key_exists('payment_method_types', $data);
        });
    }

    public function test_free_pack_can_start_checkout_and_is_pending(): void
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 2]);
        $pack = MeetingPack::factory()->published()->withPrice(0)->create();
        $this->fakeCheckout();

        $this->actingAs($student)->post(route('meeting-quota.checkout.create'), ['meeting_pack_id' => $pack->id])->assertRedirect();
        $this->assertSame(0, Payment::sole()->amount);
        $this->assertSame(PaymentStatus::Pending, Payment::sole()->status);
        $this->assertSame(2, app(MeetingQuotaService::class)->remaining($student));
    }

    public function test_non_published_and_unknown_packs_cannot_be_purchased(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        foreach ([MeetingPack::factory()->draft()->create(), MeetingPack::factory()->archived()->create()] as $pack) {
            $this->actingAs($student)->post(route('meeting-quota.checkout.create'), ['meeting_pack_id' => $pack->id])->assertNotFound();
        }
        $this->post(route('meeting-quota.checkout.create'), ['meeting_pack_id' => (string) Str::ulid()])->assertNotFound();
        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    public function test_roles_status_and_guest_are_guarded(): void
    {
        $pack = MeetingPack::factory()->published()->create();
        $this->get(route('meeting-quota.checkout.select'))->assertRedirect(route('login'));
        $this->post(route('meeting-quota.checkout.create'), ['meeting_pack_id' => $pack->id])->assertRedirect(route('login'));

        foreach ([
            User::factory()->admin()->create(),
            User::factory()->coach()->create(),
            User::factory()->student()->graduated()->create(),
            User::factory()->student()->withdrawn()->create(['deleted_at' => null]),
        ] as $user) {
            $this->actingAs($user)->get(route('meeting-quota.checkout.select'))->assertForbidden();
            $this->post(route('meeting-quota.checkout.create'), ['meeting_pack_id' => $pack->id])->assertForbidden();
            $this->get(route('meeting-quota.success', ['session_id' => 'cs_test_other']))->assertForbidden();
        }
        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    public function test_missing_configuration_does_not_create_payment_or_call_stripe(): void
    {
        config(['services.stripe.webhook_secret' => '']);
        $student = User::factory()->student()->inProgress()->create();
        $pack = MeetingPack::factory()->published()->create();

        $this->actingAs($student)->get(route('meeting-quota.checkout.select'))->assertOk()->assertSee('決済サービスが未設定');
        $this->post(route('meeting-quota.checkout.create'), ['meeting_pack_id' => $pack->id])
            ->assertRedirect(route('meeting-quota.checkout.select'))->assertSessionHas('error');
        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    public function test_checkout_api_rejection_is_failed_without_grant(): void
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 2]);
        $pack = MeetingPack::factory()->published()->create();
        Http::fake(['https://api.stripe.com/v1/checkout/sessions' => Http::response(['error' => ['message' => 'test']], 400)]);

        $this->actingAs($student)->post(route('meeting-quota.checkout.create'), ['meeting_pack_id' => $pack->id])
            ->assertRedirect(route('meeting-quota.checkout.select'))->assertSessionHas('error');
        $this->assertSame(PaymentStatus::Failed, Payment::sole()->status);
        $this->assertSame(2, app(MeetingQuotaService::class)->remaining($student));
    }

    public function test_ambiguous_api_error_and_untrusted_redirect_leave_pending(): void
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 0]);
        $pack = MeetingPack::factory()->published()->create();
        Http::fake(['https://api.stripe.com/v1/checkout/sessions' => Http::sequence()
            ->push([], 503)->push(['id' => 'cs_test_invalid', 'url' => 'https://example.invalid/checkout'])]);

        foreach ([1, 2] as $attempt) {
            $this->actingAs($student)->post(route('meeting-quota.checkout.create'), ['meeting_pack_id' => $pack->id])
                ->assertRedirect(route('meeting-quota.checkout.select'))->assertSessionHas('error');
        }
        $this->assertSame(2, Payment::query()->where('status', PaymentStatus::Pending->value)->count());
        $this->assertSame(0, app(MeetingQuotaService::class)->remaining($student));
    }

    public function test_success_is_read_only_and_only_owner_can_see_it(): void
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 0]);
        $pack = MeetingPack::factory()->published()->create();
        $payment = $this->makePayment($student, $pack, ['stripe_checkout_session_id' => 'cs_test_owner']);
        $url = route('meeting-quota.success', ['session_id' => $payment->stripe_checkout_session_id]);
        $this->actingAs($student)->get($url)->assertOk()->assertSee('決済の確認中です')->assertDontSee('お支払いが完了しました');
        $this->get($url)->assertOk();
        $this->get(route('meeting-quota.success'))->assertNotFound();
        $this->get(route('meeting-quota.success', ['session_id' => 'cs_test_unknown']))->assertNotFound();
        $this->actingAs(User::factory()->student()->create())->get($url)->assertNotFound();
        $this->assertSame(0, app(MeetingQuotaService::class)->remaining($student));
        Http::assertNothingSent();
    }

    public function test_history_is_scoped_and_uses_snapshot_for_all_states_and_admin_can_see_purchases(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $other = User::factory()->student()->inProgress()->create();
        $pack = MeetingPack::factory()->published()->create(['name' => '購入時のパック']);
        foreach (PaymentStatus::cases() as $status) {
            $this->makePayment($student, $pack, ['status' => $status, 'pack_name' => '購入時の'.$status->label()]);
        }
        $this->makePayment($other, $pack, ['pack_name' => '別受講生の購入']);
        $pack->update(['name' => '改名後のパック']);

        $response = $this->actingAs($student)->get(route('meeting-quota.history'))->assertOk()->assertDontSee('別受講生の購入');
        foreach (PaymentStatus::cases() as $status) {
            $response->assertSee('購入時の'.$status->label());
        }
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->get(route('admin.meeting-packs.show', $pack))->assertOk()->assertSee('決済完了');
        $pack->update(['status' => MeetingPackStatus::Archived]);
        $this->deleteJson(route('admin.meeting-packs.destroy', $pack))
            ->assertStatus(409);

        $this->from(route('admin.meeting-packs.show', $pack))
            ->delete(route('admin.meeting-packs.destroy', $pack))
            ->assertRedirect(route('admin.meeting-packs.show', $pack))
            ->assertSessionHas('error', '購入履歴がある面談パックは削除できません。');

        $this->assertDatabaseHas('meeting_packs', ['id' => $pack->id]);
        $this->assertSame(5, Payment::query()->where('meeting_pack_id', $pack->id)->count());
    }
}
