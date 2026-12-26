<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Certificate;
use App\Models\User;

class CertificatePolicy
{
    public function download(User $auth, Certificate $certificate): bool
    {
        if ($auth->trashed() || $auth->status === UserStatus::Withdrawn) {
            return false;
        }

        return match ($auth->role) {
            UserRole::Admin => true,
            UserRole::Coach => $certificate->certification->coaches()->where('users.id', $auth->id)->exists(),
            UserRole::Student => $certificate->user_id === $auth->id
                && in_array($auth->status, [UserStatus::InProgress, UserStatus::Graduated], true),
        };
    }
}
