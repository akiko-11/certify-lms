<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

abstract class RestoresFormInput extends FormRequest
{
    protected const TEXT_INPUT = [];

    protected const NUMERIC_INPUT = [];

    protected function failedValidation(Validator $validator): void
    {
        if ($this->expectsJson()) {
            parent::failedValidation($validator);
        }

        $fields = array_intersect(array_merge(static::TEXT_INPUT, static::NUMERIC_INPUT), array_keys($this->rules()));
        $oldInput = array_filter(
            $this->only($fields),
            fn (mixed $value, string $key): bool => $value === null
                || is_string($value)
                || (is_int($value) && in_array($key, static::NUMERIC_INPUT, true)),
            ARRAY_FILTER_USE_BOTH,
        );

        $response = redirect()->to($this->getRedirectUrl())
            ->withInput($oldInput)
            ->withErrors($validator->errors(), $this->errorBag);

        throw new ValidationException($validator, $response, $this->errorBag);
    }
}
