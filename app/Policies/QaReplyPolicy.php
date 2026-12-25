<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class QaReplyPolicy
{
    public function create(User $user, QaThread $thread): Response
    {
        if ($user->role === UserRole::Admin) {
            return Response::deny();
        }

        return (new QaThreadPolicy)->view($user, $thread);
    }

    public function update(User $user, QaReply $reply): Response
    {
        $view = $this->create($user, $reply->thread);
        if ($view->denied()) {
            return $view;
        }

        return $reply->user_id === $user->id ? Response::allow() : Response::deny();
    }

    public function delete(User $user, QaReply $reply): Response
    {
        return $user->role === UserRole::Admin ? Response::allow() : $this->update($user, $reply);
    }
}
