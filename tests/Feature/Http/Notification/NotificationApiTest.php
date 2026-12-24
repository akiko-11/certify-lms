<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Enums\CertificationStatus;
use App\Enums\UserStatus;
use App\Models\Certification;
use App\Models\Meeting;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesBusinessNotifications;
use Tests\TestCase;

final class NotificationApiTest extends TestCase
{
    use CreatesBusinessNotifications, RefreshDatabase;

    private const URL = '/api/v1/notifications';

    public function test_guest_receives_json_unauthorized_response(): void
    {
        $this->get(self::URL)->assertUnauthorized()->assertJsonStructure(['message']);
    }

    public function test_administrator_receives_empty_lists_and_cannot_mark_notifications_as_read(): void
    {
        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->create();
        $meeting = Meeting::factory()->forStudent($student)->create();
        $own = $this->notice($admin, 'meeting_reserved', $meeting->id);
        $other = $this->notice($student, 'meeting_reserved', $meeting->id);

        $this->actingAs($admin);
        foreach (['', '?tab=all', '?tab=unread'] as $query) {
            $this->getJson(self::URL.$query)->assertOk()
                ->assertExactJson(['data' => [], 'unread_count' => 0]);
        }
        $this->getJson(self::URL.'?tab=invalid')->assertUnprocessable()->assertJsonValidationErrors('tab');
        $this->postJson(self::URL.'/'.$own->id.'/read')->assertForbidden();
        $this->postJson(self::URL.'/read-all')->assertForbidden();

        $this->assertNull($own->fresh()->read_at);
        $this->assertNull($other->fresh()->read_at);
    }

    public function test_ineligible_student_cannot_use_any_endpoint(): void
    {
        $student = User::factory()->student()->withdrawn()->create();
        $meeting = Meeting::factory()->forStudent($student)->create();
        $notification = $this->notice($student, 'meeting_reserved', $meeting->id);

        $this->actingAs($student)->getJson(self::URL)->assertForbidden();
        $this->postJson(self::URL.'/'.$notification->id.'/read')->assertForbidden();
        $this->postJson(self::URL.'/read-all')->assertForbidden();

        $this->assertNull($notification->fresh()->read_at);
    }

    public function test_list_limits_each_tab_independently_and_counts_all_visible_unread(): void
    {
        $student = User::factory()->student()->create();
        $coach = User::factory()->coach()->create();
        $now = now();
        $ids = [];
        $firstSlot = now()->addDay()->startOfDay()->setHour(9);
        foreach (range(1, 24) as $number) {
            $meeting = Meeting::factory()->forStudent($student)->forCoach($coach)->create([
                'scheduled_at' => $firstSlot->copy()->addHours($number - 1),
            ]);
            $id = sprintf('00000000-0000-4000-8000-%012d', $number);
            $this->notice($student, 'meeting_reserved', $meeting->id, [
                'id' => $id,
                'created_at' => $number === 24 ? $now->copy()->subDay() : $now,
                'read_at' => $number > 21 && $number < 24 ? $now : null,
            ]);
            $ids[] = $id;
        }
        $this->notice($coach, 'meeting_canceled', $meeting->id);
        $this->notice($student, 'meeting_canceled', Meeting::factory()->create()->id);

        $this->actingAs($student);
        $allIds = array_slice(array_reverse(array_slice($ids, 0, 23)), 0, 20);
        $unreadIds = array_slice(array_reverse(array_slice($ids, 0, 21)), 0, 20);
        $response = $this->getJson(self::URL)->assertOk()->assertJsonPath('unread_count', 22);
        $this->assertSame($allIds, array_column($response->json('data'), 'id'));
        $this->getJson(self::URL.'?tab=all')->assertOk()->assertJsonPath('data.0.id', $ids[22]);
        $unread = $this->getJson(self::URL.'?tab=unread')->assertOk()->assertJsonPath('unread_count', 22);
        $this->assertSame($unreadIds, array_column($unread->json('data'), 'id'));
        $this->assertNotContains($ids[2], $allIds);
        $this->assertContains($ids[2], $unreadIds);
        $this->assertDatabaseHas('notifications', ['id' => $ids[20], 'read_at' => null]);
    }

    public function test_list_validates_explicit_tab_and_returns_an_empty_collection(): void
    {
        $this->actingAs(User::factory()->student()->create())
            ->getJson(self::URL)->assertOk()->assertExactJson(['data' => [], 'unread_count' => 0]);

        foreach (['?tab=other', '?tab=', '?tab', '?tab=%20', '?tab=null', '?tab[]=unread'] as $query) {
            $this->getJson(self::URL.$query)->assertUnprocessable()->assertJsonValidationErrors('tab');
        }
    }

    public function test_coach_receives_only_the_public_fields_with_web_fallbacks(): void
    {
        $this->freezeTime();
        $coach = User::factory()->coach()->create();
        $meeting = Meeting::factory()->forCoach($coach)->create();
        $notice = $this->notice($coach, 'meeting_reserved', $meeting->id, [
            'data' => ['body_preview' => '本文の概要', 'body' => '詳細本文'],
            'read_at' => now(),
        ]);

        $this->actingAs($coach)->getJson(self::URL)->assertOk()->assertExactJson([
            'data' => [[
                'id' => $notice->id,
                'title' => '通知',
                'preview' => '本文の概要',
                'is_read' => true,
                'relative_time' => $notice->created_at->diffForHumans(),
            ]],
            'unread_count' => 0,
        ]);
        $this->getJson(self::URL.'?tab=unread')->assertOk()
            ->assertExactJson(['data' => [], 'unread_count' => 0]);
    }

