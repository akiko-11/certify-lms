<?php

declare(strict_types=1);

namespace App\Http\Requests\MeetingQuota;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Crypt;

class CheckoutStoreRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $token = $this->input('purchase_token');
        $data = [];
        if (is_string($token) && strlen($token) <= 4096) {
            try {
                $data = json_decode(Crypt::decryptString($token), true);
            } catch (DecryptException) {
                // The validation rules reject a missing or modified token.
            }
        }

        $this->replace(is_array($data) && ($data['user_id'] ?? null) === $this->user()?->id ? $data : []);
    }

    public function rules(): array
    {
        return [
            'meeting_pack_id' => ['required', 'ulid'],
            'operation_id' => ['required', 'ulid'],
            'amount' => ['required', 'integer', 'between:50,1000000'],
            'quantity' => ['required', 'integer', 'between:1,100'],
        ];
    }

    protected function getRedirectUrl(): string
    {
        return route('meeting-quota.checkout.select');
    }
}
