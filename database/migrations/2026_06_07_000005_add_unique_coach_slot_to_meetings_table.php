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
        // 既存データの重複を勝手に解消せず、安全に停止する。
        $duplicate = DB::table('meetings')
            ->select('coach_id', 'scheduled_at')
            ->groupBy('coach_id', 'scheduled_at')
            ->havingRaw('COUNT(*) > 1')
            ->first();

        if ($duplicate !== null) {
            throw new \RuntimeException('同一コーチ・同一時刻の面談が重複しています。既存データを確認してからマイグレーションを再実行してください。');
        }

        Schema::table('meetings', function (Blueprint $table) {
            $table->unique(['coach_id', 'scheduled_at'], 'meetings_coach_slot_unique');
        });
    }

    public function down(): void
    {
        // MySQLで外部キー制約の維持に必要なインデックスを確保する。
        if (DB::connection()->getDriverName() === 'mysql') {
            $indexes = DB::select(
                "SHOW INDEX FROM meetings
                WHERE Column_name = 'coach_id'
                AND Seq_in_index = 1
                AND Key_name <> 'meetings_coach_slot_unique'"
            );

            if ($indexes === []) {
                Schema::table('meetings', function (Blueprint $table) {
                    $table->index('coach_id', 'meetings_coach_id_index');
                });
            }
        }

        Schema::table('meetings', function (Blueprint $table) {
            $table->dropUnique('meetings_coach_slot_unique');
        });
    }
};
