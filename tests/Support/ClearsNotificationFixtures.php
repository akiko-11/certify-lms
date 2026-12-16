<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

trait ClearsNotificationFixtures
{
    protected function afterRefreshingDatabase(): void
    {
        $this->beforeApplicationDestroyed(function (): void {
            $this->assertSame('testing', DB::selectOne('SELECT DATABASE() AS name')->name);
            // These tables contain fixtures from DatabaseMigrations in this test only.
            foreach (['jobs', 'failed_jobs', 'notification_dispatches', 'notification_mail_claims', 'announcements'] as $table) {
                DB::table($table)->delete();
            }
        });
    }
}
