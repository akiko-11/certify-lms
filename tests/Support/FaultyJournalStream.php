<?php

declare(strict_types=1);

namespace Tests\Support;

/** In-memory stream fixture for deterministic failures in the journal operations. */
final class FaultyJournalStream
{
    public const SCHEME = 'fixture-journal';

    public static string $contents = '';

    public static ?string $fault = null;

    public mixed $context;

    private int $offset = 0;

    public function stream_open(): bool
    {
        return true;
    }

    public function stream_lock(int $operation): bool
    {
        return self::$fault !== 'lock';
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        $this->offset = $offset + ($whence === SEEK_END ? strlen(self::$contents) : 0);

        return true;
    }

    public function stream_tell(): int
    {
        return $this->offset;
    }

    public function stream_write(string $data): int
    {
        if (self::$fault === 'partial') {
            $data = $this->offset === 0 ? substr($data, 0, 3) : '';
        }
        self::$contents .= $data;
        $this->offset += strlen($data);

        return strlen($data);
    }

    public function stream_flush(): bool
    {
        return true;
    }

    public function stream_stat(): array
    {
        return ['size' => strlen(self::$contents)];
    }

    public function stream_read(int $count): string|false
    {
        if (self::$fault === 'read') {
            return false;
        }

        $data = substr(self::$contents, $this->offset, $count);
        $this->offset += strlen($data);

        return $data;
    }

    public function stream_eof(): bool
    {
        return $this->offset >= strlen(self::$contents);
    }

    public function stream_truncate(int $size): bool
    {
        if (self::$fault === 'truncate') {
            return false;
        }

        self::$contents = substr(self::$contents, 0, $size);

        return true;
    }
}
