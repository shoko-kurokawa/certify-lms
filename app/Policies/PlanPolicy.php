<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\PlanStatus;
use App\Enums\UserRole;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class PlanPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === UserRole::Admin;
    }

    public function view(User $user, Plan $plan): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, Plan $plan): bool
    {
        return $this->viewAny($user);
    }

    public function delete(User $user, Plan $plan): Response
    {
        if (! $this->viewAny($user)) {
            return Response::deny();
        }

        if ($plan->status !== PlanStatus::Draft) {
            return Response::denyWithStatus(409, '下書き状態のプランのみ削除できます。');
        }

        // 招待中・退会済み（論理削除済み）も含め、残存する FK 参照を保護する。
        if ($plan->users()->withTrashed()->exists() || $plan->userPlanLogs()->exists()) {
            return Response::denyWithStatus(409, '受講者またはプラン履歴が紐づくプランは削除できません。');
        }

        return Response::allow();
    }

    public function publish(User $user, Plan $plan): Response
    {
        return $this->transition($user, $plan, PlanStatus::Draft);
    }

    public function archive(User $user, Plan $plan): Response
    {
        return $this->transition($user, $plan, PlanStatus::Published);
    }

    public function unarchive(User $user, Plan $plan): Response
    {
        return $this->transition($user, $plan, PlanStatus::Archived);
    }

    private function transition(User $user, Plan $plan, PlanStatus $from): Response
    {
        if (! $this->viewAny($user)) {
            return Response::deny();
        }

        return $plan->status === $from
            ? Response::allow()
            : Response::denyWithStatus(409, '現在の状態ではこの操作はできません。');
    }
}
