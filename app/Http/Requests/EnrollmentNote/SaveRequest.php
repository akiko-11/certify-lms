<?php

declare(strict_types=1);

namespace App\Http\Requests\EnrollmentNote;

use App\Models\Enrollment;
use App\Models\EnrollmentNote;
use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

abstract class SaveRequest extends FormRequest
{
    private const FORM_FIELDS = ['body', '_token', '_method'];

    private const INVALID_BODY = 'メモ本文は文字列で入力してください。';

    private static function formStateKey(Enrollment|EnrollmentNote $subject): string
    {
        $form = $subject instanceof EnrollmentNote ? 'edit' : 'create';

        return 'enrollment-note-form.'.$form.'.'.$subject->getKey();
    }

    public static function restoreFormState(Enrollment|EnrollmentNote $subject): array
    {
        $session = session();
        $state = $session->get(self::formStateKey($subject), []);
        $notice = $state['errors']['_input'][0] ?? null;
        if ($notice !== null) {
            $session->now('error', $notice);
        }

        return $state;
    }

    protected function prepareForValidation(): void
    {
        $body = $this->input('body');
        if (is_string($body) && mb_check_encoding($body, 'UTF-8')) {
            $this->merge(['body' => preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $body) ?? $body]);
        }
    }

    public function rules(): array
    {
        return [
            'body' => [
                'bail',
                // required は空配列も未入力とみなすため、配列は string ルールまで通す。
                is_array($this->input('body')) ? 'present' : 'required',
                'string',
                static function (string $attribute, string $value, Closure $fail): void {
                    if (! mb_check_encoding($value, 'UTF-8')) {
                        $fail(self::INVALID_BODY);
                    }
                },
                'max:2000',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'body.required' => 'メモ本文を入力してください。',
            'body.string' => self::INVALID_BODY,
            'body.max' => 'メモ本文は2000文字以内で入力してください。',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(static function (Validator $validator): void {
            if (array_diff(array_keys($validator->getData()), self::FORM_FIELDS) !== []) {
                $validator->errors()->add('_input', '変更できない項目が指定されています。');
            }
        });
    }

    protected function failedValidation(Validator $validator): void
    {
        $errors = $validator->errors();
        if ($this->expectsJson()) {
            $messages = $errors->all();
            $message = array_shift($messages);
            if ($messages !== []) {
                $message .= '（ほか'.count($messages).'件のエラー）';
            }

            throw new ValidationException($validator, response()->json([
                'message' => $message,
                'errors' => $errors->getMessages(),
            ], 422));
        }

        $subject = $this->route('note') ?? $this->route('enrollment');
        $response = $subject instanceof EnrollmentNote
            ? redirect()->route('enrollment-notes.edit', $subject)
            : redirect()->route('enrollments.show', $subject);

        $body = $this->input('body');
        $response->with(self::formStateKey($subject), [
            'input' => is_string($body) && mb_check_encoding($body, 'UTF-8') ? ['body' => $body] : [],
            'errors' => $errors->getMessages(),
        ]);

        throw new ValidationException($validator, $response);
    }
}
