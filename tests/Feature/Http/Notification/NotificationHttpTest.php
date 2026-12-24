<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Enums\CertificationStatus;
use App\Models\Certification;
use App\Models\Meeting;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CreatesBusinessNotifications;
use Tests\TestCase;

final class NotificationHttpTest extends TestCase
{
    use CreatesBusinessNotifications, RefreshDatabase;

    public function test_guest_redirects_and_admin_has_an_empty_popover_without_web_notification_access(): void
    {
        $this->get('/notifications')->assertRedirect(route('login'));
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->get('/notifications')->assertForbidden();
        $this->post('/notifications/read-all')->assertForbidden();
        $response = $this->get('/dashboard')->assertOk()->assertDontSee('href="'.url('/notifications').'"', false);
        $document = new DOMDocument;
        $this->assertTrue($document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET));
        $xpath = new DOMXPath($document);
        $bell = '//button[@data-notification-popover-trigger and @type="button" and not(@href) and @aria-controls="notification-popover-panel"]';
        $panel = '//*[@id="notification-popover-panel" and @data-notification-popover-panel]';

        $this->assertSame(1.0, $xpath->evaluate('count('.$bell.')'));
        $this->assertSame(1.0, $xpath->evaluate('count('.$bell.'//*[@data-notification-popover-badge and @hidden and normalize-space(.)="0"])'));
        $this->assertSame(1.0, $xpath->evaluate('count('.$panel.')'));
        $this->assertSame(1.0, $xpath->evaluate('count('.$panel.'//button[@data-notification-popover-mark-all and @disabled])'));
        $this->assertSame(0.0, $xpath->evaluate('count('.$panel.'//*[@data-notification-popover-footer-link])'));
    }

    public function test_owner_scope_status_codes_and_first_read_time(): void
    {
        $student = User::factory()->student()->create();
        $coach = User::factory()->coach()->create();
        $meeting = Meeting::factory()->forStudent($student)->forCoach($coach)->create();
        $own = $this->notice($student, 'meeting_canceled', $meeting->id);
        $other = $this->notice($coach, 'meeting_reserved', $meeting->id);
        $this->actingAs($student)->post('/notifications/'.$other->id.'/read')->assertForbidden();
        $this->post('/notifications/'.Str::uuid().'/read')->assertNotFound();
        $this->get('/notifications')->assertOk();
        $this->assertNull($own->fresh()->read_at);
        $this->post('/notifications/'.$own->id.'/read')->assertRedirect(route('meetings.show', $meeting));
        $readAt = $own->fresh()->read_at;
        $this->assertNotNull($readAt);
        $this->travel(2)->minutes();
        $this->post('/notifications/'.$own->id.'/read')->assertRedirect(route('meetings.show', $meeting));
        $this->assertEquals($readAt, $own->fresh()->read_at);
        $this->assertNull($other->fresh()->read_at);
    }

    public function test_visible_pagination_order_tab_and_unread_count_are_consistent(): void
    {
        $student = User::factory()->student()->create();
        $time = now()->subMinute();
        $ids = [];
        for ($i = 1; $i <= 22; $i++) {
            $meeting = Meeting::factory()->forStudent($student)->create();
            $id = sprintf('00000000-0000-4000-8000-%012d', $i);
            $this->notice($student, 'meeting_canceled', $meeting->id, ['id' => $id, 'created_at' => $time]);
            $ids[] = $id;
        }
        $this->notice($student, 'meeting_canceled', Meeting::factory()->create()->id);
        $this->actingAs($student)->get('/notifications?tab[]=unread')
            ->assertOk()->assertViewHas('tab', 'all')
            ->assertViewHas('unreadCount', 22)
            ->assertSee('通知 (22 件未読)')
            ->assertViewHas('notifications', fn ($page) => $page->total() === 22 && $page->pluck('id')->all() === array_slice(array_reverse($ids), 0, 20));
        $this->get('/notifications?tab=unread&page=2')->assertOk()
            ->assertViewHas('notifications', fn ($page) => $page->count() === 2)
            ->assertSee('tab=unread', false)
            ->assertSee('href="'.url('/notifications?tab=all').'"', false);
        $this->get('/notifications?tab=unread&page=99999')->assertOk()->assertSee('通知はありません');
    }

    public function test_inbox_queries_do_not_grow_with_the_number_of_visible_rows(): void
    {
        $student = User::factory()->student()->create();
        $this->notice($student, 'meeting_canceled', Meeting::factory()->forStudent($student)->create()->id);
        $this->actingAs($student);
        $this->get('/notifications')->assertOk();

        DB::enableQueryLog();
        $this->get('/notifications')->assertOk();
        $withOne = count(DB::getQueryLog());
        DB::disableQueryLog();
        for ($i = 0; $i < 19; $i++) {
            $meeting = Meeting::factory()->forStudent($student)->create();
            $this->notice($student, 'meeting_canceled', $meeting->id);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get('/notifications')->assertOk()->assertViewHas('notifications', fn ($page) => $page->count() === 20);
        $withTwenty = count(DB::getQueryLog());
        DB::disableQueryLog();
        DB::flushQueryLog();
        $this->assertSame($withOne, $withTwenty);
    }

    public function test_invalid_page_validates_and_redirects_to_a_safe_url(): void
    {
        $this->actingAs(User::factory()->student()->create());
        foreach (['0', '-1', '1.5', 'abc', '%20'] as $page) {
            $this->from('/notifications?tab=unread&page='.$page)->get('/notifications?tab=unread&page='.$page)
                ->assertRedirect('/notifications?tab=unread')->assertSessionHasErrors('page');
        }
        $this->getJson('/notifications?page[]=1')->assertUnprocessable()->assertJsonValidationErrors('page');
        $this->get('/notifications?page=922337203685477580812345')->assertOk()->assertSee('通知はありません');
        $this->get('/notifications?tab=unread')->assertOk();
    }

    public function test_hidden_notification_is_excluded_and_restored_with_original_state(): void
    {
        $student = User::factory()->student()->create();
        $certification = Certification::factory()->published()->create();
        $thread = QaThread::factory()->create(['certification_id' => $certification->id, 'user_id' => $student->id]);
        $reply = QaReply::factory()->create(['qa_thread_id' => $thread->id]);
        $qa = $this->notice($student, 'qa_reply_received', $reply->id, ['qa_thread_id' => $thread->id, 'qa_reply_id' => $reply->id]);
        $visible = $this->notice($student, 'meeting_canceled', Meeting::factory()->forStudent($student)->create()->id);
        $certification->update(['status' => CertificationStatus::Draft]);

        $this->actingAs($student)->get('/notifications')->assertOk()->assertViewHas('unreadCount', 1);
        $this->post('/notifications/'.$qa->id.'/read')->assertRedirect('/notifications')->assertSessionHas('error', '対象の情報を確認できません。');
        $this->post('/notifications/read-all')->assertRedirect('/notifications')->assertSessionHas('success', 'すべての通知を既読にしました。');
        $this->assertNull($qa->fresh()->read_at);
        $this->assertNotNull($visible->fresh()->read_at);
        $certification->update(['status' => CertificationStatus::Published]);
        $this->get('/notifications?tab=unread')->assertOk()->assertViewHas('unreadCount', 1);
        $this->assertEquals($qa->created_at, $qa->fresh()->created_at);
        $this->assertNull($qa->fresh()->read_at);
    }

    public function test_graduated_student_can_read_meeting_history(): void
    {
        $student = User::factory()->student()->graduated()->create();
        $meeting = Meeting::factory()->forStudent($student)->create();
        $notification = $this->notice($student, 'meeting_canceled', $meeting->id);
        $this->actingAs($student)->get('/notifications')->assertOk()->assertViewHas('unreadCount', 1);
        $this->post('/notifications/'.$notification->id.'/read')->assertRedirect(route('meetings.show', $meeting));
    }
}
