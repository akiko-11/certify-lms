<?php

declare(strict_types=1);

namespace App\Exceptions\Certification;

use RuntimeException;
use Throwable;

final class CertificatePdfException extends RuntimeException
{
    public const STORAGE_CHECK = 'storage_check';

    public const COLLISION = 'collision';

    public const GENERATION = 'generation';

    public const STORAGE_WRITE = 'storage_write';

    public const DELETION = 'deletion';

    public function __construct(public readonly string $operation, ?Throwable $previous = null)
    {
        $message = $operation === self::DELETION
            ? '修了証PDFの削除に失敗しました。'
            : '修了証の発行に失敗しました。時間をおいて再度お試しください。';

        parent::__construct($message, 0, $previous);
    }

    public function mayHaveWrittenFile(): bool
    {
        return $this->operation === self::STORAGE_WRITE;
    }
}
