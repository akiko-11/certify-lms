<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Dashboard;

use App\Cache\AdminDashboardCache;
use App\Models\User;
use App\Services\EnrollmentStatsService;
use App\UseCases\Dashboard\FetchAdminDashboardAction;
use App\UseCases\Dashboard\ViewModels\AdminDashboardViewModel;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AdminDashboardFileCacheTest extends TestCase
{
    private const KPI = 'test.dashboard.kpi';

    private const RATE = 'test.dashboard.rate';

    private const GENERATION = 'test.dashboard.generation';

    private Filesystem $files;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->files = new Filesystem;
        $this->directory = sys_get_temp_dir().'/certify-admin-dashboard-'.Str::uuid();
        $this->files->makeDirectory($this->directory, 0700);

        config([
            'dashboard.admin_kpi_cache_key' => self::KPI,
            'dashboard.admin_completion_rate_cache_key' => self::RATE,
            'dashboard.admin_cache_generation_key' => self::GENERATION,
            'dashboard.admin_cache_ttl' => 300,
        ]);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->directory)) {
                $this->files->deleteDirectory($this->directory);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_file_cache_is_shared_and_a_missing_generation_cannot_revive_old_results(): void
    {
        $firstRepository = $this->repository();
        $this->stubStats(2, 3);
        $first = $this->fetch($firstRepository);

        $secondRepository = $this->repository();
        $originalGeneration = $secondRepository->get(self::GENERATION);
        $this->assertTrue(Str::isUuid($originalGeneration));
        $second = $this->fetch($secondRepository);
        $this->assertSame($first->kpi, $second->kpi);
        $this->assertInstanceOf(Collection::class, $second->completionRateByCertification);
        $this->assertSame($first->completionRateByCertification->all(), $second->completionRateByCertification->all());

        $this->assertTrue($secondRepository->forget(self::GENERATION));
        $this->assertTrue($firstRepository->has(self::KPI));
        $this->assertTrue($firstRepository->has(self::RATE));
        $after = $this->fetch($secondRepository);

        $this->assertSame(3, $after->kpi['learning_count']);
        $newGeneration = $firstRepository->get(self::GENERATION);
        $this->assertTrue(Str::isUuid($newGeneration));
        $this->assertNotSame($originalGeneration, $newGeneration);
        $this->assertSame($newGeneration, $firstRepository->get(self::KPI)['generation']);
        $this->assertSame($newGeneration, $firstRepository->get(self::RATE)['generation']);
    }

    #[DataProvider('generationWriters')]
    public function test_initialization_keeps_the_generation_written_while_its_read_was_in_progress(bool $invalidate): void
    {
        $firstRepository = $this->repository();
        $secondRepository = $this->repository();
        $writtenGeneration = null;
        $this->stubStats(2);

        $events = clone $this->app['events'];
        $firstRepository->setEventDispatcher($events);
        $events->listen(CacheMissed::class, function (CacheMissed $event) use ($secondRepository, $invalidate, &$writtenGeneration): void {
            if ($event->key !== self::GENERATION || $writtenGeneration !== null) {
                return;
            }

            $writer = new AdminDashboardCache($secondRepository);
            if ($invalidate) {
                $writer->invalidateAfterCommit(DB::connection());
            } else {
                $this->assertSame('ready', $writer->remember('another-entry', fn () => 'ready'));
            }

            $writtenGeneration = $secondRepository->get(self::GENERATION);
        });

        $this->fetch($firstRepository);

        $this->assertIsString($writtenGeneration);
        $this->assertSame($writtenGeneration, $secondRepository->get(self::GENERATION));
        $this->assertSame($writtenGeneration, $secondRepository->get(self::KPI)['generation']);
        $this->assertSame($writtenGeneration, $secondRepository->get(self::RATE)['generation']);
    }

    public static function generationWriters(): array
    {
        return ['competing initialization' => [false], 'invalidation' => [true]];
    }

    public function test_an_aggregation_started_under_an_old_generation_is_not_saved_if_it_already_rotated(): void
    {
        $repository = $this->repository();
        $writer = $this->repository();
        $newGeneration = (string) Str::uuid();
        $stats = $this->mock(EnrollmentStatsService::class);
        $stats->shouldReceive('adminKpi')->once()->andReturnUsing(function () use ($writer, $newGeneration): array {
            $writer->forever(self::GENERATION, $newGeneration);

            return $this->kpi(2);
        });
        $stats->shouldReceive('completionRateByCertification')->once()->andReturn(collect());

        $this->assertSame(2, $this->fetch($repository)->kpi['learning_count']);

        $this->assertFalse($writer->has(self::KPI));
        $this->assertSame($newGeneration, $writer->get(self::RATE)['generation']);
    }

    public function test_a_late_file_write_cannot_revive_an_old_generation(): void
    {
        $observer = $this->repository();
        $slowWriter = Mockery::mock(Repository::class, [$this->repository()->getStore()])->makePartial();
        $newGeneration = (string) Str::uuid();
        $this->stubStats(2, 3);
        $slowWriter->shouldReceive('put')->once()->with(self::KPI, Mockery::type('array'), 300)
            ->andReturnUsing(function ($key, $value, $ttl) use ($observer, $newGeneration): bool {
                $this->assertTrue($observer->forever(self::GENERATION, $newGeneration));

                return $observer->put($key, $value, $ttl);
            });

        $this->fetch($slowWriter);

        $this->assertNotSame($newGeneration, $observer->get(self::KPI)['generation']);
        $this->assertSame(2, $observer->get(self::KPI)['value']['learning_count']);
        $this->assertSame(3, $this->fetch($observer)->kpi['learning_count']);
        $this->assertSame($newGeneration, $observer->get(self::KPI)['generation']);
    }

    #[DataProvider('storeFailures')]
    public function test_store_failure_uses_the_aggregation_once_per_section(string $failure): void
    {
        $repository = Mockery::mock(Repository::class, [$this->repository()->getStore()])->makePartial();
        $this->stubStats(2);
        $this->mock(ExceptionHandler::class)->shouldReceive('report')->twice()->with(Mockery::type(RuntimeException::class));

        match ($failure) {
            'read' => $repository->shouldReceive('get')->with(self::GENERATION)
                ->twice()->andThrow(new RuntimeException('cache read failed')),
            'initialize' => $repository->shouldReceive('add')->with(self::GENERATION, Mockery::type('string'), Mockery::type('int'))
                ->twice()->andReturnFalse(),
            'write false' => $repository->shouldReceive('put')->with(Mockery::anyOf(self::KPI, self::RATE), Mockery::type('array'), 300)
                ->twice()->andReturnFalse(),
            'write exception' => $repository->shouldReceive('put')->with(Mockery::anyOf(self::KPI, self::RATE), Mockery::type('array'), 300)
                ->twice()->andThrow(new RuntimeException('cache write failed')),
        };

        $view = $this->fetch($repository);

        $this->assertSame(2, $view->kpi['learning_count']);
        $this->assertTrue($view->completionRateByCertification->isEmpty());
    }

    public static function storeFailures(): array
    {
        return [
            'read exception' => ['read'],
            'initialization returns false' => ['initialize'],
            'write returns false' => ['write false'],
            'write exception' => ['write exception'],
        ];
    }

    public function test_invalid_ttl_keeps_the_finite_default(): void
    {
        config(['dashboard.admin_cache_ttl' => '-5']);
        $repository = $this->repository();
        $this->stubStats(2, 3);

        $this->freezeTime(function () use ($repository): void {
            $this->assertSame(2, $this->fetch($repository)->kpi['learning_count']);
            $this->travel(299)->seconds();
            $this->assertSame(2, $this->fetch($repository)->kpi['learning_count']);
            $this->travel(1)->seconds();
            $this->assertSame(3, $this->fetch($repository)->kpi['learning_count']);
        });
    }

    private function repository(): Repository
    {
        return new Repository(new FileStore($this->files, $this->directory));
    }

    private function fetch(Repository $repository): AdminDashboardViewModel
    {
        $this->app->instance('cache.store', $repository);

        return app(FetchAdminDashboardAction::class)(new User);
    }

    private function stubStats(int ...$totals): void
    {
        $stats = $this->mock(EnrollmentStatsService::class);
        $stats->shouldReceive('adminKpi')->times(count($totals))
            ->andReturnValues(array_map($this->kpi(...), $totals));
        $stats->shouldReceive('completionRateByCertification')->andReturn(collect());
    }

    private function kpi(int $learning): array
    {
        return [
            'learning_count' => $learning,
            'passed_count' => 0,
            'failed_count' => 0,
            'total' => $learning,
            'by_certification' => [],
        ];
    }
}
