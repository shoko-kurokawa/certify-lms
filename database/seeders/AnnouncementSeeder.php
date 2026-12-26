<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\AnnouncementTargetType;
use App\Enums\EnrollmentStatus;
use App\Enums\NotificationType;
use App\Enums\UserRole;
use App\Models\Announcement;
use App\Models\Certification;
use App\Models\User;
use App\Notifications\InteractionNotification;
use App\Services\AnnouncementDispatchService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class AnnouncementSeeder extends Seeder
{
    public function run(): void
    {
        $dispatcher = app(AnnouncementDispatchService::class);
        $admins = User::query()->where('role', UserRole::Admin->value);
        $admin = (clone $admins)->where('email', 'admin@certify-lms.test')->first()
            ?? $admins->orderBy('id')->first();
        if ($admin === null) {
            return;
        }

        $students = $dispatcher->eligibleStudents();
        $student = (clone $students)->where('email', 'student@certify-lms.test')->first()
            ?? $students->orderBy('id')->first();
        $certificationId = $student?->enrollments()->where('status', EnrollmentStatus::Learning->value)->value('certification_id');
        $certificationId ??= Certification::query()->orderBy('id')->value('id');

        $examples = [
            ['title' => '【デモ】全受講生への運営連絡', 'target_type' => AnnouncementTargetType::AllStudents->value],
        ];
        if ($certificationId !== null) {
            $examples[] = [
                'title' => '【デモ】資格別の学習案内',
                'target_type' => AnnouncementTargetType::Certification->value,
                'target_certification_id' => $certificationId,
            ];
        }
        if ($student !== null) {
            $examples[] = [
                'title' => '【デモ】個別のフォロー連絡',
                'target_type' => AnnouncementTargetType::User->value,
                'target_user_id' => $student->id,
            ];
        }

        foreach ($examples as $i => $example) {
            DB::transaction(function () use ($example, $i, $admin, $dispatcher): void {
                $announcement = Announcement::firstOrCreate(['title' => $example['title']], array_merge($example, [
                    'body' => "動作確認用のお知らせです。\nログインして通知の詳細をご覧ください。",
                    'created_by_user_id' => $admin->id,
                    'dispatched_at' => now()->subDays(3 - $i),
                    'dispatched_count' => 0,
                ]));
                if (! $announcement->wasRecentlyCreated) {
                    return;
                }

                // 初期データは DB 通知のみ。Seeder で実際のメールは送信しない。
                foreach ($dispatcher->recipients($announcement)->lazyById() as $recipient) {
                    $recipient->notifyNow(new InteractionNotification(
                        NotificationType::AdminAnnouncement,
                        $announcement->id,
                        $announcement->title,
                        $announcement->body,
                    ));
                    $announcement->increment('dispatched_count');
                }
            });
        }
    }
}
