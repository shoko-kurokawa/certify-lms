<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\PlanStatus;
use App\Enums\UserRole;
use App\Http\Requests\Plan\SaveRequest;
use App\Models\Plan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PlanController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewAny', Plan::class);
        $filters = $request->validate([
            'keyword' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(PlanStatus::class)],
        ]);

        $keyword = $filters['keyword'] ?? '';
        $status = $filters['status'] ?? '';
        // ヒアリング回答に従い、ステータスでは絞らず紐づく受講生を数える。
        $query = Plan::query()
            ->withCount(['users' => fn (Builder $query) => $query->where('role', UserRole::Student->value)])
            ->ordered()->orderBy('id');

        if ($keyword !== '') {
            $query->where('name', 'like', '%'.$keyword.'%');
        }

        if ($status !== '') {
            $query->where('status', $status);
        }

        return view('plan.management.index', [
            'plans' => $query->paginate(20)->withQueryString(),
            'keyword' => $keyword,
            'status' => $status,
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', Plan::class);

        return view('plan.management.create');
    }

    public function store(SaveRequest $request): RedirectResponse
    {
        $attributes = $request->validated();
        $attributes['sort_order'] = $attributes['sort_order'] ?? 0;
        $attributes['status'] = PlanStatus::Draft;
        $attributes['created_by_user_id'] = $request->user()->id;
        $attributes['updated_by_user_id'] = $request->user()->id;

        $plan = Plan::create($attributes);

        return redirect()->route('admin.plans.show', $plan)->with('success', 'プランを作成しました。');
    }

    public function show(Plan $plan): View
    {
        $this->authorize('view', $plan);
        $plan->load([
            'createdBy',
            'updatedBy',
            'users' => fn ($query) => $query->where('role', UserRole::Student->value)->orderBy('name'),
        ]);

        return view('plan.management.show', ['plan' => $plan]);
    }

    public function edit(Plan $plan): View
    {
        $this->authorize('update', $plan);

        return view('plan.management.edit', ['plan' => $plan]);
    }

    public function update(SaveRequest $request, Plan $plan): RedirectResponse
    {
        $attributes = $request->validated();
        if (array_key_exists('sort_order', $attributes)) {
            $attributes['sort_order'] = $attributes['sort_order'] ?? 0;
        }
        $attributes['updated_by_user_id'] = $request->user()->id;
        $plan->update($attributes);

        return redirect()->route('admin.plans.show', $plan)->with('success', 'プランを更新しました。');
    }

    public function destroy(Plan $plan): RedirectResponse
    {
        DB::transaction(function () use ($plan): void {
            $locked = Plan::query()->lockForUpdate()->findOrFail($plan->id);
            $this->authorize('delete', $locked);
            $locked->delete();
        });

        return redirect()->route('admin.plans.index')->with('success', 'プランを削除しました。');
    }

    public function publish(Request $request, Plan $plan): RedirectResponse
    {
        return $this->changeStatus($request, $plan, 'publish', PlanStatus::Published, '公開しました。');
    }

    public function archive(Request $request, Plan $plan): RedirectResponse
    {
        return $this->changeStatus($request, $plan, 'archive', PlanStatus::Archived, 'アーカイブしました。');
    }

    public function unarchive(Request $request, Plan $plan): RedirectResponse
    {
        return $this->changeStatus($request, $plan, 'unarchive', PlanStatus::Draft, '下書きへ戻しました。');
    }

    private function changeStatus(Request $request, Plan $plan, string $ability, PlanStatus $status, string $message): RedirectResponse
    {
        DB::transaction(function () use ($request, $plan, $ability, $status): void {
            $locked = Plan::query()->lockForUpdate()->findOrFail($plan->id);
            $this->authorize($ability, $locked);
            $locked->update([
                'status' => $status,
                'updated_by_user_id' => $request->user()->id,
            ]);
        });

        return redirect()->route('admin.plans.show', $plan)->with('success', 'プランを'.$message);
    }
}
