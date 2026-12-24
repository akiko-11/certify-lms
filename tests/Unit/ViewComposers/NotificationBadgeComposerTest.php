<?php

declare(strict_types=1);

namespace Tests\Unit\ViewComposers;

use App\Models\User;
use App\View\Composers\NotificationBadgeComposer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Tests\TestCase;

class NotificationBadgeComposerTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_zero_when_unauthenticated(): void
    {
        $data = [];
        $view = $this->mockView(function ($name, $value) use (&$data): void {
            $data[$name] = $value;
        });

        (new NotificationBadgeComposer)->compose($view);

        $this->assertFalse($data['showNotificationLink']);
        $this->assertFalse($data['showNotificationPopover']);
        $this->assertSame(0, $data['notificationBadge']);
    }

    public function test_administrator_can_open_popover_without_counting_notifications(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $data = [];
        $view = $this->mockView(function ($name, $value) use (&$data): void {
            $data[$name] = $value;
        });
        $composer = new NotificationBadgeComposer;

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $composer->compose($view);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertFalse($data['showNotificationLink']);
        $this->assertTrue($data['showNotificationPopover']);
        $this->assertSame(0, $data['notificationBadge']);
        $this->assertSame([], $queries);
    }

    private function mockView(callable $onWith): View
    {
        $view = $this->createMock(View::class);
        $view->method('with')->willReturnCallback(function ($name, $value = null) use ($onWith) {
            $onWith($name, $value);

            return $name;
        });

        return $view;
    }
}
