<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\EnrollmentGoal\SaveRequest;
use App\Models\Enrollment;
use App\Models\EnrollmentGoal;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

final class EnrollmentGoalController extends Controller
{
    public function store(Enrollment $enrollment, SaveRequest $request): RedirectResponse
    {
        $enrollment->goals()->create($request->validated());

        return redirect()->route('enrollments.show', $enrollment)->with('success', '目標を追加しました。');
    }

    public function edit(EnrollmentGoal $goal): View
    {
        $this->authorize('update', $goal);

        return view('enrollment-goal.edit', compact('goal'));
    }

    public function update(EnrollmentGoal $goal, SaveRequest $request): RedirectResponse
    {
        $goal->update($request->validated());

        return redirect()->route('enrollments.show', $goal->enrollment_id)->with('success', '目標を更新しました。');
    }

    public function destroy(EnrollmentGoal $goal): RedirectResponse
    {
        $this->authorize('delete', $goal);
        $enrollmentId = $goal->enrollment_id;
        $goal->delete();

        return redirect()->route('enrollments.show', $enrollmentId)->with('success', '目標を削除しました。');
    }

    public function markAchieved(EnrollmentGoal $goal): RedirectResponse
    {
        $this->authorize('markAchieved', $goal);
        // 連続クリックでも最初の達成日時を保持する。
        EnrollmentGoal::query()->whereKey($goal->id)->whereNull('achieved_at')->update(['achieved_at' => now()]);

        return redirect()->route('enrollments.show', $goal->enrollment_id)->with('success', '目標を達成済みにしました。');
    }

    public function unmarkAchieved(EnrollmentGoal $goal): RedirectResponse
    {
        $this->authorize('unmarkAchieved', $goal);
        EnrollmentGoal::query()->whereKey($goal->id)->whereNotNull('achieved_at')->update(['achieved_at' => null]);

        return redirect()->route('enrollments.show', $goal->enrollment_id)->with('success', '目標を未達成に戻しました。');
    }
}
