<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\MeetingPack;
use App\Models\MeetingQuotaTransaction;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PaymentDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }

        $pack = MeetingPack::query()->published()->ordered()->orderBy('id')->first();
        if ($pack === null) {
            $this->command?->warn('公開中の面談パックが必要です。');

            return;
        }

        $students = User::query()->where('role', UserRole::Student)->where('status', UserStatus::InProgress);
        $fixed = (clone $students)->where('email', 'student@certify-lms.test')->first();
        // 残数ゼロ確認専用ユーザーの残数は変えない。
        $demo = (clone $students)->whereNotIn('email', ['student@certify-lms.test', 'student-noquota@certify-lms.test'])
            ->orderBy('created_at')->orderBy('id')->first();

        foreach (array_filter([$fixed, $demo]) as $student) {
            DB::transaction(function () use ($student, $pack) {
                User::query()->whereKey($student->id)->lockForUpdate()->firstOrFail();
                foreach (PaymentStatus::cases() as $status) {
                    $sessionId = 'cs_test_demo_'.$student->id.'_'.$status->value;
                    if (Payment::query()->where('stripe_checkout_session_id', $sessionId)->exists()) {
                        continue;
                    }

                    $payment = Payment::create([
                        'user_id' => $student->id,
                        'meeting_pack_id' => $pack->id,
                        'pack_name' => '[デモ] '.mb_substr($pack->name, 0, 95),
                        'quantity' => $pack->meeting_count,
                        'amount' => $pack->price,
                        'currency' => 'jpy',
                        'status' => $status,
                        'stripe_checkout_session_id' => $sessionId,
                        'paid_at' => $status === PaymentStatus::Completed ? now() : null,
                    ]);

                    if ($status === PaymentStatus::Completed) {
                        MeetingQuotaTransaction::create([
                            'user_id' => $student->id,
                            'type' => MeetingQuotaTransactionType::Purchased,
                            'amount' => $payment->quantity,
                            'related_payment_id' => $payment->id,
                            'note' => 'ローカルデモ決済（実課金なし）',
                            'occurred_at' => $payment->paid_at,
                        ]);
                    }
                }
            });
        }
    }
}
