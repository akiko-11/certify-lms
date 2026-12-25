<?php

declare(strict_types=1);

namespace App\Http\Requests\AiChat;

use App\Http\Requests\RestoresFormInput;

final class UpdateConversationRequest extends RestoresFormInput
{
    protected const TEXT_INPUT = ['title'];

    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('conversation'));
    }

    public function rules(): array
    {
        return ['title' => ['required', 'string', 'max:100', 'regex:/[^\p{Z}\s]/u']];
    }
}
