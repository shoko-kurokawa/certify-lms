<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\MeetingPackStatus;
use App\Http\Requests\MeetingPack\SaveRequest;
use App\Models\MeetingPack;
use App\Models\Payment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class MeetingPackController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewAny', MeetingPack::class);
        $filters = $request->validate([
            'keyword' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(MeetingPackStatus::class)],
        ]);

        $keyword = $filters['keyword'] ?? '';
        $status = $filters['status'] ?? '';
        $query = MeetingPack::query()->ordered()->orderBy('id');

        if ($keyword !== '') {
            $query->where('name', 'like', '%'.$keyword.'%');
        }

        if ($status !== '') {
            $query->where('status', $status);
        }

        // 決済機能が導入された場合は購入件数を一括取得する。
        if (class_exists(Payment::class)) {
            $query->withCount('payments');
        }

        return view('meeting-pack.management.index', [
            'plans' => $query->paginate(20)->withQueryString(),
            'keyword' => $keyword,
            'status' => $status,
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', MeetingPack::class);

        return view('meeting-pack.management.create');
    }

    public function store(SaveRequest $request): RedirectResponse
    {
        $attributes = $request->validated();
        $attributes['sort_order'] = $attributes['sort_order'] ?? 0;
        $attributes['status'] = MeetingPackStatus::Draft;
        $attributes['created_by_user_id'] = $request->user()->id;
        $attributes['updated_by_user_id'] = $request->user()->id;

        $plan = MeetingPack::create($attributes);

        return redirect()->route('admin.meeting-packs.show', $plan)->with('success', '面談パックを作成しました。');
    }

    public function show(MeetingPack $plan): View
    {
        $this->authorize('view', $plan);
        $plan->load(['createdBy', 'updatedBy']);

        // 提供済み Blade は決済機能未導入時に購入履歴を空表示する。
        if (class_exists(Payment::class)) {
            $plan->loadCount('payments');
            $plan->load(['payments' => fn ($query) => $query->with('user')->orderByDesc('created_at')->orderByDesc('id')->limit(20)]);
        }

        return view('meeting-pack.management.show', ['plan' => $plan]);
    }

    public function edit(MeetingPack $plan): View
    {
        $this->authorize('update', $plan);

        return view('meeting-pack.management.edit', ['plan' => $plan]);
    }

    public function update(SaveRequest $request, MeetingPack $plan): RedirectResponse
    {
        $attributes = $request->validated();
        if (array_key_exists('sort_order', $attributes)) {
            $attributes['sort_order'] = $attributes['sort_order'] ?? 0;
        }
        $attributes['updated_by_user_id'] = $request->user()->id;
        $plan->update($attributes);

        return redirect()->route('admin.meeting-packs.show', $plan)->with('success', '面談パックを更新しました。');
    }

    public function destroy(MeetingPack $plan): RedirectResponse
    {
        DB::transaction(function () use ($plan): void {
            $locked = MeetingPack::query()->lockForUpdate()->findOrFail($plan->id);
            $this->authorize('delete', $locked);
            $locked->delete();
        });

        return redirect()->route('admin.meeting-packs.index')->with('success', '面談パックを削除しました。');
    }

    public function publish(Request $request, MeetingPack $plan): RedirectResponse
    {
        return $this->changeStatus($request, $plan, 'publish', MeetingPackStatus::Published, '公開しました。');
    }

    public function archive(Request $request, MeetingPack $plan): RedirectResponse
    {
        return $this->changeStatus($request, $plan, 'archive', MeetingPackStatus::Archived, 'アーカイブしました。');
    }

    public function unarchive(Request $request, MeetingPack $plan): RedirectResponse
    {
        return $this->changeStatus($request, $plan, 'unarchive', MeetingPackStatus::Draft, '下書きへ戻しました。');
    }

    private function changeStatus(Request $request, MeetingPack $plan, string $ability, MeetingPackStatus $status, string $message): RedirectResponse
    {
        DB::transaction(function () use ($request, $plan, $ability, $status): void {
            $locked = MeetingPack::query()->lockForUpdate()->findOrFail($plan->id);
            $this->authorize($ability, $locked);
            $locked->update([
                'status' => $status,
                'updated_by_user_id' => $request->user()->id,
            ]);
        });

        return redirect()->route('admin.meeting-packs.show', $plan)->with('success', '面談パックを'.$message);
    }
}
