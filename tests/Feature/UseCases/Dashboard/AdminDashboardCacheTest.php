<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Dashboard;

use App\Enums\EnrollmentStatus;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\MockExam;
use App\Models\MockExamSession;
use App\Models\User;
use App\Services\EnrollmentStatsService;
use App\Services\EnrollmentStatusChangeService;
use App\UseCases\Dashboard\FetchAdminDashboardAction;
use App\UseCases\Dashboard\ViewModels\AdminDashboardViewModel;
use App\UseCases\Enrollment\DestroyAction;
use App\UseCases\Enrollment\FailAction;
use App\UseCases\Enrollment\ReceiveCertificateAction;
use App\UseCases\Enrollment\ResumeAction;
use App\UseCases\Enrollment\StoreAction;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AdminDashboardCacheTest extends TestCase
{
    use DatabaseMigrations;

    private const KPI = 'test.dashboard.kpi';

    private const RATE = 'test.dashboard.rate';

    private const GENERATION = 'test.dashboard.generation';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'dashboard.admin_kpi_cache_key' => self::KPI,
            'dashboard.admin_completion_rate_cache_key' => self::RATE,
            'dashboard.admin_cache_generation_key' => self::GENERATION,
            'dashboard.admin_cache_ttl' => 300,
        ]);
        $this->admin = User::factory()->admin()->inProgress()->create();
    }

    public function test_admin_kpi_is_served_from_cache_on_second_fetch(): void
    {
        Enrollment::factory()->learning()->count(2)->create();
        $first = $this->fetch();
        Enrollment::factory()->learning()->count(3)->create();

        $second = $this->fetchWithoutQueries();

        $this->assertSame(2, $first->kpi['learning_count']);
        $this->assertSame($first->kpi, $second->kpi);
        $this->assertIsArray(Cache::get(self::KPI)['value']);
    }

    public function test_completion_rate_is_served_from_cache_on_second_fetch(): void
    {
        $certification = Certification::factory()->create();
        Enrollment::factory()->for($certification)->learning()->count(2)->create();
        $first = $this->fetch();
        Enrollment::factory()->for($certification)->passed()->create();

        $second = $this->fetchWithoutQueries();

        $this->assertSame(0.0, $first->completionRateByCertification->sole()['completion_rate']);
        $this->assertSame($first->completionRateByCertification->all(), $second->completionRateByCertification->all());
        $this->assertInstanceOf(Collection::class, Cache::get(self::RATE)['value']);
    }

    public function test_both_results_expire_at_the_configured_ttl(): void
    {
        config(['dashboard.admin_cache_ttl' => 12]);
        $certification = Certification::factory()->create();
        Enrollment::factory()->for($certification)->learning()->create();

        $this->freezeTime(function () use ($certification): void {
            $this->fetch();
            $generation = Cache::get(self::GENERATION);
            Enrollment::factory()->for($certification)->passed()->create();

            $this->travel(11)->seconds();
            $this->assertSame(1, $this->fetch()->kpi['total']);
            $this->assertSame(0.0, $this->fetch()->completionRateByCertification->sole()['completion_rate']);

            $this->travel(1)->seconds();
            $updated = $this->fetch();
            $this->assertSame(2, $updated->kpi['total']);
            $this->assertSame(0.5, $updated->completionRateByCertification->sole()['completion_rate']);
            $this->assertSame($generation, Cache::get(self::GENERATION));
        });
    }

    public function test_empty_results_are_cached_and_reused(): void
    {
        $first = $this->fetch();

        $this->assertTrue($first->isEmptyState);
        $this->assertSame(0, $first->kpi['total']);
        $this->assertTrue($first->completionRateByCertification->isEmpty());
        $this->assertCachesUseCurrentGeneration();
        $this->assertTrue($this->fetchWithoutQueries()->isEmptyState);
    }

    #[DataProvider('stateTransitions')]
    public function test_real_transition_invalidates_both_cached_results(
        string $operation,
        array $expectedCounts,
        float $expectedRate,
    ): void {
        $certification = Certification::factory()->published()->create();
        Enrollment::factory()->for($certification)->passed()->create();
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = null;

        if ($operation !== 'register') {
            $enrollment = Enrollment::factory()->for($student)->for($certification)->learning()->create([
                'status' => $operation === 'resume' ? EnrollmentStatus::Failed : EnrollmentStatus::Learning,
                'exam_date' => $operation === 'auto-fail' ? now()->subDay()->toDateString() : null,
            ]);
        }

        if ($operation === 'pass') {
            $exam = MockExam::factory()->for($certification)->create(['is_published' => true]);
            MockExamSession::factory()->for($enrollment)->for($exam)->create(['pass' => true]);
        }

        $this->fetch();
        $previousGeneration = $this->assertCachesUseCurrentGeneration();
        Cache::put('unrelated', 'keep', 300);

        match ($operation) {
            'register' => app(StoreAction::class)($student, ['certification_id' => $certification->id]),
            'pass' => app(ReceiveCertificateAction::class)($enrollment),
            'fail' => app(FailAction::class)($enrollment, $this->admin, null),
            'auto-fail' => $this->artisan('enrollments:fail-expired')->assertSuccessful(),
            'resume' => app(ResumeAction::class)($enrollment, $student),
            'destroy' => app(DestroyAction::class)($enrollment),
        };

        $this->assertNotSame($previousGeneration, Cache::get(self::GENERATION));
        $this->assertSame($previousGeneration, Cache::get(self::KPI)['generation']);
        $this->assertSame($previousGeneration, Cache::get(self::RATE)['generation']);
        $this->assertSame('keep', Cache::get('unrelated'));

        $after = $this->fetch();
        $this->assertSame($expectedCounts, array_intersect_key($after->kpi, $expectedCounts));
        $this->assertSame($expectedRate, $after->completionRateByCertification->sole()['completion_rate']);
        $this->assertCachesUseCurrentGeneration();
    }

    public static function stateTransitions(): array
    {
        return [
            'register' => ['register', ['learning_count' => 1, 'passed_count' => 1, 'failed_count' => 0], 0.5],
            'pass' => ['pass', ['learning_count' => 0, 'passed_count' => 2, 'failed_count' => 0], 1.0],
            'manual failure' => ['fail', ['learning_count' => 0, 'passed_count' => 1, 'failed_count' => 1], 0.5],
            'scheduled failure' => ['auto-fail', ['learning_count' => 0, 'passed_count' => 1, 'failed_count' => 1], 0.5],
            'resume' => ['resume', ['learning_count' => 1, 'passed_count' => 1, 'failed_count' => 0], 0.5],
            'withdraw from enrollment' => ['destroy', ['learning_count' => 0, 'passed_count' => 1, 'failed_count' => 0], 1.0],
        ];
    }

    #[DataProvider('transactionOutcomes')]
    public function test_outer_transaction_controls_invalidation(bool $commit): void
    {
        $enrollment = Enrollment::factory()->learning()->create();
        $this->fetch();
        $generation = $this->assertCachesUseCurrentGeneration();

        $connection = $enrollment->getConnection();
        $connection->beginTransaction();
        try {
            app(FailAction::class)($enrollment, $this->admin, null);
            $this->assertSame(1, $connection->transactionLevel());
            $this->assertSame($generation, $this->assertCachesUseCurrentGeneration());

            $inTransaction = $this->fetch();
            $this->assertSame(1, $inTransaction->kpi['failed_count']);
            $this->assertSame(0, Cache::get(self::KPI)['value']['failed_count']);
            $this->assertSame(0, Cache::get(self::RATE)['value']->sole()['failed']);
            $this->assertSame($generation, $this->assertCachesUseCurrentGeneration());

            if ($commit) {
                $connection->commit();
            } else {
                $connection->rollBack();
            }
        } finally {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack(0);
            }
        }

        if ($commit) {
            $this->assertNotSame($generation, Cache::get(self::GENERATION));
            $this->assertSame(1, $this->fetch()->kpi['failed_count']);
        } else {
            $this->assertSame(EnrollmentStatus::Learning, $enrollment->fresh()->status);
            $this->assertSame($generation, $this->assertCachesUseCurrentGeneration());
            $this->assertSame(0, $this->fetchWithoutQueries()->kpi['failed_count']);
        }
    }

    public static function transactionOutcomes(): array
    {
        return ['commit' => [true], 'rollback' => [false]];
    }

    public function test_logging_a_transition_outside_a_transaction_invalidates_both_results(): void
    {
        $enrollment = Enrollment::factory()->learning()->create();
        $this->fetch();
        $generation = $this->assertCachesUseCurrentGeneration();

        $enrollment->update(['status' => EnrollmentStatus::Passed]);
        app(EnrollmentStatusChangeService::class)->recordStatusChange(
            $enrollment,
            EnrollmentStatus::Learning,
            EnrollmentStatus::Passed,
            $this->admin,
        );

        $this->assertNotSame($generation, Cache::get(self::GENERATION));
        $after = $this->fetch();
        $this->assertSame(1, $after->kpi['passed_count']);
        $this->assertSame(1.0, $after->completionRateByCertification->sole()['completion_rate']);
        $this->assertCachesUseCurrentGeneration();
    }

    public function test_failed_aggregation_is_reported_once_and_retried_on_the_next_fetch(): void
    {
        $stats = $this->partialMock(EnrollmentStatsService::class);
        $stats->shouldReceive('adminKpi')->once()->andThrow(new RuntimeException('KPI query failed'));
        $stats->shouldReceive('adminKpi')->once()->passthru();
        $this->mock(ExceptionHandler::class)
            ->shouldReceive('report')->once()->with(Mockery::on(
                fn (RuntimeException $exception) => $exception->getMessage() === 'KPI query failed',
            ));

        $first = $this->fetch();

        $this->assertNull($first->kpi);
        $this->assertTrue($first->completionRateByCertification->isEmpty());
        $this->assertFalse(Cache::has(self::KPI));
        $this->assertTrue(Cache::has(self::RATE));
        $this->assertSame(0, $this->fetch()->kpi['total']);
        $this->assertCachesUseCurrentGeneration();
    }

    public function test_invalidation_failure_after_commit_does_not_fail_the_state_change(): void
    {
        $enrollment = Enrollment::factory()->learning()->create();
        $this->fetch();
        $generation = $this->assertCachesUseCurrentGeneration();
        $repository = Mockery::mock(Repository::class, [Cache::getStore()])->makePartial();
        $repository->shouldReceive('put')->once()->with(self::GENERATION, Mockery::type('string'), 86_400)->andReturnFalse();
        $this->app->instance('cache.store', $repository);
        $this->mock(ExceptionHandler::class)->shouldReceive('report')->once()->with(Mockery::type(RuntimeException::class))
            ->andThrow(new RuntimeException('error reporter unavailable'));

        $after = app(FailAction::class)($enrollment, $this->admin, null);

        $this->assertSame(EnrollmentStatus::Failed, $after->status);
        $this->assertSame(EnrollmentStatus::Failed, $enrollment->fresh()->status);
        $this->assertSame(0, $enrollment->getConnection()->transactionLevel());
        $this->assertSame($generation, $this->assertCachesUseCurrentGeneration());
    }

    private function assertCachesUseCurrentGeneration(): string
    {
        $generation = Cache::get(self::GENERATION);
        $this->assertIsString($generation);
        $this->assertSame($generation, Cache::get(self::KPI)['generation']);
        $this->assertSame($generation, Cache::get(self::RATE)['generation']);

        return $generation;
    }

    private function fetch(): AdminDashboardViewModel
    {
        return app(FetchAdminDashboardAction::class)($this->admin);
    }

    private function fetchWithoutQueries(): AdminDashboardViewModel
    {
        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        try {
            $view = $this->fetch();
            $this->assertSame([], $connection->getQueryLog());

            return $view;
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }
    }
}
