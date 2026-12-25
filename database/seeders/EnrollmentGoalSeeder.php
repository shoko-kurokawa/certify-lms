<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Database\Seeder;

final class EnrollmentGoalSeeder extends Seeder
{
    public function run(): void
    {
        $fixedStudent = User::query()->where('email', 'student@certify-lms.test')
            ->where('status', UserStatus::InProgress->value)->first();

        if ($fixedStudent !== null) {
            $enrollment = Enrollment::query()->where('user_id', $fixedStudent->id)
                ->whereHas('certification.coaches', fn ($query) => $query->where('users.email', 'coach@certify-lms.test'))
                ->orderBy('created_at')->orderBy('id')->first()
                ?? Enrollment::query()->where('user_id', $fixedStudent->id)->orderBy('created_at')->orderBy('id')->first();

            if ($enrollment !== null) {
                $enrollment->goals()->firstOrCreate(['title' => '【デモ】過去問を5年分解く'], [
                    'description' => '週末に1年分ずつ進める。',
                    'target_date' => now()->addDays(14)->toDateString(),
                ]);
                $enrollment->goals()->firstOrCreate(['title' => '【デモ】苦手な分野を整理する'], [
                    'target_date' => null,
                ]);
                $enrollment->goals()->firstOrCreate(['title' => '【デモ】基礎教材の復習を終える'], [
                    'target_date' => now()->subDays(2)->toDateString(),
                    'achieved_at' => now()->subDay(),
                ]);
            }
        }

        $demoEnrollments = Enrollment::query()
            ->whereHas('user', fn ($query) => $query
                ->where('role', UserRole::Student->value)
                ->where('status', UserStatus::InProgress->value)
                ->where('email', '!=', 'student@certify-lms.test'))
            ->orderBy('created_at')->orderBy('id')->limit(8)->get();

        foreach ($demoEnrollments as $i => $enrollment) {
            $enrollment->goals()->firstOrCreate(['title' => '【デモ】今週の学習内容を復習する'], [
                'target_date' => now()->addDays(7 + $i)->toDateString(),
                'achieved_at' => $i % 2 === 0 ? now()->subDay() : null,
            ]);
        }
    }
}
