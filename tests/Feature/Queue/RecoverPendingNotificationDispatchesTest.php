<?php

declare(strict_types=1);

namespace Tests\Feature\Queue;

use App\Models\QaThread;
use App\Models\User;
use App\UseCases\QaReply\StoreAction;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\ClearsNotificationFixtures;
use Tests\TestCase;

final class RecoverPendingNotificationDispatchesTest extends TestCase
{
    use ClearsNotificationFixtures, DatabaseMigrations {
        ClearsNotificationFixtures::afterRefreshingDatabase insteadof DatabaseMigrations;
    }

    public function test_post_commit_insert_failure_is_recovered_without_rolling_back_the_reply(): void
    {
        $thread = QaThread::factory()->create();
        $answerer = User::factory()->student()->create();
        $reject = true;
        DB::connection()->beforeExecuting(static function (string $sql) use (&$reject): void {
            if ($reject && str_starts_with($sql, 'insert into `jobs`')) {
                throw new RuntimeException('Injected enqueue failure');
            }
        });

        $reply = app(StoreAction::class)($thread, $answerer, ['body' => '保存済みの回答']);
        $this->assertModelExists($reply);
        $this->assertDatabaseHas('notification_dispatches', ['source_id' => $reply->id, 'enqueued_at' => null]);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);

        $reject = false;
        $this->artisan('notifications:enqueue-pending')->assertSuccessful();
        $this->artisan('notifications:enqueue-pending')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 1);
        $this->assertSame([], QueuedNotificationDeliveryTest::drain());
        $this->assertDatabaseCount('notifications', 1);
    }
}
