<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\EnrollmentNote\SaveRequest;
use App\Models\Enrollment;
use App\Models\EnrollmentNote;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

final class EnrollmentNoteController extends Controller
{
    public function store(Enrollment $enrollment, SaveRequest $request): RedirectResponse
    {
        $enrollment->notes()->create([
            'author_user_id' => $request->user()->id,
            'body' => $request->validated('body'),
        ]);

        return redirect()->route('enrollments.show', $enrollment)->with('success', 'メモを追加しました。');
    }

    public function edit(EnrollmentNote $note): View
    {
        $this->authorize('update', $note);

        return view('enrollment-note.edit', compact('note'));
    }

    public function update(EnrollmentNote $note, SaveRequest $request): RedirectResponse
    {
        // 管理者が修正しても作成者・受講登録を変更しない。
        $note->update(['body' => $request->validated('body')]);

        return redirect()->route('enrollments.show', $note->enrollment_id)->with('success', 'メモを更新しました。');
    }

    public function destroy(EnrollmentNote $note): RedirectResponse
    {
        $this->authorize('delete', $note);
        $enrollmentId = $note->enrollment_id;
        $note->delete();

        return redirect()->route('enrollments.show', $enrollmentId)->with('success', 'メモを削除しました。');
    }
}
