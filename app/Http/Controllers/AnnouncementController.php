<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Announcement\StoreRequest;
use App\Models\Announcement;
use App\Models\Certification;
use App\Services\AnnouncementDispatchService;
use Illuminate\Http\RedirectResponse;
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
        // 先に履歴を作成する。配信先0件の場合も履歴を保持する。
        $announcement = Announcement::create(array_merge($request->validated(), [
            'created_by_user_id' => $request->user()->id,
            'dispatched_at' => now(),
            'dispatched_count' => 0,
        ]));

        $failures = $dispatcher->dispatch($announcement);
        $redirect = redirect()->route('admin.announcements.show', $announcement);

        if ($failures['database_failed'] > 0 || $failures['mail_failed'] > 0) {
            return $redirect->with('error', sprintf(
                'アプリ内通知 %d 件を配信しました。一部の配信に失敗しました（アプリ内通知 %d 件、メール %d 件）。',
                $announcement->dispatched_count,
                $failures['database_failed'],
                $failures['mail_failed'],
            ));
        }

        return $redirect->with('success', "お知らせを {$announcement->dispatched_count} 件配信しました。");
    }

    public function show(Announcement $announcement): View
    {
        $announcement->load(['targetCertification', 'targetUser', 'createdBy']);

        return view('announcement.management.show', compact('announcement'));
    }
}
