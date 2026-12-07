<?php

declare(strict_types=1);

namespace App\Http\Requests\EnrollmentNote;

use App\Models\EnrollmentNote;

final class StoreRequest extends SaveRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', [EnrollmentNote::class, $this->route('enrollment')]);
    }
}
