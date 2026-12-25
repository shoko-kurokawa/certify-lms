<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\QaBoard\ReplyRequest;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Services\InteractionNotificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class QaReplyController extends Controller
{
    public function store(ReplyRequest $request, QaThread $thread): RedirectResponse
    {
        $reply = DB::transaction(function () use ($request, $thread): QaReply {
            $lockedThread = QaThread::query()->lockForUpdate()->findOrFail($thread->id);
            $this->authorize('create', [QaReply::class, $lockedThread]);

            return $lockedThread->replies()->create([
                'user_id' => $request->user()->id,
                'body' => $request->validated('body'),
            ]);
        });

        app(InteractionNotificationService::class)->qaReplyReceived($reply);

        return redirect()->route('qa-board.show', $thread)->with('success', '回答を投稿しました。');
    }

    public function edit(QaThread $thread, QaReply $reply): View
    {
        abort_unless($reply->qa_thread_id === $thread->id, 404);
        $this->authorize('update', $reply);

        return view('qa-thread.reply-edit', compact('thread', 'reply'));
    }

    public function update(ReplyRequest $request, QaThread $thread, QaReply $reply): RedirectResponse
    {
        $reply->update($request->validated());

        return redirect()->route('qa-board.show', $thread)->with('success', '回答を更新しました。');
    }

    public function destroy(Request $request, QaThread $thread, QaReply $reply): RedirectResponse
    {
        abort_unless($reply->qa_thread_id === $thread->id, 404);
        $this->authorize('delete', $reply);
        $reply->delete();

        $route = $request->routeIs('admin.*') ? 'admin.qa-board.show' : 'qa-board.show';

        return redirect()->route($route, $thread)->with('success', '回答を削除しました。');
    }
}
