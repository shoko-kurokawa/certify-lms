<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\Fortify\UpdateUserPassword;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class PasswordController extends Controller
{
    public function update(Request $request, UpdateUserPassword $action): RedirectResponse
    {
        try {
            $action->update($request->user(), $request->only(['current_password', 'password', 'password_confirmation']));
        } catch (ValidationException $e) {
            // 参照元に関係なくパスワードタブへ戻し、既存の updatePassword エラーバッグにエラーを表示する。
            throw $e->redirectTo(route('settings.profile.edit', ['tab' => 'password']));
        }

        return redirect()->route('settings.profile.edit', ['tab' => 'password'])
            ->with('success', 'パスワードを変更しました。');
    }
}
