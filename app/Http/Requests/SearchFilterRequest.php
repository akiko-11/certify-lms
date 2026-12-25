<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

abstract class SearchFilterRequest extends FormRequest
{
    protected function failedValidation(Validator $validator): void
    {
        if ($this->expectsJson()) {
            parent::failedValidation($validator);
        }

        $filters = array_filter(
            $this->only(array_diff(array_keys($this->rules()), array_keys($validator->errors()->messages()))),
            fn (mixed $value): bool => is_string($value) || is_int($value),
        );

        $response = redirect()->route($this->route()->getName(), $filters)
            ->withErrors($validator->errors(), $this->errorBag);

        throw new ValidationException($validator, $response, $this->errorBag);
    }
}
