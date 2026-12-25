<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\QaThreadStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Certification;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Database\Seeder;

class QaBoardSeeder extends Seeder
{
    public function run(): void
    {
        $students = User::query()->where('role', UserRole::Student->value)
            ->where('status', UserStatus::InProgress->value)
            ->orderBy('id')->get();
        $fixed = $students->firstWhere('email', 'student@certify-lms.test') ?? $students->first();

        if ($fixed === null) {
            return;
        }

        foreach (Certification::query()->published()->with('coaches')->get() as $certification) {
            $coach = $certification->coaches->first();
            foreach (['学習の進め方について', '過去問の復習方法について', '苦手分野の克服方法について', '試験対策の時間配分について', '教材の理解度を確認する方法について'] as $i => $title) {
                $createdAt = now()->subDays($i + 1);
                $thread = QaThread::firstOrCreate([
                    'certification_id' => $certification->id,
                    'title' => "【デモ】{$title}",
                ], [
                    'user_id' => $i === 0 ? $fixed->id : $students[$i % $students->count()]->id,
                    'body' => "{$certification->name}の学習で、{$title}質問です。おすすめの方法を教えてください。",
                    'status' => $i > 0 && $i % 2 === 0 ? QaThreadStatus::Resolved : QaThreadStatus::Open,
                    'resolved_at' => $i > 0 && $i % 2 === 0 ? $createdAt->copy()->addHours(2) : null,
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ]);

                if ($thread->wasRecentlyCreated && $i > 0) {
                    foreach (range(1, $i) as $j) {
                        QaReply::create([
                            'qa_thread_id' => $thread->id,
                            'user_id' => ($coach ?? $fixed)->id,
                            'body' => "回答 {$j}：まず範囲を整理し、理解できていない箇所から復習してみましょう。",
                            'created_at' => $createdAt->copy()->addMinutes($j * 30),
                            'updated_at' => $createdAt->copy()->addMinutes($j * 30),
                        ]);
                    }
                }
            }
        }
    }
}
