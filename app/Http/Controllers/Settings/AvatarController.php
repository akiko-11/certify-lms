<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\SettingsProfile\StoreAvatarRequest;
use App\UseCases\SettingsProfile\DestroyAvatarAction;
use App\UseCases\SettingsProfile\StoreAvatarAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class AvatarController extends Controller
{
    public function store(StoreAvatarRequest $request, StoreAvatarAction $action): RedirectResponse
    {
        $stored = $action($request->user(), $request->validated('avatar'), $request->extension());

        return redirect()->route('settings.profile.edit', ['tab' => 'profile'])
            ->with($stored ? 'success' : 'error', $stored ? 'アイコン画像を更新しました。' : 'アイコン画像を更新できませんでした。');
    }

    public function destroy(Request $request, DestroyAvatarAction $action): RedirectResponse
    {
        $response = redirect()->route('settings.profile.edit', ['tab' => 'profile']);

        return match ($action($request->user())) {
            true => $response->with('success', 'アイコン画像を削除しました。'),
            false => $response->with('error', 'アイコン画像を削除できませんでした。'),
            null => $response->with('error', '削除するアイコン画像がありません。'),
        };
    }
}
