<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateProfileRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class ProfileController extends Controller
{
    public function edit(Request $request): View
    {
        return view('settings.profile', ['user' => $request->user()]);
    }

    public function update(UpdateProfileRequest $request): RedirectResponse
    {
        $user = $request->user();
        $fields = $user->role === UserRole::Coach
            ? ['name', 'bio', 'meeting_url']
            : ['name', 'bio'];

        // メール・ロール・状態・他ユーザー ID 等の任意入力を更新対象に含めない。
        $user->update($request->safe()->only($fields));

        return redirect()->route('settings.profile.edit')->with('success', 'プロフィールを更新しました。');
    }
}
