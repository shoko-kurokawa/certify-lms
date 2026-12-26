<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\NotificationType;
use App\Services\NotificationDestinationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\View\View;

final class NotificationController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $tab = $request->query('tab') === 'unread' ? 'unread' : 'all';
        $unreadCount = $user->unreadNotifications()->count();

        $query = $tab === 'unread' ? $user->unreadNotifications() : $user->notifications();
        $notifications = $query->orderByDesc('id')->paginate(20)->withQueryString();

        return view('notifications.index', compact('notifications', 'tab', 'unreadCount'));
    }

    public function markAsRead(
        Request $request,
        DatabaseNotification $notification,
        NotificationDestinationService $destination,
    ): RedirectResponse {
        $user = $request->user();
        abort_unless(
            $notification->notifiable_type === $user->getMorphClass()
                && $notification->notifiable_id === $user->id,
            403,
        );

        $notification->markAsRead();
        if (($notification->data['notification_type'] ?? null) === NotificationType::AdminAnnouncement->value) {
            return redirect()->route('notifications.show', $notification);
        }

        $url = $destination->resolve($user, $notification->data);

        if ($url === null) {
            return redirect()->route('notifications.index')
                ->with('error', '通知の対象が削除されたか、閲覧権限がありません。');
        }

        return redirect()->to($url);
    }

    public function show(Request $request, DatabaseNotification $notification): View
    {
        $user = $request->user();
        abort_unless(
            $notification->notifiable_type === $user->getMorphClass()
                && $notification->notifiable_id === $user->id,
            403,
        );
        $notification->markAsRead();

        return view('notifications.show', compact('notification'));
    }

    public function markAllAsRead(Request $request): RedirectResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return redirect()->route('notifications.index')->with('success', 'すべての通知を既読にしました。');
    }
}
