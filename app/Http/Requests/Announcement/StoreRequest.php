<?php

declare(strict_types=1);

namespace App\Http\Requests\Announcement;

use App\Enums\AnnouncementTargetType;
use App\Services\AnnouncementSubmissionToken;
use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class StoreRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $body = $this->input('body');

        if (is_string($body)) {
            $this->merge(['body' => str_replace(["\r\n", "\r"], "\n", $body)]);
        }
    }

    public function rules(): array
    {
        return [
            'title' => ['bail', 'required', 'string', 'max:200'],
            'body' => ['bail', 'required', 'string', 'max:5000'],
            'target_type' => ['bail', 'required', 'string', Rule::in(array_column(AnnouncementTargetType::cases(), 'value'))],
            'target_certification_id' => ['exclude_unless:target_type,certification', 'bail', 'required', 'string', 'ulid'],
            'target_user_id' => ['exclude_unless:target_type,user', 'bail', 'required', 'string', 'ulid'],
            'submission_token' => ['bail', 'required', 'string', function (string $attribute, string $value, Closure $fail): void {
                if (AnnouncementSubmissionToken::uuid($this->user(), $value) === null) {
                    $fail('配信フォームの有効性を確認できません。');
                }
            }],
        ];
    }

    public function messages(): array
    {
        return [
            'title.required' => is_array($this->input('title')) ? 'タイトルは文字列で入力してください。' : 'タイトルを入力してください。',
            'title.string' => 'タイトルは文字列で入力してください。',
            'title.max' => 'タイトルは200文字以内で入力してください。',
            'body.required' => is_array($this->input('body')) ? '本文は文字列で入力してください。' : '本文を入力してください。',
            'body.string' => '本文は文字列で入力してください。',
            'body.max' => '本文は5000文字以内で入力してください。',
            'target_type.required' => is_array($this->input('target_type')) ? '配信対象の指定が正しくありません。' : '配信対象を選択してください。',
            'target_type.string' => '配信対象の指定が正しくありません。',
            'target_type.in' => '配信対象の指定が正しくありません。',
            'target_certification_id.required' => is_array($this->input('target_certification_id')) ? '資格の指定が正しくありません。' : '対象資格を選択してください。',
            'target_certification_id.string' => '資格の指定が正しくありません。',
            'target_certification_id.ulid' => '資格の指定が正しくありません。',
            'target_user_id.required' => is_array($this->input('target_user_id')) ? '受講生の指定が正しくありません。' : '対象受講生を選択してください。',
            'target_user_id.string' => '受講生の指定が正しくありません。',
            'target_user_id.ulid' => '受講生の指定が正しくありません。',
            'submission_token.required' => '配信フォームの有効性を確認できません。',
            'submission_token.string' => '配信フォームの有効性を確認できません。',
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw $this->forResponse(new ValidationException($validator));
    }

    public function forResponse(ValidationException $failure): ValidationException
    {
        if (! $this->expectsJson()) {
            $failure->response = $this->backToForm()->withErrors($failure->validator);
            if ($failure->validator->errors()->has('submission_token')) {
                $failure->response->with('error', $failure->validator->errors()->first('submission_token'));
            }
        }

        return $failure;
    }

    public function backToForm(): RedirectResponse
    {
        $fields = ['title', 'body', 'target_type'];
        $requiredTarget = match ($this->input('target_type')) {
            AnnouncementTargetType::Certification->value => 'target_certification_id',
            AnnouncementTargetType::User->value => 'target_user_id',
            default => null,
        };

        if ($requiredTarget !== null) {
            $fields[] = $requiredTarget;
        }
        $token = $this->input('submission_token');
        if (is_string($token) && AnnouncementSubmissionToken::uuid($this->user(), $token) !== null) {
            $fields[] = 'submission_token';
        }

        return redirect()->route('admin.announcements.create')
            ->withInput(array_filter($this->only($fields), is_string(...)));
    }
}
