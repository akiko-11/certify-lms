<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\SettingsProfile\UpdatePasswordRequest;
use App\UseCases\SettingsProfile\UpdatePasswordAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;

final class PasswordController extends Controller
{
    public function update(UpdatePasswordRequest $request, UpdatePasswordAction $action): RedirectResponse
    {
        try {
            $action($request->user(), $request->verifiedHash(), $request->validated('password'));
        } catch (ValidationException $exception) {
            throw $request->validationResponse($exception);
        }

        return redirect()->route('settings.profile.edit', ['tab' => 'password'])
            ->with('success', 'パスワードを変更しました。');
    }
}
