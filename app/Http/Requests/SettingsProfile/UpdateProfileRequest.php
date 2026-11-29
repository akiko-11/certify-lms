<?php

declare(strict_types=1);

namespace App\Http\Requests\SettingsProfile;

use App\Enums\UserRole;
use Closure;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

final class UpdateProfileRequest extends SettingsProfileRequest
{
    private const FIELDS = ['name', 'bio', 'email', 'meeting_url', '_method', '_token'];

    public function authorize(): bool
    {
        return $this->user()->role === UserRole::Coach || ! $this->has('meeting_url');
    }

    protected function prepareForValidation(): void
    {
        $input = [];
        foreach ($this->only(['name', 'bio', 'meeting_url']) as $field => $value) {
            if (is_string($value) && mb_check_encoding($value, 'UTF-8')) {
                $trimmed = preg_replace('~^[\s\x{FEFF}\x{200B}]+|[\s\x{FEFF}\x{200B}]+$~u', '', $value) ?? trim($value);
                $input[$field] = $trimmed === '' ? null : $trimmed;
            }
        }

        $this->merge($input);
    }

    public function rules(): array
    {
        $rules = [
            'name' => ['bail', 'required', 'string', $this->validateUtf8(...), 'max:50'],
            'bio' => ['bail', 'nullable', 'string', $this->validateUtf8(...), 'max:1000'],
        ];

        if ($this->user()->role === UserRole::Coach) {
            $rules['meeting_url'] = [
                'bail', 'required', 'string', $this->validateUtf8(...), 'max:500', 'url',
                static function (string $attribute, string $value, Closure $fail): void {
                    if (! Str::isUrl($value, ['https'])) {
                        $fail('固定面談URLはHTTPS形式で入力してください。');
                    }
                },
            ];
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'name.required' => '氏名を入力してください。',
            'name.string' => '氏名は文字列で入力してください。',
            'name.max' => '氏名は50文字以内で入力してください。',
            'bio.string' => '自己紹介は文字列で入力してください。',
            'bio.max' => '自己紹介は1000文字以内で入力してください。',
            'meeting_url.required' => '固定面談URLを入力してください。',
            'meeting_url.string' => '固定面談URLは文字列で入力してください。',
            'meeting_url.url' => '固定面談URLは正しいURL形式で入力してください。',
            'meeting_url.max' => '固定面談URLは500文字以内で入力してください。',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->has('email') && $this->input('email') !== $this->user()->email) {
                $validator->errors()->add('email', 'メールアドレスは変更できません。');
            }

            if (array_diff($this->keys(), self::FIELDS) !== []) {
                $validator->errors()->add('_input', '許可されていない項目が送信されています。');
            }
        });
    }

    protected function oldInputForRedirect(): array
    {
        $fields = ['name', 'bio'];
        if ($this->user()->role === UserRole::Coach) {
            $fields[] = 'meeting_url';
        }

        return array_filter(
            $this->only($fields),
            static fn (mixed $value): bool => $value === null || (is_string($value) && mb_check_encoding($value, 'UTF-8')),
        );
    }

    private function validateUtf8(string $attribute, string $value, Closure $fail): void
    {
        if (! mb_check_encoding($value, 'UTF-8')) {
            $fail($this->messages()[$attribute.'.string']);
        }
    }
}
