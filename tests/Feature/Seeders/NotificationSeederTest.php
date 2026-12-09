<?php

declare(strict_types=1);

namespace Tests\Feature\Seeders;

use App\Models\CertificationCategory;
use App\Models\User;
use App\Services\NotificationVisibility;
use Database\Seeders\NotificationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

final class NotificationSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_notifications_are_idempotent_visible_and_do_not_trigger_mail(): void
    {
        Notification::fake();
        $student = User::factory()->student()->create(['email' => 'student@certify-lms.test']);
        $coach = User::factory()->coach()->create(['email' => 'coach@certify-lms.test']);
        $other = User::factory()->coach()->create(['email' => 'coach2@certify-lms.test']);
        User::factory()->admin()->create(['email' => 'admin@certify-lms.test']);
        CertificationCategory::factory()->create();
        $this->seed(NotificationSeeder::class);
        $visible = app(NotificationVisibility::class);

        foreach ([$student, $coach] as $recipient) {
            $this->assertSame(24, $visible->visibleTo($recipient)->count());
            $this->assertSame(14, $visible->visibleTo($recipient)->whereNull('read_at')->count());
            $this->assertCount(3, $visible->visibleTo($recipient)->distinct()->pluck('type'));
        }
        $this->assertSame(25, $student->notifications()->count());
        $this->assertSame(1, $visible->visibleTo($other)->count());
        $notice = $student->unreadNotifications()->firstOrFail();
        $notice->markAsRead();
        $this->seed(NotificationSeeder::class);

        $this->assertDatabaseCount('notifications', 50);
        $this->assertSame(13, $visible->visibleTo($student)->whereNull('read_at')->count());
        $this->assertEquals($notice->fresh()->read_at, $notice->read_at);
        $this->assertDatabaseCount('notification_mail_claims', 0);
        Notification::assertNothingSent();
    }
}
