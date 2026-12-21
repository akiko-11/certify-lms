<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\TrimStrings as Middleware;

class TrimStrings extends Middleware
{
    /**
     * The names of the attributes that should not be trimmed.
     *
     * @var array<int, string>
     */
    protected $except = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    protected function transform($key, $value): mixed
    {
        // Preserve whitespace so the optional first question can distinguish it from an empty field.
        if ($key === 'message' && request()->isMethod('POST') && request()->is('ai-chat/conversations')) {
            return $value;
        }

        return parent::transform($key, $value);
    }
}
