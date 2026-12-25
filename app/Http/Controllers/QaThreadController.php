<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\CertificationStatus;
use App\Enums\QaThreadStatus;
use App\Enums\UserRole;
use App\Http\Requests\QaBoard\ThreadRequest;
use App\Models\Certification;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class QaThreadController extends Controller
{
    private function certifications(User $user): Builder
    {
        $query = Certification::query();
        if ($user->role !== UserRole::Admin) {
            $query->published();
        }
        if ($user->role === UserRole::Coach) {
            $query->assignedTo($user);
        }

        return $query->orderBy('name');
    }

    public function index(Request $request): View
    {
        $this->authorize('viewAny', QaThread::class);
        $validated = $request->validate([
            'certification_id' => ['nullable', 'ulid'],
            'status' => ['nullable', 'in:unresolved,open,resolved'],
            'keyword' => ['nullable', 'string', 'max:100'],
        ]);
        $filters = [
            'certification_id' => $validated['certification_id'] ?? '',
            'status' => $validated['status'] ?? '',
            'keyword' => $validated['keyword'] ?? '',
        ];
        if ($filters['status'] === 'open') {
            $filters['status'] = 'unresolved';
        }

        // Eager load + withCount で一覧のスレッド数に比例する追加クエリを防ぐ。
        $threads = QaThread::query()
            ->visibleTo($request->user())
            ->filter($filters)
            ->with(['certification', 'user'])
            ->withCount('replies')
            ->latest('created_at')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        return view('qa-thread.index', [
            'threads' => $threads,
            'filters' => $filters,
            'certifications' => $this->certifications($request->user())->get(),
            'publishedStatus' => CertificationStatus::Published,
        ]);
    }

    public function create(Request $request): View
    {
        $this->authorize('create', QaThread::class);

        return view('qa-thread.create', [
            'certifications' => $this->certifications($request->user())->get(),
        ]);
    }

    public function store(ThreadRequest $request): RedirectResponse
    {
        $thread = QaThread::create($request->safe()->only(['certification_id', 'title', 'body']) + [
            'user_id' => $request->user()->id,
            'status' => QaThreadStatus::Open,
        ]);

        return redirect()->route('qa-board.show', $thread)->with('success', '質問を投稿しました。');
    }

    public function show(QaThread $thread): View
    {
        $this->authorize('view', $thread);
        $thread->load([
            'certification',
            'user',
            'replies' => fn ($query) => $query->with('user')->oldest('created_at')->orderBy('id'),
        ])->loadCount('replies');

        // 同じ親レコードを再取得せず、回答の認可判定にも利用する。
        foreach ($thread->replies as $reply) {
            $reply->setRelation('thread', $thread);
        }

        return view('qa-thread.show', ['thread' => $thread]);
    }

    public function edit(QaThread $thread): View
    {
        $this->authorize('update', $thread);
        $thread->load('certification');

        return view('qa-thread.edit', ['thread' => $thread]);
    }

    public function update(ThreadRequest $request, QaThread $thread): RedirectResponse
    {
        $thread->update($request->safe()->only(['title', 'body']));

        return redirect()->route('qa-board.show', $thread)->with('success', '質問を更新しました。');
    }

    public function destroy(Request $request, QaThread $thread): RedirectResponse
    {
        // 回答投稿と同じ親行をロックし、回答有無の確認後に削除する。
        DB::transaction(function () use ($thread): void {
            $lockedThread = QaThread::query()->lockForUpdate()->findOrFail($thread->id);
            $this->authorize('delete', $lockedThread);
            $lockedThread->delete();
        });

        $route = $request->routeIs('admin.*') ? 'admin.qa-board.index' : 'qa-board.index';

        return redirect()->route($route)->with('success', '質問を削除しました。');
    }

    public function resolve(QaThread $thread): RedirectResponse
    {
        $this->authorize('resolve', $thread);
        if ($thread->status !== QaThreadStatus::Resolved) {
            $thread->update(['status' => QaThreadStatus::Resolved, 'resolved_at' => now()]);
        }

        return redirect()->route('qa-board.show', $thread)->with('success', '解決済にしました。');
    }

    public function unresolve(QaThread $thread): RedirectResponse
    {
        $this->authorize('unresolve', $thread);
        $thread->update(['status' => QaThreadStatus::Open, 'resolved_at' => null]);

        return redirect()->route('qa-board.show', $thread)->with('success', '未解決に戻しました。');
    }
}
