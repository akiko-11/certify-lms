<?php

declare(strict_types=1);

namespace App\Cache;

use Closure;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class AdminDashboardCache
{
    private const DEFAULT_TTL = 300;

    public function __construct(private readonly Repository $cache) {}

    /**
     * @template TValue
     *
     * @param Closure(): TValue $fetch
     *
     * @return TValue
     */
    public function remember(string $key, Closure $fetch): mixed
    {
        // The aggregate queries use the default connection.
        if (DB::connection()->transactionLevel() > 0) {
            return $fetch();
        }

        $ttl = $this->ttl();

        try {
            $generation = $this->currentGeneration($ttl);
            $stored = $this->cache->get($key);

            if (is_array($stored)
                && ($stored['generation'] ?? null) === $generation
                && isset($stored['value'])
                && $this->cache->get($this->generationKey()) === $generation) {
                return $stored['value'];
            }
        } catch (Throwable $exception) {
            $this->reportFailure($exception);

            return $fetch();
        }

        // Let the Action handle aggregate exceptions without retrying the query.
        $value = $fetch();

        try {
            if ($this->cache->get($this->generationKey()) === $generation
                && ! $this->cache->put($key, ['generation' => $generation, 'value' => $value], $ttl)) {
                throw new RuntimeException("Failed to store admin dashboard cache entry [{$key}].");
            }
        } catch (Throwable $exception) {
            $this->reportFailure($exception);
        }

        return $value;
    }

    public function invalidateAfterCommit(Connection $connection): void
    {
        if ($connection->transactionLevel() > 0) {
            $connection->afterCommit($this->invalidate(...));

            return;
        }

        $this->invalidate();
    }

    private function invalidate(): void
    {
        try {
            if (! $this->cache->put($this->generationKey(), (string) Str::uuid(), $this->generationTtl($this->ttl()))) {
                throw new RuntimeException('Failed to update the admin dashboard cache generation.');
            }
        } catch (Throwable $exception) {
            $this->reportFailure($exception);
        }
    }

    private function reportFailure(Throwable $exception): void
    {
        try {
            report($exception);
        } catch (Throwable) {
            // Reporting can use the same failing filesystem as the cache.
        }
    }

    private function currentGeneration(int $ttl): string
    {
        $key = $this->generationKey();
        $generation = $this->cache->get($key);

        if ($generation === null) {
            // Another initializer or an invalidation may have won. Read back the actual value.
            $this->cache->add($key, (string) Str::uuid(), $this->generationTtl($ttl));
            $generation = $this->cache->get($key);
        }

        if (! is_string($generation) || ! Str::isUuid($generation)) {
            throw new RuntimeException('Failed to read an admin dashboard cache generation.');
        }

        return $generation;
    }

    private function generationKey(): string
    {
        return config('dashboard.admin_cache_generation_key');
    }

    private function generationTtl(int $ttl): int
    {
        return max(86_400, $ttl + 1);
    }

    private function ttl(): int
    {
        $configured = config('dashboard.admin_cache_ttl');

        if (! is_int($configured) && ! is_string($configured)) {
            return self::DEFAULT_TTL;
        }

        // Leave room for the generation TTL within a signed 32-bit cache TTL.
        return filter_var($configured, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 2_147_483_646],
        ]) ?: self::DEFAULT_TTL;
    }
}
