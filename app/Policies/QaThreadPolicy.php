<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\CertificationStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class QaThreadPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === UserRole::Admin || $user->status === UserStatus::InProgress;
    }

    public function view(User $user, QaThread $thread): Response
    {
        if ($user->role === UserRole::Admin) {
            return Response::allow();
        }

        if (! $this->viewAny($user)) {
            return Response::deny();
        }

        if ($thread->certification?->status !== CertificationStatus::Published) {
            return Response::denyAsNotFound();
        }

        if ($user->role === UserRole::Coach && ! $thread->certification->coaches()->where('users.id', $user->id)->exists()) {
            return Response::deny();
        }

        return Response::allow();
    }

    public function create(User $user): bool
    {
        return $user->role === UserRole::Student && $user->status === UserStatus::InProgress;
    }

    public function update(User $user, QaThread $thread): Response
    {
        $view = $this->view($user, $thread);
        if ($view->denied()) {
            return $view;
        }

        return $this->create($user) && $thread->user_id === $user->id
            ? Response::allow()
            : Response::deny();
    }

    public function delete(User $user, QaThread $thread): Response
    {
        if ($user->role === UserRole::Admin) {
            return Response::allow();
        }

        $update = $this->update($user, $thread);
        if ($update->denied()) {
            return $update;
        }

        if (($thread->replies_count ?? $thread->replies()->count()) > 0) {
            return Response::denyWithStatus(409, '回答がある質問は削除できません。');
        }

        return Response::allow();
    }

    public function resolve(User $user, QaThread $thread): Response
    {
        return $this->update($user, $thread);
    }

    public function unresolve(User $user, QaThread $thread): Response
    {
        return $this->update($user, $thread);
    }
}
