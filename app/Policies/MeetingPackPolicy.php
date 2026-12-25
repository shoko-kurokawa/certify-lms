<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\MeetingPackStatus;
use App\Enums\UserRole;
use App\Models\MeetingPack;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class MeetingPackPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === UserRole::Admin;
    }

    public function view(User $user, MeetingPack $plan): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, MeetingPack $plan): bool
    {
        return $this->viewAny($user);
    }

    public function delete(User $user, MeetingPack $plan): Response
    {
        if (! $this->viewAny($user)) {
            return Response::deny();
        }

        if (! in_array($plan->status, [MeetingPackStatus::Draft, MeetingPackStatus::Archived], true)) {
            return Response::denyWithStatus(409, '公開中の面談パックは削除できません。');
        }

        if ($plan->hasPurchaseHistory()) {
            return Response::denyWithStatus(409, '購入履歴がある面談パックは削除できません。');
        }

        return Response::allow();
    }

    public function publish(User $user, MeetingPack $plan): Response
    {
        return $this->transition($user, $plan, MeetingPackStatus::Draft);
    }

    public function archive(User $user, MeetingPack $plan): Response
    {
        return $this->transition($user, $plan, MeetingPackStatus::Published);
    }

    public function unarchive(User $user, MeetingPack $plan): Response
    {
        return $this->transition($user, $plan, MeetingPackStatus::Archived);
    }

    private function transition(User $user, MeetingPack $plan, MeetingPackStatus $from): Response
    {
        if (! $this->viewAny($user)) {
            return Response::deny();
        }

        return $plan->status === $from
            ? Response::allow()
            : Response::denyWithStatus(409, '現在の状態ではこの操作はできません。');
    }
}
