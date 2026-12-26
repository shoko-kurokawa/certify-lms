<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AiChatMessageStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AiChatConversation;
use App\Models\AiChatMessage;
use App\Models\User;
use App\UseCases\AiChat\ContextHelper;
use App\UseCases\AiChat\SendMessageAction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class AiChatController extends Controller
{
    public function index(Request $request): View|RedirectResponse
    {
        $conversation = $request->user()->aiChatConversations()->orderByDesc('last_message_at')->orderByDesc('id')->first();

        return $conversation
            ? redirect()->route('ai-chat.conversations.show', $conversation)
            : view('ai-chat.empty-state');
    }

    public function store(Request $request, ContextHelper $context, SendMessageAction $send): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'source' => ['required', 'in:widget,full-screen'],
            'section_id' => ['nullable', 'ulid', 'prohibited_unless:source,widget'],
            'message' => ['nullable', 'string', 'max:2000'],
        ]);
        $student = $request->user();

        [$conversation, $created] = DB::transaction(function () use ($student, $validated, $context): array {
            $student = User::query()->lockForUpdate()->findOrFail($student->id);
            abort_unless($student->role === UserRole::Student && $student->status === UserStatus::InProgress, 403);
            $sectionId = $validated['section_id'] ?? null;
            if ($sectionId !== null) {
                $section = $context->section($student, $sectionId);
                $existing = $student->aiChatConversations()->where('section_id', $sectionId)->first();
                if ($existing) {
                    return [$existing, false];
                }
                $enrollment = $context->enrollmentForSection($student, $section);
            } else {
                $enrollment = $context->defaultEnrollment($student);
            }
            $conversation = $student->aiChatConversations()->create([
                'enrollment_id' => $enrollment?->id,
                'section_id' => $sectionId,
                'context_type' => $sectionId ? 'section' : ($enrollment ? 'certification' : 'general'),
                'title' => '新しい相談',
                'title_state' => 'pending',
                'last_message_at' => now(),
            ]);

            return [$conversation, true];
        });

        if (filled($validated['message'] ?? null)) {
            try {
                $send($student, $conversation, $validated['message']);
            } catch (HttpExceptionInterface $e) {
                if ($request->expectsJson()) {
                    throw $e;
                }

                return redirect()->route('ai-chat.conversations.show', $conversation)
                    ->with('error', $e->getMessage() ?: 'メッセージを送信できませんでした。');
            }
        }

        return $request->expectsJson()
            ? response()->json(['conversation' => $this->summary($conversation->refresh())], $created ? 201 : 200)
            : redirect()->route('ai-chat.conversations.show', $conversation);
    }

    public function show(Request $request, AiChatConversation $conversation, ContextHelper $context): JsonResponse|View
    {
        $this->ensureOwner($request, $conversation);
        if ($request->expectsJson()) {
            return response()->json([
                'conversation' => $this->summary($conversation),
                'messages' => $conversation->messages()->get()->map(fn (AiChatMessage $message) => $message->publicData()),
            ]);
        }

        $historyAll = $context->history($request->user())->get();
        $conversation = $historyAll->firstWhere('id', $conversation->id) ?? abort(404);
        $conversation->load('messages');

        return view('ai-chat.show', compact('conversation', 'historyAll'));
    }

    public function update(Request $request, AiChatConversation $conversation): JsonResponse|RedirectResponse
    {
        $this->ensureOwner($request, $conversation);
        $validated = $request->validate(['title' => ['required', 'string', 'max:100']]);
        $conversation->update(['title' => $validated['title'], 'title_state' => 'manual']);

        return $request->expectsJson()
            ? response()->json(['conversation' => $this->summary($conversation)])
            : redirect()->route('ai-chat.conversations.show', $conversation)->with('success', 'タイトルを変更しました。');
    }

    public function destroy(Request $request, AiChatConversation $conversation): JsonResponse|RedirectResponse
    {
        $this->ensureOwner($request, $conversation);
        DB::transaction(function () use ($conversation): void {
            $locked = AiChatConversation::query()->lockForUpdate()->findOrFail($conversation->id);
            abort_if($locked->messages()->where('status', AiChatMessageStatus::Pending->value)
                ->where('created_at', '>=', now()->subMinutes(2))->exists(), 409, 'AI の応答が完了してから削除してください。');
            $locked->delete();
        });

        return $request->expectsJson()
            ? response()->json(null, 204)
            : redirect()->route('ai-chat.index')->with('success', '相談を削除しました。');
    }

    public function storeMessage(Request $request, AiChatConversation $conversation, SendMessageAction $action): JsonResponse
    {
        $this->ensureOwner($request, $conversation);
        $validated = $request->validate(['content' => ['required', 'string', 'max:2000']]);
        $result = $action($request->user(), $conversation, $validated['content']);

        // 送信が受理され履歴保存済みなら、API エラーも assistant.status=error として返す。
        return response()->json($result);
    }

    private function ensureOwner(Request $request, AiChatConversation $conversation): void
    {
        abort_unless($conversation->user_id === $request->user()->id, 403);
    }

    private function summary(AiChatConversation $conversation): array
    {
        return ['id' => $conversation->id, 'title' => $conversation->title];
    }
}
