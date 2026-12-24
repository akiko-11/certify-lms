<?php

declare(strict_types=1);

namespace App\Http\Requests\AiChat;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreConversationRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'source' => ['required', 'in:widget,full-screen'],
            'section_id' => ['nullable', 'prohibited_unless:source,widget', 'ulid'],
            'message' => ['required_if:source,widget', Rule::requiredIf(fn (): bool => is_string($this->input('message')) && $this->input('message') !== ''), 'nullable', 'string', 'max:2000', 'regex:/[^\p{Z}\s]/u'],
        ];
    }
}
