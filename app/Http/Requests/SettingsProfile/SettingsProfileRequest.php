<?php

declare(strict_types=1);

namespace App\Http\Requests\SettingsProfile;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

abstract class SettingsProfileRequest extends FormRequest
{
    protected const TAB = 'profile';

    protected function failedValidation(Validator $validator): void
    {
        throw $this->validationResponse(new ValidationException($validator));
    }

    public function validationResponse(ValidationException $exception): ValidationException
    {
        $exception->errorBag($this->errorBag);

        if ($this->expectsJson()) {
            return $exception;
        }

        $this->session()->forget(['errors', '_old_input', 'error']);

        $errors = $exception->validator->errors();
        $response = redirect()->route('settings.profile.edit', ['tab' => static::TAB])
            ->withErrors($errors, $this->errorBag);

        $oldInput = $this->oldInputForRedirect();
        if ($oldInput !== []) {
            $response->withInput($oldInput);
        }

        if ($errors->has('_input')) {
            $response->with('error', $errors->first('_input'));
        }

        $exception->response = $response;

        return $exception;
    }

    /** @return array<string, string|null> */
    protected function oldInputForRedirect(): array
    {
        return [];
    }
}
