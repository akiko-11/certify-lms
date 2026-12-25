<?php

declare(strict_types=1);

namespace App\Http\Requests\Certification;

use App\Enums\CertificationDifficulty;
use App\Enums\CertificationStatus;
use App\Http\Requests\SearchFilterRequest;
use App\Models\Certification;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

/**
 * admin 用資格マスタ一覧の絞り込みリクエスト。keyword / status / category / difficulty の 4 種フィルタ。
 */
class IndexRequest extends SearchFilterRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Certification::class) ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'keyword' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(CertificationStatus::class)],
            'category_id' => ['nullable', 'ulid', 'exists:certification_categories,id'],
            'difficulty' => ['nullable', Rule::enum(CertificationDifficulty::class)],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'keyword' => '検索キーワード',
            'status' => 'ステータス',
            'category_id' => 'カテゴリ',
            'difficulty' => '難易度',
            'page' => 'ページ番号',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'status.'.Enum::class => '有効なステータスを選択してください。',
            'difficulty.'.Enum::class => '有効な難易度を選択してください。',
        ];
    }
}
