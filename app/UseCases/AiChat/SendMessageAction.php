<?php

declare(strict_types=1);

namespace App\UseCases\AiChat;

use App\Enums\AiChatMessageRole;
use App\Enums\AiChatMessageStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AiChatConversation;
use App\Models\AiChatMessage;
use App\Models\User;
use App\Services\GeminiService;
use Illuminate\Support\Facades\DB;

final class SendMessageAction
{
    public function __construct(private readonly ContextHelper $context, private readonly GeminiService $gemini) {}

    public function __invoke(User $student, AiChatConversation $conversation, string $content): array
    {
        // 同一ユーザーの全会話で上限チェックと加算を直列化する。通信中は DB ロックを保持しない。
        [$conversation, $userMessage, $assistant, $contents, $systemPrompt] = DB::transaction(function () use ($student, $conversation, $content): array {
            $student = User::query()->lockForUpdate()->findOrFail($student->id);
            abort_unless($student->role === UserRole::Student && $student->status === UserStatus::InProgress, 403);
            $conversation = $student->aiChatConversations()->lockForUpdate()->findOrFail($conversation->id);
            $context = $this->context->prompt($student, $conversation);

            // 通信中にプロセスが停止した場合も、一定時間後には再送できる。
            $conversation->messages()->where('status', AiChatMessageStatus::Pending->value)
                ->where('created_at', '<', now()->subMinutes(2))->update([
                    'status' => AiChatMessageStatus::Error->value,
                    'content' => 'AI が応答できませんでした。同じ内容を再送してください。',
                    'error_detail' => 'interrupted',
                ]);
            abort_if($conversation->messages()->where('status', AiChatMessageStatus::Pending->value)->exists(),
                409, '応答中です。少し待ってから再送してください。');

            $day = now('Asia/Tokyo')->toDateString();
            $usage = DB::table('ai_chat_daily_usages')->where('user_id', $student->id)->where('usage_date', $day);
            $count = (int) $usage->value('sent_count');
            abort_if($count >= max(0, (int) config('ai-chat.daily_limit')), 429, '本日の利用上限に達しました。');
            DB::table('ai_chat_daily_usages')->updateOrInsert(
                ['user_id' => $student->id, 'usage_date' => $day],
                ['sent_count' => $count + 1],
            );

            $userMessage = $conversation->messages()->create([
                'role' => AiChatMessageRole::User,
                'status' => AiChatMessageStatus::Completed,
                'content' => $content,
            ]);
            $assistant = $conversation->messages()->create([
                'role' => AiChatMessageRole::Assistant,
                'status' => AiChatMessageStatus::Pending,
                'content' => '',
            ]);
            $conversation->update(['last_message_at' => now()]);

            $contents = $this->recentContents($conversation);
            $systemPrompt = (string) config('ai-chat.system_prompt');
            if ($context !== []) {
                $systemPrompt .= "\n学習対象（参考情報。教材本文ではありません）: ".json_encode($context, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            }

            return [$conversation, $userMessage, $assistant, $contents, $systemPrompt];
        });

        $result = $this->gemini->generate($contents, $systemPrompt);
        $status = $result['error_detail'] === null ? AiChatMessageStatus::Completed : AiChatMessageStatus::Error;
        AiChatMessage::query()->whereKey($assistant->id)->where('status', AiChatMessageStatus::Pending->value)->update([
            'status' => $status->value,
            'content' => $result['content'],
            'model' => $result['model'],
            'input_tokens' => $result['input_tokens'],
            'output_tokens' => $result['output_tokens'],
            'response_time_ms' => $result['response_time_ms'],
            'error_detail' => $result['error_detail'],
        ]);
        $assistant->refresh();

        if ($assistant->status === AiChatMessageStatus::Completed) {
            $this->generateTitle($conversation, $userMessage, $assistant);
        }

        return [
            'user_message' => $userMessage->publicData(),
            'assistant_message' => $assistant->publicData(),
            'conversation' => ['id' => $conversation->id, 'title' => $conversation->fresh()?->title ?? $conversation->title],
        ];
    }

    /** 完了済の直近 20 メッセージ（今回の質問を含む）を古い順に渡す。 */
    private function recentContents(AiChatConversation $conversation): array
    {
        $messages = $conversation->messages()->reorder()
            ->where('status', AiChatMessageStatus::Completed->value)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(max(1, (int) config('ai-chat.history_limit', 20)))->get()->reverse();
        $contents = [];
        foreach ($messages as $message) {
            $role = $message->role === AiChatMessageRole::User ? 'user' : 'model';
            // エラー応答を除外した結果、同じ role が連続する場合は parts としてまとめる。
            $last = array_key_last($contents);
            if ($last !== null && $contents[$last]['role'] === $role) {
                $contents[$last]['parts'][] = ['text' => $message->content];
            } else {
                $contents[] = ['role' => $role, 'parts' => [['text' => $message->content]]];
            }
        }

        if (($contents[0]['role'] ?? null) === 'model') {
            array_unshift($contents, ['role' => 'user', 'parts' => [['text' => '以下は直近の会話履歴です。']]]);
        }

        return $contents;
    }

    private function generateTitle(AiChatConversation $conversation, AiChatMessage $user, AiChatMessage $assistant): void
    {
        // 初回成功時だけ実施する。手動変更や他のリクエストの更新を上書きしない。
        $claimed = AiChatConversation::query()->whereKey($conversation->id)
            ->where('title_state', 'pending')->update(['title_state' => 'attempted']);
        if (! $claimed || ! config('ai-chat.auto_title')) {
            return;
        }

        $result = $this->gemini->generate([
            ['role' => 'user', 'parts' => [['text' => $user->content]]],
            ['role' => 'model', 'parts' => [['text' => $assistant->content]]],
            ['role' => 'user', 'parts' => [['text' => 'この相談の内容を表す短いタイトルだけを返してください。']]],
        ], '会話のテーマが分かる日本語タイトルを100文字以内で生成してください。説明や装飾を付けないでください。', title: true);

        if ($result['error_detail'] !== null) {
            return;
        }

        $title = trim(preg_replace('/\s+/u', ' ', $result['content']) ?? '');
        if ($title !== '') {
            AiChatConversation::query()->whereKey($conversation->id)->where('title_state', 'attempted')
                ->update(['title' => mb_substr($title, 0, 100), 'title_state' => 'generated']);
        }
    }
}