    public function test_single_read_preserves_first_timestamp_and_rejects_other_or_missing_notifications(): void
    {
        $student = User::factory()->student()->create();
        $coach = User::factory()->coach()->create();
        $meeting = Meeting::factory()->forStudent($student)->forCoach($coach)->create();
        $own = $this->notice($student, 'meeting_reserved', $meeting->id);
        $other = $this->notice($coach, 'meeting_reserved', $meeting->id);
        $this->actingAs($student)->postJson(self::URL.'/'.$other->id.'/read')->assertForbidden();
        foreach ([(string) Str::uuid(), 'invalid'] as $id) {
            $this->postJson(self::URL.'/'.$id.'/read')->assertNotFound()->assertJsonPath('error_code', 'NOT_FOUND');
        }

        $url = self::URL.'/'.$own->id.'/read';
        $expected = ['redirect_url' => route('meetings.show', $meeting)];
        $this->postJson($url, ['redirect_url' => '/ignored'])->assertOk()->assertExactJson($expected);
        $readAt = $own->fresh()->read_at;
        $this->assertNotNull($readAt);
        $this->travel(2)->minutes();
        $this->postJson($url)->assertOk()->assertExactJson($expected);
        $this->assertEquals($readAt, $own->fresh()->read_at);
        $this->assertNull($other->fresh()->read_at);
    }

    public function test_source_visibility_is_checked_again_after_list_retrieval(): void
    {
        $student = User::factory()->student()->create();
        $certification = Certification::factory()->published()->create();
        $thread = QaThread::factory()->create(['certification_id' => $certification->id, 'user_id' => $student->id]);
        $reply = QaReply::factory()->create(['qa_thread_id' => $thread->id]);
        $notice = $this->notice($student, 'qa_reply_received', $reply->id, [
            'qa_thread_id' => $thread->id,
            'qa_reply_id' => $reply->id,
        ]);

        $this->actingAs($student)->getJson(self::URL)->assertOk()->assertJsonPath('data.0.id', $notice->id);
        $student->update(['status' => UserStatus::Graduated]);
        $meeting = Meeting::factory()->forStudent($student)->create();
        $history = $this->notice($student, 'meeting_reserved', $meeting->id);
        $this->actingAs($student->fresh())->getJson(self::URL)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $history->id);
        $this->postJson(self::URL.'/'.$notice->id.'/read')->assertNotFound()->assertJsonPath('error_code', 'NOT_FOUND');
        $this->assertNull($notice->fresh()->read_at);

        $certification->update(['status' => CertificationStatus::Draft]);
        $student->update(['status' => UserStatus::InProgress]);
        $this->actingAs($student->fresh())->postJson(self::URL.'/'.$notice->id.'/read')->assertNotFound();
        $this->assertNull($notice->fresh()->read_at);
    }

    public function test_bulk_read_updates_all_visible_unread_and_preserves_other_rows(): void
    {
        $student = User::factory()->student()->create();
        $coach = User::factory()->coach()->create();
        $unread = [];
        $firstSlot = now()->addDay()->startOfDay()->setHour(9);
        foreach (range(1, 21) as $number) {
            $meeting = Meeting::factory()->forStudent($student)->forCoach($coach)->create([
                'scheduled_at' => $firstSlot->copy()->addHours($number - 1),
            ]);
            $unread[] = $this->notice($student, 'meeting_reserved', $meeting->id);
        }
        $previouslyRead = $this->notice($student, 'meeting_canceled', $meeting->id, ['read_at' => now()->subDay()]);
        $other = $this->notice($coach, 'meeting_reserved', $meeting->id);
        $hidden = $this->notice($student, 'meeting_reserved', Meeting::factory()->create()->id);
        $this->actingAs($student)->getJson(self::URL.'?tab=unread')->assertOk()
            ->assertJsonCount(20, 'data')->assertJsonPath('unread_count', 21);

        $this->postJson(self::URL.'/read-all')->assertOk()->assertExactJson(['ok' => true]);
        foreach ($unread as $notice) {
            $this->assertNotNull($notice->fresh()->read_at);
        }
        $firstRead = $unread[0]->fresh()->read_at;
        $this->travel(2)->minutes();
        $this->postJson(self::URL.'/read-all')->assertOk()->assertExactJson(['ok' => true]);
        $this->assertEquals($firstRead, $unread[0]->fresh()->read_at);
        $this->assertEquals($previouslyRead->read_at->format('Y-m-d H:i:s'), $previouslyRead->fresh()->read_at->format('Y-m-d H:i:s'));
        $this->assertNull($other->fresh()->read_at);
        $this->assertNull($hidden->fresh()->read_at);
        $this->getJson(self::URL.'?tab=unread')->assertOk()->assertExactJson(['data' => [], 'unread_count' => 0]);
    }
}
