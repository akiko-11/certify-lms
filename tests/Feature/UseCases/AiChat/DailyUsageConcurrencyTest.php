<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\AiChat;

use App\Models\AiChatConversation;
use App\Models\AiChatDailyUsage;
use App\Services\AiChat\GeminiClient;
use App\Services\AiChat\GeminiResult;
use App\UseCases\AiChat\SendMessageAction;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Tests\TestCase;

#[Group('external-api')]
#[Group('gemini')]
class DailyUsageConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private const USAGE_INSERT = 'insert into `ai_chat_daily_usages` ';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame('testing', DB::selectOne('SELECT DATABASE() AS name')->name);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_daily_usage_serializes_simultaneous_acceptance_across_conversations(bool $hasExistingUsage): void
    {
        Http::preventStrayRequests();
        $this->travelTo(Carbon::parse('2026-12-21 12:00:00 Asia/Tokyo'));
        config([
            'ai-chat.enabled' => true,
            'ai-chat.daily_limit' => 2,
            'ai-chat.auto_title' => false,
            'ai-chat.gemini.api_key' => 'test-only',
            'ai-chat.system_prompt' => 'Test {user_name}',
        ]);
        $this->mock(GeminiClient::class, function ($mock): void {
            $mock->shouldReceive('timeout')->andReturn(30);
            $mock->shouldReceive('generate')->once()->andReturn(new GeminiResult(content: '回答'));
        });
        $first = AiChatConversation::factory()->create();
        $second = AiChatConversation::factory()->for($first->user)->create();
        if ($hasExistingUsage) {
            AiChatDailyUsage::factory()->for($first->user)->create(['send_count' => 1]);
        }

        $worker = $this->worker($second);
        $observedWait = false;
        $started = false;
        $initialWaits = $this->rowLockWaitCount();
        DB::listen(function (QueryExecuted $query) use ($worker, $initialWaits, &$observedWait, &$started): void {
            if (! $started && str_starts_with($query->sql, self::USAGE_INSERT)) {
                $started = true;
                $worker->start();
                $observedWait = $this->waitForUsageInsert($worker, $initialWaits);
            }
        });

        try {
            app(SendMessageAction::class)($first->user, $first, '先行する質問');
            $this->assertTrue($observedWait, 'The child must reach the daily usage INSERT and wait for an InnoDB row lock.');
            $worker->wait();
            $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput());
            $this->assertStringContainsString('response='.($hasExistingUsage ? 429 : 200)."\n", $worker->getOutput());
            $this->assertSame(2, AiChatDailyUsage::query()->sole()->send_count);
            $this->assertSame(2, $first->messages()->count());
            $this->assertSame($hasExistingUsage ? 0 : 2, $second->messages()->count());
        } finally {
            $worker->stop(1);
            DB::disconnect();
        }
    }

    private function worker(AiChatConversation $conversation): Process
    {
        $script = <<<'WORKER'
            require 'vendor/autoload.php';
            $app = (new class { use Tests\CreatesApplication; })->createApplication();
            $db = $app->make('db')->connection();
            $session = $db->selectOne('SELECT DATABASE() AS name, CONNECTION_ID() AS id');
            if (! $app->environment('testing') || $db->getDriverName() !== 'mysql' || $session->name !== 'testing') {
                throw new RuntimeException('Unsafe worker database.');
            }
            Illuminate\Support\Facades\Http::preventStrayRequests();
            Illuminate\Support\Carbon::setTestNow(Illuminate\Support\Carbon::parse('2026-12-21 12:00:00 Asia/Tokyo'));
            $app['config']->set([
                'ai-chat.enabled' => true,
                'ai-chat.daily_limit' => 2,
                'ai-chat.auto_title' => false,
                'ai-chat.gemini.api_key' => 'test-only',
                'ai-chat.system_prompt' => 'Test {user_name}',
            ]);
            $app->instance(App\Services\AiChat\GeminiClient::class, new class extends App\Services\AiChat\GeminiClient {
                public function generate(array $payload): App\Services\AiChat\GeminiResult
                {
                    return new App\Services\AiChat\GeminiResult(content: '回答');
                }
            });
            $db->statement('SET SESSION innodb_lock_wait_timeout = 10');
            echo "connection={$session->id}\n";
            try {
                $conversation = App\Models\AiChatConversation::findOrFail($argv[1]);
                $app->make(App\UseCases\AiChat\SendMessageAction::class)($conversation->user, $conversation, '後続の質問');
                echo "response=200\n";
            } catch (Symfony\Component\HttpKernel\Exception\HttpException $exception) {
                echo 'response='.$exception->getStatusCode()."\n";
            }
            WORKER;

        return new Process(
            [PHP_BINARY, '-r', $script, $conversation->id],
            base_path(),
            ['APP_ENV' => 'testing', 'DB_DATABASE' => 'testing', 'MAIL_MAILER' => 'array', 'SESSION_DRIVER' => 'array', 'CACHE_DRIVER' => 'array'],
            timeout: 20,
        );
    }

    private function waitForUsageInsert(Process $worker, int $initialWaits): bool
    {
        $deadline = hrtime(true) + 5_000_000_000;
        do {
            if (! $worker->isRunning()) {
                return false;
            }

            if (preg_match('/^connection=(\d+)$/m', $worker->getOutput(), $connection)) {
                foreach (DB::select('SHOW FULL PROCESSLIST') as $session) {
                    if ((int) $session->Id === (int) $connection[1] && $session->db === 'testing'
                        && str_starts_with($session->Info ?? '', self::USAGE_INSERT)
                        && $this->rowLockWaitCount() > $initialWaits) {
                        return true;
                    }
                }
            }
            usleep(10_000);
        } while (hrtime(true) < $deadline);

        return false;
    }

    private function rowLockWaitCount(): int
    {
        return (int) DB::selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_row_lock_current_waits'")->Value;
    }
}
