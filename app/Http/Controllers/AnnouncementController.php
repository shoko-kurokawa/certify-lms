<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Announcement\StoreRequest;
use App\Models\Announcement;
use App\Models\Certification;
use App\Services\AnnouncementDispatchService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class AnnouncementController extends Controller
{
    public function index(): View
    {
        $announcements = Announcement::query()
            ->with(['targetCertification', 'targetUser', 'createdBy'])
            ->orderByDesc('dispatched_at')->orderByDesc('id')->paginate(20);

        return view('announcement.management.index', compact('announcements'));
    }

    public function create(AnnouncementDispatchService $dispatcher): View
    {
        // 資格の公開状態に制限を設けない（ヒアリング回答）。
        $certifications = Certification::query()->orderBy('name')->orderBy('id')->get();
        $students = $dispatcher->eligibleStudents()->orderBy('name')->orderBy('id')->get();

        return view('announcement.management.create', compact('certifications', 'students'));
    }

    public function store(StoreRequest $request, AnnouncementDispatchService $dispatcher): RedirectResponse
    {
        // 履歴と発火時点の配信対象を一緒に確定し、commit 後に配信を受け付ける。
        $announcement = DB::transaction(function () use ($request, $dispatcher): Announcement {
            $announcement = Announcement::create(array_merge($request->validated(), [
                'created_by_user_id' => $request->user()->id,
                'dispatched_at' => now(),
                'dispatched_count' => 0,
            ]));
            $dispatcher->dispatch($announcement);

            return $announcement;
        });

        return redirect()->route('admin.announcements.show', $announcement)
            ->with('success', 'お知らせの配信受付完了。配信件数は順次更新されます。');
    }

    public function show(Announcement $announcement): View
    {
        $announcement->load(['targetCertification', 'targetUser', 'createdBy']);

        return view('announcement.management.show', compact('announcement'));
    }
}
