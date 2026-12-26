<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Meeting;

use App\Enums\MeetingStatus;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class MeetingSlotConcurrencyTest extends TestCase
{
    // 独立接続から fixture が見える必要があるため RefreshDatabase の外側トランザクションは使わない。
    use DatabaseMigrations;

    public function test_two_independent_transactions_cannot_insert_same_coach_slot(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('MySQL の独立トランザクションを検証するテストです。');
        }

        $certification = Certification::factory()->published()->create();
        $coach = User::factory()->coach()->create();
        $firstStudent = User::factory()->student()->create();
        $secondStudent = User::factory()->student()->create();
        $firstEnrollment = Enrollment::factory()->for($firstStudent, 'user')->for($certification)->learning()->create();
        $secondEnrollment = Enrollment::factory()->for($secondStudent, 'user')->for($certification)->learning()->create();
        $scheduledAt = now()->addDays(2)->startOfHour()->toDateTimeString();

        $common = [
            'coach_id' => $coach->id,
            'scheduled_at' => $scheduledAt,
            'status' => MeetingStatus::Reserved->value,
            'topic' => '二重予約競合テスト',
            'created_at' => now(),
            'updated_at' => now(),
        ];
        $firstRow = $common + [
            'id' => (string) Str::ulid(),
            'student_id' => $firstStudent->id,
            'enrollment_id' => $firstEnrollment->id,
        ];
        $secondRow = $common + [
            'id' => (string) Str::ulid(),
            'student_id' => $secondStudent->id,
            'enrollment_id' => $secondEnrollment->id,
        ];

        $first = DB::connection();
        config(['database.connections.booking_race' => config('database.connections.'.config('database.default'))]);
        $second = DB::connection('booking_race');

        $conflict = false;
        try {
            $first->beginTransaction();
            $second->beginTransaction();

            // 両接続が未予約と判定した状態を決定論的に作る。
            $this->assertSame(0, $first->table('meetings')->where('coach_id', $coach->id)->where('scheduled_at', $scheduledAt)->count());
            $this->assertSame(0, $second->table('meetings')->where('coach_id', $coach->id)->where('scheduled_at', $scheduledAt)->count());

            $first->table('meetings')->insert($firstRow);
            $first->commit();

            try {
                $second->table('meetings')->insert($secondRow);
            } catch (UniqueConstraintViolationException) {
                $conflict = true;
            }
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
            if ($second->transactionLevel() > 0) {
                $second->rollBack();
            }
            DB::purge('booking_race');
        }

        $this->assertTrue($conflict, '同一コーチ・同一時刻への後続 INSERT を DB の UNIQUE 制約が拒否すること');
        $this->assertDatabaseCount('meetings', 1);
        $this->assertDatabaseHas('meetings', [
            'id' => $firstRow['id'],
            'student_id' => $firstStudent->id,
            'scheduled_at' => $scheduledAt,
        ]);
        $this->assertDatabaseMissing('meetings', ['id' => $secondRow['id']]);
    }
}
