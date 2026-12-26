<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\EnrollmentStatus;
use App\Http\Requests\Meeting\AvailabilityRequest;
use App\Http\Requests\Meeting\IndexAsCoachRequest;
use App\Http\Requests\Meeting\IndexRequest;
use App\Http\Requests\Meeting\StoreRequest;
use App\Http\Requests\Meeting\UpsertMemoRequest;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Services\MeetingQuotaService;
use App\UseCases\Meeting\CancelAction;
use App\UseCases\Meeting\CreateFallbackAction;
use App\UseCases\Meeting\FetchAvailabilityAction;
use App\UseCases\Meeting\IndexAction;
use App\UseCases\Meeting\IndexAsCoachAction;
use App\UseCases\Meeting\ShowAction;
use App\UseCases\Meeting\StoreAction;
use App\UseCases\Meeting\UpsertMemoAction;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/** 面談 HTTP エントリポイント。認可・入力の受け渡し・レスポンスを担当する。 */
class MeetingController extends Controller
{
    public function index(IndexRequest $request, IndexAction $action): View
    {
        return view('meeting.index', $action($request->user(), $request->validated('filter') ?? 'upcoming'));
    }

    public function indexAsCoach(IndexAsCoachRequest $request, IndexAsCoachAction $action): View
    {
        $filters = $request->validated();

        return view('meeting.coach.index', $action(
            $request->user(),
            $filters['filter'] ?? 'upcoming',
            $filters['student'] ?? null,
            $filters['enrollment'] ?? null,
        ));
    }

    public function show(Meeting $meeting, ShowAction $action): View
    {
        $this->authorize('view', $meeting);

        return view('meeting.show', ['meeting' => $action($meeting)]);
    }

    /** 予約フォームの表示処理はチケットの対象外なので維持する。 */
    public function create(Enrollment $enrollment, MeetingQuotaService $meetingQuota): View
    {
        $this->authorize('create', Meeting::class);

        abort_unless($enrollment->user_id === auth()->id(), 403);
        abort_unless($enrollment->status === EnrollmentStatus::Learning, 403);

        $enrollment->loadMissing('certification');

        return view('meeting.create', [
            'enrollment' => $enrollment,
            'meetingsRemaining' => $meetingQuota->remaining(auth()->user()),
        ]);
    }

    public function createFallback(CreateFallbackAction $action): View
    {
        return view('meeting.empty-state', ['enrollments' => $action(auth()->user())]);
    }

    public function store(Enrollment $enrollment, StoreRequest $request, StoreAction $action): RedirectResponse
    {
        $meeting = $action(
            $enrollment,
            Carbon::parse($request->validated('scheduled_at')),
            $request->validated('topic'),
        );

        return redirect()
            ->route('meetings.show', $meeting)
            ->with('success', '面談を予約しました。');
    }

    public function cancel(Meeting $meeting, CancelAction $action): RedirectResponse
    {
        $this->authorize('cancel', $meeting);
        $canceled = $action($meeting, auth()->user());

        return redirect()
            ->route('meetings.show', $canceled)
            ->with('success', '面談をキャンセルしました。面談回数を返却しました。');
    }

    public function upsertMemo(Meeting $meeting, UpsertMemoRequest $request, UpsertMemoAction $action): RedirectResponse
    {
        $action($meeting, $request->validated('body'));

        return redirect()
            ->route('meetings.show', $meeting)
            ->with('success', '面談メモを保存しました。');
    }

    public function fetchAvailability(Enrollment $enrollment, AvailabilityRequest $request, FetchAvailabilityAction $action): JsonResponse
    {
        return response()->json($action($enrollment, Carbon::parse($request->validated('date'))));
    }
}
