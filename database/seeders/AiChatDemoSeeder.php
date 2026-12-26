<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\AiChatMessageRole;
use App\Enums\AiChatMessageStatus;
use App\Enums\UserRole;
use App\Models\AiChatConversation;
use App\Models\User;
use App\UseCases\AiChat\ContextHelper;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class AiChatDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }

        $student = User::query()->where('email', 'student@certify-lms.test')->where('role', UserRole::Student->value)->first();
        if (! $student) {
            return;
        }

        DB::transaction(function () use ($student): void {
            $student = User::query()->lockForUpdate()->findOrFail($student->id);
            $context = app(ContextHelper::class);
            $examples = [
                ['title' => '[デモ] 学習計画の相談', 'context_type' => 'general', 'enrollment_id' => null],
                ['title' => '[デモ] 応答エラーのある相談', 'context_type' => 'general', 'enrollment_id' => null],
            ];
            $section = $context->allowedSections($student)->orderBy('id')->first();
            if ($section && ! $student->aiChatConversations()->where('section_id', $section->id)->exists()) {
                $section = $context->section($student, $section->id);
                $examples[] = [
                    'title' => '[デモ] 教材の復習',
                    'context_type' => 'section',
                    'enrollment_id' => $context->enrollmentForSection($student, $section)->id,
                    'section_id' => $section->id,
                ];
            }

            foreach ($examples as $index => $attributes) {
                if ($student->aiChatConversations()->where('title', $attributes['title'])->exists()) {
                    continue;
                }
                $conversation = $student->aiChatConversations()->create($attributes + [
                    'title_state' => 'manual',
                    'last_message_at' => now(),
                ]);
                $this->seedMessages($conversation, $index === 1);
            }
        });
    }

    private function seedMessages(AiChatConversation $conversation, bool $error): void
    {
        $conversation->messages()->create([
            'role' => AiChatMessageRole::User,
            'status' => AiChatMessageStatus::Completed,
            'content' => $error ? '苦手な分野の復習方法を教えてください。' : '学習した内容を効率よく復習するには？',
        ]);
        $conversation->messages()->create([
            'role' => AiChatMessageRole::Assistant,
            'status' => $error ? AiChatMessageStatus::Error : AiChatMessageStatus::Completed,
            'content' => $error
                ? '【デモ】AI が応答できませんでした。同じ内容を再送してください。'
                : "【デモ応答（実際の AI への通信なし）】\n\n- 学習内容を短くまとめる\n- 問題を解いて理解度を確認する\n- 翌日と1週間後に復習する",
            'error_detail' => $error ? 'demo_error' : null,
        ]);
    }
}
