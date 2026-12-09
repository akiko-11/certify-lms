<?php

declare(strict_types=1);

namespace App\Http\Requests\Notification;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

final class IndexRequest extends FormRequest
{
    public function tab(): string
    {
        return $this->query('tab') === 'unread' ? 'unread' : 'all';
    }

    public function rules(): array
    {
        return ['page' => ['sometimes', 'required', 'regex:/^[0-9]*[1-9][0-9]*$/D']];
    }

    public function messages(): array
    {
        return ['page.required' => 'ページ番号には1以上の整数を指定してください。', 'page.regex' => 'ページ番号には1以上の整数を指定してください。'];
    }

    protected function failedValidation(Validator $validator): void
    {
        if ($this->expectsJson()) {
            parent::failedValidation($validator);
        }

        throw new HttpResponseException(redirect()->route('notifications.index', ['tab' => $this->tab()])
            ->withErrors($validator)
            ->with('error', $validator->errors()->first('page')));
    }
}
