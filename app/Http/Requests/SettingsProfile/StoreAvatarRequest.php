<?php

declare(strict_types=1);

namespace App\Http\Requests\SettingsProfile;

use Closure;
use finfo;
use Illuminate\Http\UploadedFile;
use Imagick;
use ImagickException;

final class StoreAvatarRequest extends SettingsProfileRequest
{
    private const EXTENSIONS = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
    ];

    private string $extension;

    public function rules(): array
    {
        return [
            'avatar' => [
                'bail', 'required', 'file', 'max:2048',
                function (string $attribute, UploadedFile $file, Closure $fail): void {
                    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file->getPathname());

                    if ($mime === false || ! str_starts_with($mime, 'image/')) {
                        $fail('有効な画像ファイルを選択してください。');

                        return;
                    }

                    if (! isset(self::EXTENSIONS[$mime])) {
                        $fail('アイコン画像はPNG、JPEG、WebP形式で選択してください。');

                        return;
                    }

                    if (! $this->canDecode($file, self::EXTENSIONS[$mime])) {
                        $fail('有効な画像ファイルを選択してください。');

                        return;
                    }

                    $this->extension = self::EXTENSIONS[$mime];
                },
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'avatar.required' => 'アイコン画像を選択してください。',
            'avatar.file' => 'アイコン画像はファイルを指定してください。',
            'avatar.max' => 'アイコン画像は2MB以内にしてください。',
            'avatar.uploaded' => 'アイコン画像のアップロードに失敗しました。',
        ];
    }

    public function extension(): string
    {
        return $this->extension;
    }

    private function canDecode(UploadedFile $file, string $extension): bool
    {
        if (! class_exists(Imagick::class)) {
            return false;
        }

        // Force the allowed decoder and use the server's temporary upload path.
        $image = new Imagick;

        try {
            return $image->readImage($extension.':'.$file->getPathname());
        } catch (ImagickException) {
            return false;
        } finally {
            $image->clear();
        }
    }
}
