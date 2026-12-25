<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Database\Seeder;

final class EnrollmentNoteSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::query()->where('role', UserRole::Admin->value)->where('email', 'admin@certify-lms.test')->first()
            ?? User::query()->where('role', UserRole::Admin->value)->orderBy('id')->first();
        $fixedStudent = User::query()->where('email', 'student@certify-lms.test')->first();

        $base = Enrollment::query()->whereHas('user')->with('certification.coaches')
            ->orderBy('created_at')->orderBy('id');
        $fixed = $fixedStudent === null
            ? collect()
            : (clone $base)->where('user_id', $fixedStudent->id)->get();
        $demo = (clone $base)->when($fixedStudent !== null, fn ($q) => $q->where('user_id', '!=', $fixedStudent->id))
            ->limit(12)->get();

        foreach ($fixed->concat($demo) as $enrollment) {
            $coaches = $enrollment->certification?->coaches ?? collect();
            foreach ($coaches->values() as $index => $coach) {
                $enrollment->notes()->firstOrCreate([
                    'author_user_id' => $coach->id,
                    'body' => '【デモ】次回の面談で、学習計画とつまずいた論点を確認する。',
                ], ['created_at' => now()->subDays($index + 1)]);
            }

            if ($admin !== null) {
                $enrollment->notes()->firstOrCreate([
                    'author_user_id' => $admin->id,
                    'body' => '【デモ】運営側でフォロー状況を確認する。',
                ], ['created_at' => now()->subDays(3)]);
            }
        }
    }
}
