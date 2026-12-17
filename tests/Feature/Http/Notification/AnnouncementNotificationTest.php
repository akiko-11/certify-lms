<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Enums\UserStatus;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use App\Notifications\BusinessNotificationMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Feature\Queue\QueuedNotificationDeliveryTest;
use Tests\Support\CreatesBusinessNotifications;
use Tests\TestCase;

final class AnnouncementNotificationTest extends TestCase
{
    use CreatesBusinessNotifications, RefreshDatabase;

    public function test_owner_can_read_after_graduation_and_changes_to_certification_and_enrollment(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $enrollment = Enrollment::factory()->learning()->create();
        $student = $enrollment->user;
        $this->dispatch($admin, [
            'target_type' => 'certification',
            'target_certification_id' => $enrollment->certification_id,
            'body' => "1行目\n<b>2行目</b>",
        ]);
        $notification = $student->notifications()->sole();
        $path = '/notifications/'.$notification->id;
        $enrollment->certification->update(['status' => 'archived']);
        $enrollment->delete();
        $student->update(['status' => UserStatus::Graduated]);
        $this->actingAs($student)->get('/notifications?tab=unread')->assertOk()->assertViewHas('unreadCount', 1)
            ->assertSee('通知 (1 件未読)');
        $this->call('HEAD', $path)->assertOk();
        $this->assertNull($notification->fresh()->read_at);
        $this->get($path)->assertOk()->assertSee("1行目\n<b>2行目</b>");
        $readAt = $notification->fresh()->read_at;
        $this->assertNotNull($readAt);
        $this->travel(2)->minutes();
        $this->post($path.'/read')->assertRedirect($path);
        $this->get($path)->assertOk();
        $this->assertEquals($readAt, $notification->fresh()->read_at);
        $this->get('/notifications?tab=unread')->assertViewHas('unreadCount', 0);
    }

    public function test_detail_owner_type_and_existing_source_are_checked_before_read(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->create();
        $other = User::factory()->student()->create();
        $this->dispatch($admin);
        $notification = $student->notifications()->sole();
        $path = '/notifications/'.$notification->id;

        $this->actingAs($other)->get($path)->assertForbidden();
        $this->post($path.'/read')->assertForbidden();
        $this->get('/notifications/'.Str::uuid())->assertNotFound();
        $this->assertNull($notification->fresh()->read_at);
        $this->actingAs($admin)->get($path)->assertForbidden();
        $this->app['auth']->logout();
        $this->get($path)->assertRedirect(route('login'));
        $this->assertSame(url($path), session('url.intended'));

        $this->actingAs($student);
        $notification->update(['type' => 'meeting_reserved']);
        $this->get($path)->assertNotFound();
        $notification->update(['type' => 'admin_announcement', 'source_id' => (string) Str::ulid()]);
        $this->get($path)->assertNotFound();
        $this->assertNull($notification->fresh()->read_at);
    }

    public function test_read_all_includes_announcement_and_keeps_first_read_time(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->create();
        $this->dispatch($admin, ['title' => '一件目のお知らせ']);
        $this->dispatch($admin, ['title' => '二件目のお知らせ']);
        $meeting = Meeting::factory()->forStudent($student)->create();
        $businessNotice = $this->notice($student, 'meeting_reserved', $meeting->id);
        $this->actingAs($student)->get('/notifications')->assertOk()->assertViewHas('unreadCount', 3)
            ->assertSee('通知 (3 件未読)')->assertSee('一件目のお知らせ')->assertSee('二件目のお知らせ')->assertSee('確認用通知');
        $first = $student->notifications()->where('type', 'admin_announcement')->firstOrFail();
        $this->post('/notifications/'.$first->id.'/read')->assertRedirect('/notifications/'.$first->id);
        $firstRead = $first->fresh()->read_at;
        $this->travel(1)->minutes();
        $this->post('/notifications/read-all')->assertRedirect('/notifications');
        $this->assertEquals($firstRead, $first->fresh()->read_at);
        $this->assertNotNull($businessNotice->fresh()->read_at);
        $this->assertSame(0, $student->unreadNotifications()->count());
        $this->get('/notifications')->assertViewHas('unreadCount', 0);
    }

    public function test_mail_uses_the_same_literal_summary_and_the_configured_notification_url(): void
    {
        Notification::fake();
        config(['app.url' => 'https://lms.example.test:8443/platform']);
        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->create();
        $title = "[見出し](https://outside.example.test)\n<b>見出し</b>";
        $body = "<b>本文</b>\n![画像](https://outside.example.test) ".str_repeat('続', 180);
        $this->dispatch($admin, ['title' => $title, 'body' => $body]);
        $notification = $student->notifications()->sole();
        $summary = $notification->data['message'];
        Notification::assertSentTo($student, BusinessNotificationMail::class, function (BusinessNotificationMail $mail) use ($student, $notification, $summary): bool {
            $message = $mail->toMail($student);
            $this->assertSame('【Certify LMS】[見出し](https://outside.example.test) <b>見出し</b>', $message->subject);
            $this->assertSame('https://lms.example.test:8443/platform/notifications/'.$notification->id, $message->actionUrl);
            $this->assertLessThanOrEqual(120, mb_strlen($summary));
            $wire = app(MailChannel::class)->send($student, $mail)->getOriginalMessage();
            $html = $wire->getHtmlBody();
            $this->assertStringNotContainsString('href="https://outside.example.test', $html);
            $this->assertStringNotContainsString('src="https://outside.example.test', $html);
            $this->assertStringContainsString('<b>見出し</b>', html_entity_decode(strip_tags($html)));
            $this->assertStringContainsString($summary, html_entity_decode(strip_tags($html)));
            $this->assertStringContainsString($summary, $wire->getTextBody());
            $this->assertStringContainsString('<b>見出し</b>', $wire->getTextBody());

            return true;
        });
        $this->assertSame($body, $notification->data['body']);
        $this->assertNull(DB::table('notifications')->sole()->read_at);
    }

    private function dispatch(User $admin, array $overrides = []): void
    {
        $uuid = (string) Str::uuid();
        $this->actingAs($admin)->post('/admin/announcements', array_replace([
            'title' => '通知タイトル',
            'body' => '通知本文',
            'target_type' => 'all_students',
            'submission_token' => $uuid.':'.hash_hmac('sha256', $uuid.':'.$admin->id, config('app.key')),
        ], $overrides))->assertSessionHas('success');
        QueuedNotificationDeliveryTest::bridgeNotificationFake();
        $this->assertSame([], QueuedNotificationDeliveryTest::drain('announcement-fanout'));
        $this->assertSame([], QueuedNotificationDeliveryTest::drain('announcement-mail'));
    }
}
