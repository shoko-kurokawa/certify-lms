<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_chat_conversations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('enrollment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('section_id')->nullable()->constrained()->nullOnDelete();
            // Section を削除しても、教材由来の会話だったことを保持する。
            $table->string('context_type', 16)->default('general');
            $table->string('title', 100);
            $table->string('title_state', 16)->default('pending');
            $table->timestamp('last_message_at');
            $table->timestamps();
            $table->index(['user_id', 'last_message_at']);
            $table->unique(['user_id', 'section_id']);
        });

        Schema::create('ai_chat_messages', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('conversation_id')->constrained('ai_chat_conversations')->cascadeOnDelete();
            $table->string('role', 16);
            $table->string('status', 16);
            $table->longText('content');
            $table->string('model', 128)->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('response_time_ms')->nullable();
            $table->string('error_detail')->nullable();
            $table->timestamps();
            $table->index(['conversation_id', 'created_at', 'id'], 'ai_chat_messages_order_index');
        });

        // 会話削除で当日のクォータを復元できないよう、会話と独立して記録する。
        Schema::create('ai_chat_daily_usages', function (Blueprint $table): void {
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->date('usage_date');
            $table->unsignedInteger('sent_count')->default(0);
            $table->primary(['user_id', 'usage_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_chat_daily_usages');
        Schema::dropIfExists('ai_chat_messages');
        Schema::dropIfExists('ai_chat_conversations');
    }
};
