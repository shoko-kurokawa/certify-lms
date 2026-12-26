<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureAiChatAvailable
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('ai-chat.enabled'), 404);
        abort_unless($request->user()?->role === UserRole::Student
            && $request->user()?->status === UserStatus::InProgress, 403);

        return $next($request);
    }
}
