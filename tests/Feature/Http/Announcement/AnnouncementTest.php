<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Announcement;

use App\Enums\CertificationStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Announcement;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\User;
use App\Notifications\BusinessNotificationMail;
use Database\Seeders\AnnouncementSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Queue\QueuedNotificationDeliveryTest;
use Tests\TestCase;

final class AnnouncementTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/admin/announcements';

    public function test_only_admin_can_use_all_four_endpoints(): void
    {
        foreach ([['GET', ''], ['GET', '/create'], ['POST', ''], ['GET', '/'.Str::ulid()]] as [$method, $suffix]) {
            $this->call($method, self::URL.$suffix)->assertRedirect(route('login'));
        }

        foreach ([User::factory()->coach()->create(), User::factory()->student()->create()] as $user) {
            $this->actingAs($user);
            foreach ([['GET', ''], ['GET', '/create'], ['POST', ''], ['GET', '/'.Str::ulid()]] as [$method, $suffix]) {
                $this->call($method, self::URL.$suffix)->assertForbidden();
            }
        }
        $this->actingAs(User::factory()->admin()->create());
        $this->get(self::URL)->assertOk()->assertSee('まだ配信履歴がありません');
        $this->get(self::URL.'/create')->assertOk()->assertSee('submission_token');
        $this->get(self::URL.'/'.Str::ulid())->assertNotFound();
    }

    public function test_all_students_ignores_enrollment_and_unrelated_input_and_preserves_body(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $eligible = collect([
            User::factory()->student()->create(),
            Enrollment::factory()->learning()->create()->user,
            Enrollment::factory()->passed()->create()->user,
            Enrollment::factory()->failed()->create()->user,
        ]);
        User::factory()->student()->invited()->create();
        User::factory()->student()->graduated()->create();
        User::factory()->student()->withdrawn()->create();
        User::factory()->student()->create()->delete();
        User::factory()->coach()->create();

        $response = $this->actingAs($admin)->post(self::URL, $this->payload($admin, [
            'body' => "1行目\n<script>タグ</script>",
            'target_user_id' => ['ignored'],
            'target_certification_id' => false,
        ]));
        $this->runDelivery();
        $history = DB::table('announcements')->sole();
        $response->assertRedirect(self::URL.'/'.$history->id)->assertSessionHas('success', 'お知らせの配信を受け付けました。');
        $this->assertNull($history->target_user_id);
        $this->assertNull($history->target_certification_id);
        $this->assertEquals(4, $history->dispatched_count);
        $this->assertNotNull($history->dispatched_at);
        $this->assertEqualsCanonicalizing($eligible->pluck('id')->all(), DB::table('notifications')->pluck('notifiable_id')->all());
        foreach ($eligible as $student) {
            Notification::assertSentToTimes($student, BusinessNotificationMail::class, 1);
        }
        $this->get(self::URL.'/'.$history->id)->assertOk()->assertSee("1行目\n<script>タグ</script>");
        $this->patch(self::URL.'/'.$history->id)->assertStatus(405);
        $this->delete(self::URL.'/'.$history->id)->assertStatus(405);
        $this->post(self::URL.'/'.$history->id.'/resend')->assertNotFound();
    }

    public function test_archived_certification_reaches_only_active_learning_students(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $qualification = Certification::factory()->archived()->create(['name' => '配信時の資格名']);
        $draft = Certification::factory()->draft()->create(['name' => '選択不可の下書き']);
        $published = Certification::factory()->published()->create(['name' => '選択可能な公開資格']);
        $student = Enrollment::factory()->learning()->for($qualification)->create()->user;
        Enrollment::factory()->passed()->for($qualification)->create();
        Enrollment::factory()->failed()->for($qualification)->create();
        Enrollment::factory()->learning()->for($qualification)->create()->delete();
        Enrollment::factory()->learning()->for($qualification)->for(User::factory()->student()->graduated())->create();
        Enrollment::factory()->learning()->create();

        $this->actingAs($admin)->get(self::URL.'/create')->assertOk()
            ->assertSee($qualification->name)->assertSee($published->name)->assertDontSee($draft->name);
        $response = $this->post(self::URL, $this->payload($admin, [
            'target_type' => 'certification',
            'target_certification_id' => $qualification->id,
        ]));
        $this->runDelivery();
        $history = DB::table('announcements')->sole();
        $response->assertRedirect(self::URL.'/'.$history->id);
        $this->assertSame($qualification->id, $history->target_certification_id);
        $this->assertSame('配信時の資格名', $history->target_certification_name);
        $this->assertEquals(1, $history->dispatched_count);
        $this->assertSame($student->id, DB::table('notifications')->sole()->notifiable_id);

        $qualification->update(['name' => '変更後の資格名', 'status' => CertificationStatus::Draft]);
        $this->get(self::URL)->assertSee('配信時の資格名')->assertDontSee('変更後の資格名');
        $this->post(self::URL, $this->payload($admin, [
            'target_type' => 'certification',
            'target_certification_id' => $qualification->id,
        ]))->assertSessionHasErrors(['target_certification_id' => '配信対象に指定できる資格を選択してください。']);
    }

    public function test_zero_recipients_is_a_success_with_a_timestamp_and_no_mail(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $this->travelTo(now()->startOfSecond());
        $response = $this->actingAs($admin)->post(self::URL, $this->payload($admin));
        $this->runDelivery();
        $history = DB::table('announcements')->sole();
        $response->assertRedirect(self::URL.'/'.$history->id)->assertSessionHas('success', 'お知らせの配信を受け付けました。');
        $this->assertEquals(0, $history->dispatched_count);
        $this->assertSame(now()->toDateTimeString(), $history->dispatched_at);
        $this->get(self::URL.'/'.$history->id)->assertOk()->assertSee('0 件');

        $qualification = Certification::factory()->archived()->create(['name' => '配信時の資格']);
        $response = $this->post(self::URL, $this->payload($admin, [
            'target_type' => 'certification',
            'target_certification_id' => $qualification->id,
        ]));
        $this->runDelivery();
        $history = DB::table('announcements')->where('target_type', 'certification')->sole();
        $response->assertRedirect(self::URL.'/'.$history->id)->assertSessionHas('success', 'お知らせの配信を受け付けました。');
        $this->assertSame($qualification->id, $history->target_certification_id);
        $this->assertEquals(0, $history->dispatched_count);
        $this->assertSame(now()->toDateTimeString(), $history->dispatched_at);
        $qualification->update(['status' => CertificationStatus::Draft, 'name' => '削除直前の資格名']);
        $qualification->delete();
        $this->assertDatabaseMissing('certifications', ['id' => $qualification->id]);
        $this->assertDatabaseHas('announcements', ['id' => $history->id, 'target_certification_id' => null, 'target_certification_name' => '配信時の資格']);
        $this->get(self::URL.'/'.$history->id)->assertOk()->assertSee('配信時の資格')->assertDontSee('削除直前の資格名');
        $this->assertDatabaseCount('notifications', 0);
        Notification::assertNothingSent();
    }

    public function test_user_target_no_enrollment_required_and_replay_ignores_changed_eligibility(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create(['name' => '当時の配信者']);
        $student = User::factory()->student()->create(['name' => '当時の受講生']);
        $otherAdmin = User::factory()->admin()->create();
        $data = $this->payload($admin, ['target_type' => 'user', 'target_user_id' => $student->id]);
        $response = $this->actingAs($admin)->post(self::URL, $data);
        $this->runDelivery();
        $history = DB::table('announcements')->sole();
        $response->assertRedirect(self::URL.'/'.$history->id);
        $this->assertSame($student->id, DB::table('notifications')->sole()->notifiable_id);

        $student->update(['status' => UserStatus::Graduated, 'name' => '現在の受講生']);
        $admin->update(['name' => '現在の配信者']);
        $this->post(self::URL, $data)->assertRedirect(self::URL.'/'.$history->id);
        $this->post(self::URL, array_replace($data, ['title' => '別の内容']))->assertRedirect(self::URL.'/'.$history->id);
        $this->actingAs($otherAdmin)->post(self::URL, $data)->assertSessionHasErrors('submission_token');
        $this->assertDatabaseCount('announcements', 1);
        $this->assertDatabaseCount('notifications', 1);
        Notification::assertSentToTimes($student, BusinessNotificationMail::class, 1);
        $student->delete();
        $this->get(self::URL.'/'.$history->id)->assertSee('当時の配信者')->assertSee('当時の受講生')
            ->assertDontSee('現在の受講生')->assertDontSee('現在の配信者');

        $this->post(self::URL, $this->payload($otherAdmin, ['title' => $data['title']]))->assertSessionHas('success');
        $this->assertDatabaseHas('announcements', ['created_by_user_id' => $otherAdmin->id, 'dispatched_count' => 0]);

        $student->forceDelete();
        $admin->forceDelete();
        $this->assertDatabaseMissing('users', ['id' => $student->id]);
        $this->assertDatabaseMissing('users', ['id' => $admin->id]);
        $this->assertDatabaseHas('announcements', [
            'id' => $history->id,
            'target_user_id' => null,
            'created_by_user_id' => null,
            'dispatched_count' => 1,
            'dispatched_at' => $history->dispatched_at,
        ]);
        $this->get(self::URL.'/'.$history->id)->assertOk()->assertSee('当時の配信者')->assertSee('当時の受講生');
    }

    public function test_invalid_types_and_missing_token_restore_only_safe_fields(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->from(self::URL.'/create')->post(self::URL, [
            'title' => ['broken'],
            'body' => '保存できる入力',
            'target_type' => 'user',
            'target_user_id' => ['broken'],
            'target_certification_id' => 'unused',
            'submission_token' => ['broken'],
            'dispatched_count' => '999',
        ])->assertRedirect(self::URL.'/create')->assertSessionHasErrors([
            'title' => 'タイトルは文字列で入力してください。',
            'target_user_id' => '受講生の指定が正しくありません。',
            'submission_token',
        ])->assertSessionHas('_old_input', ['body' => '保存できる入力', 'target_type' => 'user']);
        $this->get(self::URL.'/create')->assertOk();
        foreach ([null, 123, 'invalid', (string) Str::uuid()] as $token) {
            $this->postJson(self::URL, $this->payload($admin, ['submission_token' => $token]))
                ->assertUnprocessable()->assertJsonValidationErrors('submission_token');
        }
        $this->postJson(self::URL, $this->payload($admin, [
            'title' => str_repeat('あ', 201), 'body' => str_repeat('い', 5001), 'target_type' => ['all_students'],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['title', 'body' => '本文は5000文字以内で入力してください。', 'target_type']);
        $this->postJson(self::URL, $this->payload($admin, ['title' => 123, 'body' => false, 'target_type' => 'unknown']))
            ->assertUnprocessable()->assertJsonValidationErrors(['title', 'body' => '本文は文字列で入力してください。', 'target_type']);
        $this->postJson(self::URL, $this->payload($admin, [
            'title' => '　 ', 'body' => " \r\n \r \n ", 'target_type' => null,
        ]))->assertUnprocessable()->assertJsonValidationErrors(['title', 'body' => '本文を入力してください。', 'target_type']);
        $this->post(self::URL, $this->payload($admin, ['body' => ['不正な型']]))
            ->assertSessionHasErrors(['body' => '本文は文字列で入力してください。'])->assertSessionMissing('_old_input.body');
        $this->assertDatabaseCount('announcements', 0);
        $this->assertDatabaseCount('notifications', 0);
        Notification::assertNothingSent();
        $this->post(self::URL, $this->payload($admin, [
            'title' => str_repeat('あ', 200), 'body' => str_repeat('い', 5000),
        ]))->assertSessionHas('success');
    }

    #[DataProvider('bodyLineEndings')]
    public function test_dispatch_accepts_5000_characters_and_preserves_normalized_body(array $lineEndings): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->create();
        $firstLine = str_repeat('あ', 4994);
        $body = $firstLine.$lineEndings[0].'い'.$lineEndings[1].'う'.$lineEndings[2].'え';
        $expectedBody = $firstLine."\nい\nう\nえ";

        $this->actingAs($admin)->post(self::URL, $this->payload($admin, [
            'body' => $body,
            'target_type' => 'user',
            'target_user_id' => $student->id,
        ]))->assertSessionHas('success')->assertSessionHasNoErrors();

        $this->runDelivery();
        $this->assertSame($expectedBody, Announcement::query()->sole()->body);
        $this->assertSame($expectedBody, $student->notifications()->sole()->data['body']);
        Notification::assertSentToTimes($student, BusinessNotificationMail::class, 1);
    }

    public static function bodyLineEndings(): array
    {
        return [
            'LF' => [["\n", "\n", "\n"]],
            'CRLF' => [["\r\n", "\r\n", "\r\n"]],
            'CR' => [["\r", "\r", "\r"]],
            'mixed' => [["\r\n", "\r", "\n"]],
        ];
    }

    public function test_body_still_over_limit_after_normalization_is_rejected_and_restored_with_lf(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->create();
        $firstLine = str_repeat('あ', 4999);

        $this->actingAs($admin)->post(self::URL, $this->payload($admin, [
            'body' => $firstLine."\r\nい",
            'target_type' => 'user',
            'target_user_id' => $student->id,
        ]))->assertRedirect(self::URL.'/create')
            ->assertSessionHasErrors(['body' => '本文は5000文字以内で入力してください。'])
            ->assertSessionHasInput('body', $firstLine."\nい")
            ->assertSessionHasInput('target_user_id', $student->id);

        $this->assertDatabaseCount('announcements', 0);
        $this->assertDatabaseCount('notifications', 0);
        Notification::assertNothingSent();
    }

    public function test_required_target_rejects_malformed_missing_and_ineligible_ids(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->graduated()->create();
        $coach = User::factory()->coach()->create();
        $deletedStudent = User::factory()->student()->create();
        $deletedStudent->delete();
        $this->actingAs($admin);

        foreach ([
            ['user', 'target_user_id', null, '対象受講生を選択してください。'],
            ['user', 'target_user_id', 'malformed', '受講生の指定が正しくありません。'],
            ['user', 'target_user_id', (string) Str::ulid(), '配信対象に指定できる受講生を選択してください。'],
            ['user', 'target_user_id', $student->id, '配信対象に指定できる受講生を選択してください。'],
            ['user', 'target_user_id', $coach->id, '配信対象に指定できる受講生を選択してください。'],
            ['user', 'target_user_id', $deletedStudent->id, '配信対象に指定できる受講生を選択してください。'],
            ['certification', 'target_certification_id', null, '対象資格を選択してください。'],
            ['certification', 'target_certification_id', 123, '資格の指定が正しくありません。'],
            ['certification', 'target_certification_id', (string) Str::ulid(), '配信対象に指定できる資格を選択してください。'],
        ] as [$type, $field, $value, $message]) {
            $this->postJson(self::URL, $this->payload($admin, ['target_type' => $type, $field => $value]))
                ->assertUnprocessable()->assertJsonValidationErrors([$field => $message]);
        }
        $this->assertDatabaseCount('announcements', 0);
        Notification::assertNothingSent();
    }

    public function test_unavailable_target_is_unselected_when_the_form_is_redisplayed(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $available = User::factory()->student()->create();
        $published = Certification::factory()->published()->create();
        $graduated = User::factory()->student()->create();
        $withdrawn = User::factory()->student()->create();
        $unpublished = Certification::factory()->published()->create();
        $this->actingAs($admin)->get(self::URL.'/create')->assertOk()
            ->assertSee($graduated->id)->assertSee($withdrawn->id)->assertSee($unpublished->id);

        $graduated->update(['status' => UserStatus::Graduated]);
        $withdrawn->update(['status' => UserStatus::Withdrawn]);
        $withdrawn->delete();
        $unpublished->update(['status' => CertificationStatus::Draft]);

        foreach ([
            ['user', 'target_user_id', $graduated->id, $available->id, '受講生'],
            ['user', 'target_user_id', $withdrawn->id, $available->id, '受講生'],
            ['user', 'target_user_id', (string) Str::ulid(), $available->id, '受講生'],
            ['certification', 'target_certification_id', $unpublished->id, $published->id, '資格'],
            ['certification', 'target_certification_id', (string) Str::ulid(), $published->id, '資格'],
        ] as [$type, $field, $unavailableId, $availableId, $label]) {
            $data = $this->payload($admin, ['target_type' => $type, $field => $unavailableId]);
            $this->post(self::URL, $data)->assertRedirect(self::URL.'/create')
                ->assertSessionHasErrors([$field => "配信対象に指定できる{$label}を選択してください。"]);
            $form = $this->get(self::URL.'/create')->assertOk();
            $xpath = $this->formXPath($form->getContent());
            $this->assertSame(1, $xpath->query("//select[@name='$field']/option[@value='$availableId']")->length);
            $this->assertSame(1, $xpath->query("//select[@name='$field']/option[@value='' and @disabled and @selected]")->length);
            $this->assertSame(0, $xpath->query("//select[@name='$field']/option[@value!='' and @selected]")->length);
            $this->assertSame(1, $xpath->query("//input[@name='target_type' and @value='$type' and @checked]")->length);
            $form->assertSee($data['title'])->assertSee($data['body']);

            unset($data[$field]);
            $this->post(self::URL, $data)->assertRedirect(self::URL.'/create')
                ->assertSessionHasErrors([$field => "対象{$label}を選択してください。"]);
        }
        $this->assertDatabaseCount('announcements', 0);
        $this->assertDatabaseCount('notifications', 0);
        Notification::assertNothingSent();
    }

    public function test_eligible_targets_are_restored_after_an_input_error(): void
    {
        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->create();
        $qualification = Certification::factory()->archived()->create();
        $this->actingAs($admin);

        foreach ([
            ['user', 'target_user_id', $student],
            ['certification', 'target_certification_id', $qualification],
        ] as [$type, $field, $target]) {
            $this->post(self::URL, $this->payload($admin, ['title' => '', 'target_type' => $type, $field => $target->id]))
                ->assertSessionHasErrors(['title' => 'タイトルを入力してください。']);
            $form = $this->get(self::URL.'/create')->assertOk();
            $xpath = $this->formXPath($form->getContent());
            $this->assertSame(1, $xpath->query("//select[@name='$field']/option[@value='{$target->id}' and @selected]")->length);
        }
        $this->assertDatabaseCount('announcements', 0);
    }

    public function test_invalid_target_type_uses_the_specified_message_in_html_and_json(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        foreach ([
            ['unknown', '配信対象の指定が正しくありません。'],
            [['all_students'], '配信対象の指定が正しくありません。'],
            [null, '配信対象を選択してください。'],
        ] as [$value, $message]) {
            $data = $this->payload($admin, ['target_type' => $value]);
            $this->post(self::URL, $data)->assertSessionHasErrors(['target_type' => $message]);
            $this->get(self::URL.'/create')->assertOk()->assertSee($message);
            $this->postJson(self::URL, $data)->assertUnprocessable()->assertJsonPath('errors.target_type.0', $message);
        }
        $this->assertDatabaseCount('announcements', 0);
    }

    private function formXPath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }

    public function test_history_orders_same_time_by_id_and_does_not_query_names_per_row(): void
    {
        $admin = User::factory()->admin()->create();
        $history = Announcement::factory()->count(21)->create([
            'created_by_user_id' => $admin->id,
            'dispatched_at' => now()->subDay(),
        ]);
        $newest = Announcement::factory()->create(['created_by_user_id' => $admin->id]);
        $expectedIds = $history->pluck('id')->sortDesc()->prepend($newest->id)->values();

        $this->actingAs($admin)->get(self::URL);
        DB::enableQueryLog();
        try {
            $this->get(self::URL)->assertOk()->assertViewHas('announcements', fn ($page) => $page->pluck('id')->all() === $expectedIds->take(20)->all());
            $this->assertCount(2, array_filter(DB::getQueryLog(), fn ($query) => str_contains($query['query'], 'from `announcements`')));
            $this->assertCount(0, array_filter(DB::getQueryLog(), fn ($query) => str_contains($query['query'], 'from `certifications`')));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->get(self::URL.'?page=2')->assertOk()->assertViewHas('announcements', fn ($page) => $page->pluck('id')->all() === $expectedIds->skip(20)->values()->all());
    }

    public function test_authorization_is_rechecked_with_current_actor_before_insert(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $payload = $this->payload($admin);
        DB::table('users')->where('id', $admin->id)->update(['role' => UserRole::Coach->value]);
        $this->actingAs($admin)->post(self::URL, $payload)->assertForbidden();
        $withdrawn = User::factory()->admin()->create();
        $withdrawn->delete();
        $this->actingAs($withdrawn)->post(self::URL, $this->payload($withdrawn))->assertForbidden();
        $this->assertDatabaseCount('announcements', 0);
        Notification::assertNothingSent();
    }

    public function test_second_notification_insert_failure_rolls_back_and_parent_can_retry(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        User::factory()->student()->count(2)->create();
        $payload = $this->payload($admin);
        $attempts = 0;
        $firstId = null;
        DatabaseNotification::creating(function (DatabaseNotification $notification) use (&$attempts, &$firstId): void {
            if (++$attempts === 1) {
                $firstId = $notification->id;
            } elseif ($attempts === 2) {
                $notification->id = $firstId;
            }
        });
        $this->actingAs($admin)->post(self::URL, $payload)->assertSessionHas('success');
        $history = Announcement::query()->sole();
        QueuedNotificationDeliveryTest::assertOneJobFailure(
            QueuedNotificationDeliveryTest::drain('announcement-fanout'), 'DispatchAnnouncementJob', UniqueConstraintViolationException::class
        );
        $this->assertSame(2, $attempts);
        $this->assertNull($history->fresh()->dispatched_at);
        $this->assertDatabaseCount('notifications', 0);
        Notification::assertNothingSent();

        $this->post(self::URL, $payload)->assertRedirect(self::URL.'/'.$history->id);
        $this->assertSame([], QueuedNotificationDeliveryTest::drain('announcement-fanout', retry: true));
        $this->assertDatabaseCount('announcements', 1);
        $this->assertDatabaseCount('notifications', 2);
    }

    public function test_history_insert_failure_keeps_the_form_and_never_reaches_notification_registration(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        User::factory()->student()->create();
        $payload = $this->payload($admin);
        Announcement::creating(fn () => throw new RuntimeException('Intentional history insert failure'));

        $this->actingAs($admin)->post(self::URL, $payload)->assertRedirect(self::URL.'/create')
            ->assertSessionHas('error', 'お知らせの配信に失敗しました。時間をおいて再度お試しください。')
            ->assertSessionHasInput('title', $payload['title']);
        $this->assertDatabaseCount('announcements', 0);
        $this->assertDatabaseCount('notifications', 0);
        Notification::assertNothingSent();
    }

    public function test_mail_failures_and_withdrawal_do_not_interrupt_later_recipients_or_allow_replay(): void
    {
        $admin = User::factory()->admin()->create();
        [$first, $second, $third] = User::factory()->student()->count(3)->create()->sortBy('id')->values()->all();
        Log::shouldReceive('warning')->once()->andThrow(new RuntimeException('Simulated log failure'));
        Notification::shouldReceive('sendNow')->once()->ordered()->with(
            Mockery::on(fn (User $user) => $user->is($first)), Mockery::type(BusinessNotificationMail::class)
        )->andReturnUsing(function () use ($second, $third): void {
            $this->assertDatabaseCount('notifications', 3);
            $this->assertEquals(3, DB::table('announcements')->sole()->dispatched_count);
            $second->update(['status' => UserStatus::Withdrawn]);
            $third->update(['status' => UserStatus::Graduated]);
            throw new RuntimeException('Simulated SMTP failure');
        });
        Notification::shouldReceive('sendNow')->once()->ordered()->with(
            Mockery::on(fn (User $user) => $user->is($third)), Mockery::type(BusinessNotificationMail::class)
        );
        $payload = $this->payload($admin);
        $response = $this->actingAs($admin)->post(self::URL, $payload);
        $this->runDelivery();
        $history = DB::table('announcements')->sole();
        $response->assertRedirect(self::URL.'/'.$history->id)
            ->assertSessionHas('success', 'お知らせの配信を受け付けました。');
        $this->post(self::URL, $payload)->assertRedirect(self::URL.'/'.$history->id);
        $this->assertDatabaseCount('notifications', 3);
        $this->assertDatabaseHas('notification_mail_claims', ['notifiable_id' => $first->id, 'status' => 'unknown']);
        $this->assertDatabaseMissing('notification_mail_claims', ['notifiable_id' => $second->id]);
        $this->assertDatabaseHas('notification_mail_claims', ['notifiable_id' => $third->id, 'status' => 'sent']);
    }

    public function test_all_mail_failures_keep_the_confirmed_dispatch(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->student()->count(2)->create();
        Notification::shouldReceive('sendNow')->twice()->andThrow(new RuntimeException('Simulated SMTP failure'));

        $response = $this->actingAs($admin)->post(self::URL, $this->payload($admin));
        $this->runDelivery();
        $history = DB::table('announcements')->sole();
        $response->assertRedirect(self::URL.'/'.$history->id)
            ->assertSessionHas('success', 'お知らせの配信を受け付けました。');
        $this->assertEquals(2, $history->dispatched_count);
        $this->assertSame(2, DB::table('notification_mail_claims')->where('status', 'unknown')->count());
        $this->assertDatabaseCount('notifications', 2);
    }

    public function test_seed_creates_three_targets_once_and_preserves_read_state(): void
    {
        Notification::fake();
        User::factory()->admin()->create(['email' => 'admin@certify-lms.test']);
        $student = User::factory()->student()->create(['email' => 'student@certify-lms.test']);
        $other = User::factory()->student()->create();
        $qualification = Certification::factory()->published()->create();
        Enrollment::factory()->learning()->for($student)->for($qualification)->create();

        $this->seed(AnnouncementSeeder::class);
        $this->assertDatabaseCount('announcements', 3);
        $this->assertDatabaseCount('notifications', 4);
        foreach ([
            'all_students' => [null, null, [$student->id, $other->id]],
            'certification' => [$qualification->id, null, [$student->id]],
            'user' => [null, $student->id, [$student->id]],
        ] as $type => [$certificationId, $userId, $recipients]) {
            $history = DB::table('announcements')->where('target_type', $type)->sole();
            $this->assertSame($certificationId, $history->target_certification_id);
            $this->assertSame($userId, $history->target_user_id);
            $this->assertSame(count($recipients), $history->dispatched_count);
            $this->assertEqualsCanonicalizing($recipients, DB::table('notifications')
                ->where('type', 'admin_announcement')->where('source_id', $history->id)->pluck('notifiable_id')->all());
        }
        $readAt = now()->subMinute()->startOfSecond();
        $student->notifications()->update(['read_at' => $readAt]);
        $firstHistory = DB::table('announcements')->orderBy('id')->get();
        User::factory()->student()->create();
        $this->seed(AnnouncementSeeder::class);
        $this->assertEquals($firstHistory, DB::table('announcements')->orderBy('id')->get());
        $this->assertDatabaseCount('notifications', 4);
        $this->assertSame(3, $student->notifications()->where('read_at', $readAt)->count());
        Notification::assertNothingSent();
    }

    public function test_list_distinguishes_pending_from_zero_and_multiple_confirmed_recipients(): void
    {
        $admin = User::factory()->admin()->create();
        Announcement::factory()->create(['title' => 'Pending fixture', 'dispatched_at' => null]);
        Announcement::factory()->create(['title' => 'Zero fixture', 'dispatched_count' => 0]);
        Announcement::factory()->create(['title' => 'Multiple fixture', 'dispatched_count' => 3]);

        $response = $this->actingAs($admin)->get(self::URL)->assertOk();
        $doc = new DOMDocument;
        @$doc->loadHTML($response->getContent());
        $xpath = new DOMXPath($doc);
        foreach (['Pending fixture' => '—', 'Zero fixture' => '0', 'Multiple fixture' => '3'] as $title => $expected) {
            $cell = $xpath->query("//tr[.//a[normalize-space()='{$title}']]/td[3]")->item(0);
            $this->assertNotNull($cell);
            $this->assertSame($expected, trim($cell->textContent));
            $confirmedAt = trim($cell->nextElementSibling->textContent);
            if ($title === 'Pending fixture') {
                $this->assertSame('—', $confirmedAt);
            } else {
                $this->assertMatchesRegularExpression('~^\d{4}/\d{2}/\d{2} \d{2}:\d{2}$~', $confirmedAt);
            }
        }
    }

    private function runDelivery(): void
    {
        QueuedNotificationDeliveryTest::bridgeNotificationFake();
        $this->assertSame([], QueuedNotificationDeliveryTest::drain('announcement-fanout'));
        $this->assertSame([], QueuedNotificationDeliveryTest::drain('announcement-mail'));
    }

    private function payload(User $admin, array $overrides = []): array
    {
        $uuid = (string) Str::uuid();

        return array_replace([
            'title' => '運営からのお知らせ',
            'body' => '本文',
            'target_type' => 'all_students',
            'submission_token' => $uuid.':'.hash_hmac('sha256', $uuid.':'.$admin->id, config('app.key')),
        ], $overrides);
    }
}
