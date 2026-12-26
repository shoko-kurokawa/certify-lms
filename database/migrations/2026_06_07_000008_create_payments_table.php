<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 旧環境の孤立した決済参照を黙って消さない。payments は今回初めて導入される。
        if (DB::table('meeting_quota_transactions')->whereNotNull('related_payment_id')->exists()) {
            throw new \RuntimeException('既存の related_payment_id を確認してから payments を導入してください。');
        }

        Schema::create('payments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUlid('meeting_pack_id')->constrained('meeting_packs')->restrictOnDelete();
            $table->string('pack_name', 100);
            $table->unsignedSmallInteger('quantity');
            $table->unsignedInteger('amount');
            $table->string('currency', 3)->default('jpy');
            $table->string('status', 20)->default('pending');
            $table->string('stripe_checkout_session_id')->nullable()->unique();
            $table->string('stripe_payment_intent_id')->nullable()->unique();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });

        Schema::table('meeting_quota_transactions', function (Blueprint $table) {
            // NULL は購入以外の履歴用に許容する。決済 1 件に台帳は最大 1 行。
            $table->unique('related_payment_id', 'quota_payment_unique');
            $table->foreign('related_payment_id')->references('id')->on('payments')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('meeting_quota_transactions', function (Blueprint $table) {
            $table->dropForeign(['related_payment_id']);
            $table->dropUnique('quota_payment_unique');
        });
        Schema::dropIfExists('payments');
    }
};
