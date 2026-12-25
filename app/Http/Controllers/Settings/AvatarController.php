<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\StoreAvatarRequest;
use App\UseCases\Settings\AvatarStorageAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class AvatarController extends Controller
{
    public function store(StoreAvatarRequest $request, AvatarStorageAction $action): RedirectResponse
    {
        $action->replace($request->user(), $request->file('avatar'));

        return redirect()->route('settings.profile.edit')->with('success', 'アイコン画像を更新しました。');
    }

    public function destroy(Request $request, AvatarStorageAction $action): RedirectResponse
    {
        $action->remove($request->user());

        return redirect()->route('settings.profile.edit')->with('success', 'アイコン画像を削除しました。');
    }
}
