<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\NotificationDestinationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

final class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return $this->snapshot($request, $this->recipient($request));
    }

    public function markAsRead(
        Request $request,
        string $notification,
        NotificationDestinationService $destination,
    ): JsonResponse {
        $user = $this->recipient($request);
        $row = DatabaseNotification::query()->findOrFail($notification);
        abort_unless(
            $row->notifiable_type === $user->getMorphClass() && $row->notifiable_id === $user->id,
            403,
        );

        // 同時リクエストでも最初の既読日時を保持する。
        $user->unreadNotifications()->whereKey($row->id)->update(['read_at' => now()]);

        $url = $destination->resolveNotification($user, $row);
        if ($url === null) {
            $request->session()->flash('error', '通知の対象が削除されたか、閲覧権限がありません。');
            $url = route('notifications.index');
        }

        return $this->json([
            'unread_count' => $user->unreadNotifications()->count(),
            'redirect_url' => $url,
        ]);
    }

    public function markAllAsRead(Request $request): JsonResponse
    {
        $user = $this->recipient($request);
        $user->unreadNotifications()->update(['read_at' => now()]);

        // 更新後の表示件数と一覧を返し、クライアント側で推測させない。
        return $this->snapshot($request, $user);
    }

    private function recipient(Request $request): User
    {
        // auth:sanctum に加え、stateful な Web セッションを必須にする。
        // PAT や非 stateful なリクエストにフォールバックしない。
        $user = $request->user('web');
        abort_unless(
            EnsureFrontendRequestsAreStateful::fromFrontend($request)
                && $request->hasSession()
                && $user instanceof User
                && $request->user()?->getAuthIdentifier() === $user->getAuthIdentifier(),
            401,
        );

        abort_unless(
            ($user->role === UserRole::Student && in_array($user->status, [UserStatus::InProgress, UserStatus::Graduated], true))
                || ($user->role === UserRole::Coach && $user->status === UserStatus::InProgress),
            403,
        );

        return $user;
    }

    private function snapshot(Request $request, User $user): JsonResponse
    {
        $tab = $request->query('tab') === 'unread' ? 'unread' : 'all';
        $query = $tab === 'unread' ? $user->unreadNotifications() : $user->notifications();
        $rows = $query->reorder('created_at', 'desc')->orderByDesc('id')->limit(20)->get();

        return $this->json([
            'data' => $rows->map(fn (DatabaseNotification $row): array => [
                'id' => $row->id,
                'title' => (string) ($row->data['title'] ?? '通知'),
                'message' => (string) ($row->data['message'] ?? $row->data['body_preview'] ?? ''),
                'created_at' => $row->created_at?->toIso8601String(),
                'relative_time' => $row->created_at?->diffForHumans() ?? '',
                'read_at' => $row->read_at?->toIso8601String(),
                'read_url' => route('api.notifications.read', $row, false),
            ])->values(),
            'unread_count' => $user->unreadNotifications()->count(),
        ]);
    }

    private function json(array $payload): JsonResponse
    {
        return response()->json($payload)->header('Cache-Control', 'private, no-store');
    }
}
