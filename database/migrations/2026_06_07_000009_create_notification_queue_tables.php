<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('jobs', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        Schema::create('notification_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 32);
            $table->ulid('target_id');
            $table->dateTime('queued_at')->nullable();
            $table->dateTime('database_sent_at')->nullable();
            $table->dateTime('mail_sent_at')->nullable();
            $table->dateTime('skipped_at')->nullable();
            $table->timestamps();
            $table->index(['type', 'target_id', 'id']);
        });

        Schema::table('meeting_reminder_deliveries', function (Blueprint $table): void {
            $table->dateTime('queued_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('meeting_reminder_deliveries', function (Blueprint $table): void {
            $table->dropColumn('queued_at');
        });
        Schema::dropIfExists('notification_deliveries');
        Schema::dropIfExists('jobs');
    }
};
