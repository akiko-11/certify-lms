<?php

declare(strict_types=1);

namespace App\Http\Requests\SettingsProfile;

use Closure;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Validator;
use RuntimeException;
use ValueError;

final class UpdatePasswordRequest extends SettingsProfileRequest
{
    protected const TAB = 'password';

    private const PASSWORD_FIELDS = ['current_password', 'password', 'password_confirmation'];

    protected $errorBag = 'updatePassword';

    private string $verifiedHash;

    public function validationData(): array
    {
        return $this->isJson() ? $this->json()->all() : $this->request->all();
    }

    public function rules(): array
    {
        return [
            'current_password' => ['bail', 'required', 'string'],
            'password' => [
                'bail', 'required', 'string', 'min:8',
                static function (string $attribute, string $value, Closure $fail): void {
                    if (strlen($value) > 72) {
                        $fail('新しいパスワードは72バイト以内で入力してください。');
                    } elseif (str_contains($value, "\0")) {
                        $fail('新しいパスワードに使用できない文字が含まれています。');
                    }
                },
            ],
            'password_confirmation' => ['bail', 'required', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'current_password.required' => '現在のパスワードを入力してください。',
            'current_password.string' => '現在のパスワードは文字列で入力してください。',
            'password.required' => '新しいパスワードを入力してください。',
            'password.string' => '新しいパスワードは文字列で入力してください。',
            'password.min' => '新しいパスワードは8文字以上で入力してください。',
            'password_confirmation.required' => '新しいパスワード（確認）を入力してください。',
            'password_confirmation.string' => '新しいパスワード（確認）は文字列で入力してください。',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $errors = $validator->errors();
            if (array_intersect(self::PASSWORD_FIELDS, $this->query->keys()) !== []) {
                $errors->add('_input', '許可されていない項目が送信されています。');

                return;
            }

            $input = $validator->getData();

            if (! $errors->has('current_password')) {
                $hash = $this->user()->getAuthPassword();
                if (is_string($hash) && $this->matchesCurrentPassword($input['current_password'], $hash)) {
                    $this->verifiedHash = $hash;
                } else {
                    $errors->add('current_password', '現在のパスワードが正しくありません。');
                }
            }

            if (! $errors->has('password_confirmation') && is_string($input['password'] ?? null)
                && $input['password_confirmation'] !== $input['password']) {
                $errors->add('password_confirmation', '新しいパスワードと確認用パスワードが一致しません。');
            }
        });
    }

    public function verifiedHash(): string
    {
        return $this->verifiedHash;
    }

    private function matchesCurrentPassword(#[\SensitiveParameter] string $password, string $hash): bool
    {
        try {
            return ! str_contains($password, "\0") && Hash::check($password, $hash);
        } catch (RuntimeException|ValueError) {
            return false;
        }
    }
}
