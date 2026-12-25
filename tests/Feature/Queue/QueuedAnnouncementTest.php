<?php

declare(strict_types=1);

namespace Tests\Feature\Queue;

use App\Enums\UserStatus;
use App\Models\Announcement;
use App\Models\Certification;
use App\Models\User;
use App\UseCases\Announcement\StoreAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

final class QueuedAnnouncementTest extends TestCase
{
    use RefreshDatabase;

    public function test_parent_confirmation_rolls_back_all_notices_on_second_insert(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->student()->count(2)->create();
        $announcement = self::accept($admin);
        $inserts = 0;
        DB::connection()->beforeExecuting(static function (string $sql) use (&$inserts): void {
            if (str_starts_with($sql, 'insert into `notifications`') && ++$inserts === 2) {
                throw new RuntimeException('Injected second notification failure');
            }
        });

        QueuedNotificationDeliveryTest::assertOneJobFailure(
            QueuedNotificationDeliveryTest::drain('announcement-fanout'), 'DispatchAnnouncementJob', RuntimeException::class
        );
        $this->assertNull($announcement->fresh()->dispatched_at);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseMissing('jobs', ['queue' => 'announcement-mail']);

        $this->assertSame([], QueuedNotificationDeliveryTest::drain('announcement-fanout', retry: true));
        $this->assertSame(2, $announcement->fresh()->dispatched_count);
        $this->assertDatabaseCount('notifications', 2);
    }

    public function test_child_enqueue_and_continuation_failures_do_not_advance_past_missing_work(): void
    {
        config(['notification_delivery.fanout_page_size' => 1]);
        $admin = User::factory()->admin()->create();
        $students = User::factory()->student()->count(2)->create()->sortBy('id')->values();
        $announcement = self::accept($admin);
        $failedInsert = 1;
        $inserts = 0;
        DB::connection()->beforeExecuting(static function (string $sql) use (&$failedInsert, &$inserts): void {
            if (str_starts_with($sql, 'insert into `jobs`') && ++$inserts === $failedInsert) {
                throw new RuntimeException('Injected fan-out push failure');
            }
        });

        QueuedNotificationDeliveryTest::assertOneJobFailure(
            QueuedNotificationDeliveryTest::drain('announcement-fanout'), 'DispatchAnnouncementJob', RuntimeException::class
        );
        $this->assertNull($announcement->fresh()->fanout_cursor);
        $this->assertSame(2, $announcement->fresh()->dispatched_count);
        $frozen = $announcement->fresh()->dispatched_at;
        User::factory()->student()->create();
        $students[1]->update(['status' => UserStatus::Withdrawn]);

        $failedInsert = $inserts + 2;
        QueuedNotificationDeliveryTest::assertOneJobFailure(
            QueuedNotificationDeliveryTest::drain('announcement-fanout', retry: true), 'DispatchAnnouncementJob', RuntimeException::class
        );
        $this->assertSame($students[0]->id, $announcement->fresh()->fanout_cursor);

        $this->assertSame([], QueuedNotificationDeliveryTest::drain('announcement-fanout', retry: true));
        $this->assertSame([], QueuedNotificationDeliveryTest::drain('announcement-mail'));
        $this->assertEquals($frozen, $announcement->fresh()->dispatched_at);
        $this->assertNotNull($announcement->fresh()->fanout_completed_at);
        $this->assertEqualsCanonicalizing($students->pluck('id')->all(), DB::table('notifications')->pluck('notifiable_id')->all());
        $this->assertCount(1, Mail::getSymfonyTransport()->messages());
    }

    public function test_no_eligible_student_still_confirms_the_announcement(): void
    {
        $announcement = self::accept(User::factory()->admin()->create());
        $this->assertSame([], QueuedNotificationDeliveryTest::drain('announcement-fanout'));
        $this->assertSame(0, $announcement->fresh()->dispatched_count);
        $this->assertNotNull($announcement->fresh()->dispatched_at);
        $this->assertNotNull($announcement->fresh()->fanout_completed_at);
        $this->assertDatabaseCount('jobs', 0);
    }

    #[TestWith(['certification', false])]
    #[TestWith(['certification', true])]
    #[TestWith(['user', false])]
    #[TestWith(['user', true])]
    public function test_confirmation_snapshots_current_names_and_preserves_missing_or_confirmed_names(
        string $targetType,
        bool $deleteTarget,
    ): void {
        $admin = User::factory()->admin()->create(['name' => '受付時の配信者']);
        $target = $targetType === 'certification'
            ? Certification::factory()->published()->create(['name' => '受付時の対象'])
            : User::factory()->student()->inProgress()->create(['name' => '受付時の対象']);
        $targetKey = $targetType === 'certification' ? 'target_certification' : 'target_user';
        $announcement = self::accept($admin, [
            'target_type' => $targetType,
            $targetKey.'_id' => $target->id,
        ]);

        $admin->update(['name' => '配信時の配信者']);
        $target->update(['name' => '配信時の対象']);
        if ($deleteTarget) {
            $target->delete();
        }

        $this->assertSame([], QueuedNotificationDeliveryTest::drain('announcement-fanout'));
        $confirmed = $announcement->refresh();
        $this->assertNotNull($confirmed->dispatched_at);
        $this->assertSame('配信時の配信者', $confirmed->created_by_name);
        $this->assertSame($deleteTarget ? '受付時の対象' : '配信時の対象', $confirmed->{$targetKey.'_name'});
        $this->assertSame(! $deleteTarget && $targetType === 'user' ? 1 : 0, $confirmed->dispatched_count);

        $admin->update(['name' => '配信後の配信者']);
        if (! $deleteTarget) {
            $target->update(['name' => '配信後の対象']);
        }
        $reconfirmed = app(StoreAction::class)->confirm($confirmed->id);
        $this->assertSame($confirmed->getAttributes(), $reconfirmed->getAttributes());
    }

    public static function accept(User $admin, array $overrides = []): Announcement
    {
        return app(StoreAction::class)($admin, $overrides + [
            'title' => '配信のお知らせ',
            'body' => '本文',
            'target_type' => 'all_students',
            'submission_token' => (string) Str::uuid(),
        ])['announcement'];
    }
}
