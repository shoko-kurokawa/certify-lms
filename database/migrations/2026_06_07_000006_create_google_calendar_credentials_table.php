<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('google_calendar_credentials', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('calendar_id');
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('connected_at');
            $table->boolean('requires_reconnect')->default(false);
            $table->boolean('is_demo')->default(false);
            $table->timestamps();
        });

        Schema::table('meetings', function (Blueprint $table) {
            // Credential を削除しても過去の予定識別子を保持する。
            $table->string('google_calendar_id')->nullable();
            $table->string('google_event_id', 1024)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('meetings', function (Blueprint $table) {
            $table->dropColumn(['google_calendar_id', 'google_event_id']);
        });
        Schema::dropIfExists('google_calendar_credentials');
    }
};
