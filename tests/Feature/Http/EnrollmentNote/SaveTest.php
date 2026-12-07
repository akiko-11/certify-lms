<?php

declare(strict_types=1);

namespace Tests\Feature\Http\EnrollmentNote;

use App\Enums\EnrollmentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\CertificationCoachAssignment;
use App\Models\Enrollment;
use App\Models\EnrollmentNote;
use App\Models\User;
use App\Services\UserWithdrawalService;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class SaveTest extends TestCase
{
    use RefreshDatabase;

    private const REQUIRED = 'メモ本文を入力してください。';

    private const INVALID_TYPE = 'メモ本文は文字列で入力してください。';

    private const TOO_LONG = 'メモ本文は2000文字以内で入力してください。';

    private const FORBIDDEN = '変更できない項目が指定されています。';

    public function test_coach_and_admin_create_notes_as_themselves_and_duplicate_bodies_are_allowed(): void
    {
        $enrollment = Enrollment::factory()->create();
        $coach = $this->assignCoach($enrollment);
        $admin = User::factory()->admin()->create();
        $body = "先頭の行  内部の空白\n次の行";
        $store = $this->storeUrl($enrollment);
        $detail = route('enrollments.show', $enrollment);

        foreach ([$coach, $coach, $admin] as $actor) {
            $this->actingAs($actor)->post($store, ['_token' => csrf_token(), 'body' => "　 \t{$body} \n　"])
                ->assertRedirect($detail)
                ->assertSessionHas('success', 'メモを追加しました。');
        }

        $notes = EnrollmentNote::query()->with('author')->where('enrollment_id', $enrollment->id)->get();
        $this->assertDatabaseCount('enrollment_notes', 3);
        $this->assertSame([$body, $body, $body], $notes->pluck('body')->all());
        $this->assertEqualsCanonicalizing([$coach->id, $coach->id, $admin->id], $notes->pluck('author.id')->all());
    }

    public function test_coach_and_admin_can_update_the_body_without_changing_its_identity_or_creation_time(): void
    {
        $enrollment = Enrollment::factory()->create();
        $coach = $this->assignCoach($enrollment);
        $note = EnrollmentNote::factory()->for($enrollment)->for($coach, 'author')->create([
            'body' => '更新前の本文',
            'created_at' => '2025-01-01 09:00:00',
            'updated_at' => '2025-01-01 09:00:00',
        ]);
        $before = $note->fresh()->getAttributes();
        $url = $this->noteUrl($note);
        $detail = route('enrollments.show', $enrollment);

        $this->travelTo(now()->startOfSecond(), function () use ($coach, $note, $before, $url, $detail): void {
            $this->actingAs($coach)->post($url, ['_method' => 'PATCH', 'body' => 'コーチによる更新'])
                ->assertRedirect($detail)->assertSessionHas('success', 'メモを更新しました。');
            $this->assertDatabaseHas('enrollment_notes', ['id' => $note->id, 'body' => 'コーチによる更新']);
            $this->assertTrue($note->fresh()->updated_at->eq(now()));

            $this->travel(1)->minute();
            $this->actingAs(User::factory()->admin()->create())->patch($url, ['body' => '管理者による最終更新'])
                ->assertRedirect($detail)->assertSessionHas('success', 'メモを更新しました。');
            $expected = array_replace($before, [
                'body' => '管理者による最終更新',
                'updated_at' => now()->format('Y-m-d H:i:s'),
            ]);
            $this->assertSame($expected, $note->fresh()->getAttributes());

            $this->travel(1)->minute();
            $this->patch($url, ['body' => '　管理者による最終更新　'])
                ->assertRedirect($detail)->assertSessionHas('success', 'メモを更新しました。');
            $this->assertSame($expected, $note->fresh()->getAttributes());
        });
    }

    #[DataProvider('validBodies')]
    public function test_accepts_minimum_and_maximum_japanese_character_lengths(string $body): void
    {
        $enrollment = Enrollment::factory()->create();
        $actor = $this->assignCoach($enrollment);
        $this->actingAs($actor)->post($this->storeUrl($enrollment), ['body' => $body])
            ->assertRedirect(route('enrollments.show', $enrollment));
        $note = EnrollmentNote::query()->sole();
        $this->assertSame($body, $note->body);

        $this->patch($this->noteUrl($note), ['body' => str_replace('学', '習', $body)])
            ->assertRedirect(route('enrollments.show', $enrollment));
        $this->assertSame(str_replace('学', '習', $body), $note->fresh()->body);
    }

    public static function validBodies(): array
    {
        return [
            '1文字' => ['学'],
            '2000文字' => [str_repeat('学', 1999).'A'],
        ];
    }

    #[DataProvider('invalidBodies')]
    public function test_rejects_invalid_json_bodies_on_both_writes(array $payload, string $message): void
    {
        $note = EnrollmentNote::factory()->create(['body' => '変更してはいけない本文']);
        $before = $note->fresh()->getAttributes();
        $this->actingAs(User::factory()->admin()->create());

        foreach ($this->writes($note) as [$method, $url]) {
            $this->json($method, $url, $payload)->assertUnprocessable()->assertJsonPath('errors.body.0', $message);
        }

        $this->assertDatabaseCount('enrollment_notes', 1);
        $this->assertSame($before, $note->fresh()->getAttributes());
    }

    public static function invalidBodies(): array
    {
        return [
            '本文キーなし' => [[], self::REQUIRED],
            'null' => [['body' => null], self::REQUIRED],
            '空文字' => [['body' => ''], self::REQUIRED],
            '半角空白' => [['body' => " \t  "], self::REQUIRED],
            '全角空白' => [['body' => '　　'], self::REQUIRED],
            '空配列' => [['body' => []], self::INVALID_TYPE],
            '非空配列' => [['body' => ['不正な型']], self::INVALID_TYPE],
            '数値' => [['body' => 123], self::INVALID_TYPE],
            'false' => [['body' => false], self::INVALID_TYPE],
            'true' => [['body' => true], self::INVALID_TYPE],
            '2001文字' => [['body' => str_repeat('学', 2000).'A'], self::TOO_LONG],
        ];
    }

    #[DataProvider('forbiddenValues')]
    public function test_rejects_present_forbidden_fields_on_both_writes(mixed $value): void
    {
        $note = EnrollmentNote::factory()->create();
        $before = $note->fresh()->getAttributes();
        $this->actingAs(User::factory()->admin()->create());
        $fields = ['id', 'enrollment_id', $note->author()->getForeignKeyName(), 'created_at', 'updated_at', 'unexpected'];

        foreach ($fields as $field) {
            foreach ($this->writes($note) as [$method, $url]) {
                $this->json($method, $url, ['body' => 'この本文は保存しない', $field => $value])
                    ->assertUnprocessable()->assertJsonPath('message', self::FORBIDDEN);
            }
        }

        $this->assertDatabaseCount('enrollment_notes', 1);
        $this->assertSame($before, $note->fresh()->getAttributes());
    }

    public static function forbiddenValues(): array
    {
        return [
            '文字列' => ['改ざん値'],
            'null' => [null],
            '空文字' => [''],
        ];
    }

    #[DataProvider('unsafeHtmlBodies')]
    public function test_unsafe_html_input_is_rejected_without_being_restored(mixed $unsafe, ?string $message): void
    {
        $note = EnrollmentNote::factory()->create(['body' => '保存済みの本文']);
        $before = $note->fresh()->getAttributes();
        $this->actingAs(User::factory()->admin()->create());
        $detail = route('enrollments.show', $note->enrollment);
        $edit = $this->noteUrl($note).'/edit';

        // 不正UTF-8をPHPUnitのJSONエンコーダーに通すとリクエスト送信前に失われる。
        $this->from($detail)->post($this->storeUrl($note->enrollment), ['body' => $unsafe])->assertRedirect($detail);
        $storeResponse = $this->get($detail)->assertOk()
            ->assertSee('id="body-error"', false)->assertSee('></textarea>', false)
            ->assertDontSee('復元してはいけない', false);
        $this->from($edit)->patch($this->noteUrl($note), ['body' => $unsafe])->assertRedirect($edit);
        $updateResponse = $this->get($edit)->assertOk()
            ->assertSee('id="body-error"', false)->assertSee('>保存済みの本文</textarea>', false)
            ->assertDontSee('復元してはいけない', false);
        if ($message !== null) {
            $storeResponse->assertSeeText($message);
            $updateResponse->assertSeeText($message);
        }

        $this->assertDatabaseCount('enrollment_notes', 1);
        $this->assertSame($before, $note->fresh()->getAttributes());
    }

    public static function unsafeHtmlBodies(): array
    {
        return [
            '空配列' => [[], self::INVALID_TYPE],
            '配列' => [['復元してはいけない配列'], self::INVALID_TYPE],
            '不正UTF-8' => ["復元してはいけない\xC3\x28", null],
        ];
    }

    public function test_html_errors_restore_only_safe_body_on_the_matching_enrollment_or_note(): void
    {
        $note = EnrollmentNote::factory()->create(['body' => '保存済みメモ']);
        $enrollment = $note->enrollment;
        $anotherNote = EnrollmentNote::factory()->for($enrollment)->create();
        $anotherEnrollment = Enrollment::factory()->for($enrollment->user)->create();
        $this->actingAs(User::factory()->admin()->create());
        $detail = route('enrollments.show', $enrollment);
        $edit = $this->noteUrl($note).'/edit';
        $differentDetail = route('enrollments.show', $anotherEnrollment);
        $differentEdit = $this->noteUrl($anotherNote).'/edit';
        $body = '復元する安全な本文 <b>';
        $payload = ['body' => $body, 'unexpected' => '復元してはいけない禁止項目'];
        $before = $note->fresh()->getAttributes();

        foreach ([
            ['POST', $this->storeUrl($enrollment), $detail, [$edit, $differentDetail]],
            ['PATCH', $this->noteUrl($note), $edit, [$detail, $differentEdit]],
        ] as [$method, $url, $source, $unrelated]) {
            $this->call($method, $url, $payload, server: ['HTTP_REFERER' => $source])->assertRedirect($source);
            $this->get($source)->assertOk()
                ->assertSeeText(self::FORBIDDEN)
                ->assertSee('>'.e($body).'</textarea>', false)
                ->assertDontSeeText('復元してはいけない禁止項目');

            foreach ($unrelated as $otherPage) {
                $this->call($method, $url, $payload, server: ['HTTP_REFERER' => $source])->assertRedirect($source);
                $this->get($otherPage)->assertOk()->assertDontSee($body)->assertDontSeeText(self::FORBIDDEN);
            }
        }

        $this->assertDatabaseCount('enrollment_notes', 2);
        $this->assertSame($before, $note->fresh()->getAttributes());
    }

    public function test_note_and_personal_goal_form_errors_do_not_leak_between_forms(): void
    {
        $enrollment = Enrollment::factory()->create();
        $detail = route('enrollments.show', $enrollment);
        $goalError = '目標を入力してください。';
        $coach = $this->assignCoach($enrollment);

        $this->actingAs($coach)->from($detail)->post($this->storeUrl($enrollment), ['body' => null])
            ->assertRedirect($detail);
        $this->actingAs($enrollment->user)->get($detail)->assertOk()
            ->assertSee('action="'.route('enrollments.goals.store', $enrollment).'"', false)
            ->assertDontSeeText(self::REQUIRED);

        $goalUrl = route('enrollments.goals.store', $enrollment);
        $this->from($detail)->post($goalUrl, ['description' => '個人目標にだけ復元する入力'])->assertRedirect($detail);
        $this->get($detail)->assertOk()->assertSeeText($goalError)->assertSeeText('個人目標にだけ復元する入力');
        $this->from($detail)->post($goalUrl, ['description' => '個人目標にだけ復元する入力'])->assertRedirect($detail);
        $this->actingAs($coach)->get($detail)->assertOk()
            ->assertSeeText('コーチメモ')
            ->assertDontSeeText($goalError)
            ->assertDontSeeText('個人目標にだけ復元する入力');
        $this->assertDatabaseCount('enrollment_notes', 0);
        $this->assertDatabaseCount('enrollment_goals', 0);
    }

    #[DataProvider('operableEnrollments')]
    public function test_assigned_coach_can_operate_in_each_status_and_after_student_withdrawal(
        EnrollmentStatus $status,
        UserStatus $studentStatus,
    ): void {
        $student = User::factory()->student()->create();
        $enrollment = Enrollment::factory()->for($student)->create(['status' => $status]);
        if ($studentStatus === UserStatus::Withdrawn) {
            app(UserWithdrawalService::class)->withdraw($student);
            $this->assertSoftDeleted($student);
            $this->assertNotSoftDeleted($enrollment);
        }
        $coach = $this->assignCoach($enrollment);
        $detail = route('enrollments.show', $enrollment);

        $this->actingAs($coach)->get($detail)->assertOk()->assertSeeText('コーチメモ');
        $this->post($this->storeUrl($enrollment), ['body' => '状態にかかわらず追加'])
            ->assertRedirect($detail);
        $note = EnrollmentNote::query()->where('enrollment_id', $enrollment->id)->sole();
        $url = $this->noteUrl($note);
        $this->get($detail)->assertOk()->assertSeeText($note->body);
        $this->get($url.'/edit')->assertOk()->assertSeeText($note->body);
        $this->patch($url, ['body' => '状態にかかわらず更新'])->assertRedirect($detail);
        $this->assertDatabaseHas('enrollment_notes', ['id' => $note->id, 'body' => '状態にかかわらず更新']);
        $this->delete($url)->assertRedirect($detail);
        $this->assertDatabaseMissing('enrollment_notes', ['id' => $note->id]);
    }

    public static function operableEnrollments(): array
    {
        return [
            '学習中' => [EnrollmentStatus::Learning, UserStatus::InProgress],
            '修了' => [EnrollmentStatus::Passed, UserStatus::InProgress],
            '学習中止' => [EnrollmentStatus::Failed, UserStatus::InProgress],
            '受講生が退会済み' => [EnrollmentStatus::Learning, UserStatus::Withdrawn],
        ];
    }

    public function test_unauthorized_writes_leave_the_database_unchanged(): void
    {
        $enrollment = Enrollment::factory()->create();
        $assigned = $this->assignCoach($enrollment);
        $former = User::factory()->coach()->create();
        CertificationCoachAssignment::factory()->unassigned()->create([
            'certification_id' => $enrollment->certification_id,
            'user_id' => $former->id,
        ]);
        $note = EnrollmentNote::factory()->for($enrollment)->for($former, 'author')->create();
        $before = $note->fresh()->getAttributes();
        $payload = ['body' => '未許可の書き込み'];

        foreach ([$enrollment->user, User::factory()->coach()->create(), $former] as $actor) {
            $this->actingAs($actor);
            foreach ($this->writes($note) as [$method, $url]) {
                $this->call($method, $url, $payload)->assertForbidden();
            }
        }
        $this->actingAs($assigned)->patch($this->noteUrl($note), $payload)->assertForbidden();

        $this->assertDatabaseCount('enrollment_notes', 1);
        $this->assertSame($before, $note->fresh()->getAttributes());
    }

    public function test_deleted_enrollment_or_missing_note_cannot_be_written_even_by_admin(): void
    {
        $note = EnrollmentNote::factory()->create();
        $before = $note->fresh()->getAttributes();
        $note->enrollment->delete();
        $this->actingAs(User::factory()->admin()->create());

        foreach ($this->writes($note) as [$method, $url]) {
            $this->call($method, $url, ['body' => '削除済み親への書き込み'])->assertNotFound();
        }
        $this->patch(url('/enrollment-notes/'.Str::ulid()), ['body' => '存在しないメモ'])->assertNotFound();
        $this->assertDatabaseCount('enrollment_notes', 1);
        $this->assertSame($before, $note->fresh()->getAttributes());
    }

    #[DataProvider('writeConflicts')]
    public function test_writes_recheck_the_current_state_at_the_enrollment_lock(
        string $method,
        string $conflict,
        int $expectedStatus,
    ): void {
        $enrollment = Enrollment::factory()->create();
        $coach = $this->assignCoach($enrollment);
        $note = EnrollmentNote::factory()->for($enrollment)->for($coach, 'author')->create();
        $before = $note->fresh()->getAttributes();
        $operation = $method === 'POST' ? $this->storeUrl($enrollment) : $this->noteUrl($note);
        $hasIntervened = false;

        // ルート束縛・入口認可が参照した状態を、親のロックSELECT直前に同一接続で変える。
        $intervene = match ($conflict) {
            'parent removed' => fn () => DB::table('enrollments')->where('id', $enrollment->id)->update(['deleted_at' => now()]),
            'note removed' => fn () => DB::table('enrollment_notes')->where('id', $note->id)->delete(),
            'coach detached' => fn () => DB::table('certification_coach_assignments')
                ->where('certification_id', $enrollment->certification_id)
                ->where('user_id', $coach->id)->update(['unassigned_at' => now()]),
        };
        $this->beforeEnrollmentLock(static function () use ($intervene): void {
            self::assertSame(1, $intervene());
        }, $hasIntervened);

        $response = $this->actingAs($coach)->call($method, $operation, ['body' => '競合のため保存しない']);
        $this->assertTrue($hasIntervened, '受講登録のロック取得直前に競合を再現できませんでした。');
        $response->assertStatus($expectedStatus);

        // 介入は書き込みトランザクション内にあるため、失敗時のロールバックで元に戻る。
        $this->assertDatabaseCount('enrollment_notes', 1);
        $this->assertSame($before, $note->fresh()->getAttributes());
    }

    public static function writeConflicts(): array
    {
        return [
            '追加前の親削除' => ['POST', 'parent removed', 404],
            '更新前の親削除' => ['PATCH', 'parent removed', 404],
            '更新前のメモ削除' => ['PATCH', 'note removed', 404],
            '追加前の担当解除' => ['POST', 'coach detached', 403],
            '更新前の担当解除' => ['PATCH', 'coach detached', 403],
        ];
    }

    #[DataProvider('actorWithdrawalWrites')]
    public function test_save_rejects_an_actor_withdrawn_after_authorization(string $method, UserRole $role): void
    {
        $enrollment = Enrollment::factory()->create();
        $coach = $this->assignCoach($enrollment);
        $actor = $role === UserRole::Coach ? $coach : User::factory()->admin()->create();
        $note = EnrollmentNote::factory()->for($enrollment)->for($coach, 'author')->create([
            'updated_at' => now()->subDay(),
        ]);
        $other = EnrollmentNote::factory()->for($enrollment)->create();
        $before = $note->fresh()->getAttributes();
        $otherBefore = $other->fresh()->getAttributes();
        $enrollmentBefore = $enrollment->fresh()->getAttributes();
        $actorBefore = $actor->fresh()->getAttributes();
        $hasIntervened = false;

        // 認証で保持されたインスタンスは変更せず、同じ接続でDB上のユーザーだけ退会させる。
        $this->beforeEnrollmentLock(function () use ($actor, $coach, $enrollment): void {
            app(UserWithdrawalService::class)->withdraw($actor->fresh());
            $this->assertSoftDeleted($actor);
            $this->assertSame(UserStatus::Withdrawn, User::withTrashed()->findOrFail($actor->id)->status);
            $this->assertSame(UserStatus::InProgress, $actor->status);
            $this->assertFalse($actor->trashed());
            $this->assertDatabaseHas('certification_coach_assignments', [
                'certification_id' => $enrollment->certification_id,
                'user_id' => $coach->id,
                'unassigned_at' => null,
            ]);
        }, $hasIntervened);

        $url = $method === 'POST' ? $this->storeUrl($enrollment) : $this->noteUrl($note);
        $response = $this->actingAs($actor)->call($method, $url, ['body' => '退会確定後は保存しない']);
        $this->assertTrue($hasIntervened, '認証後の退会を再現できませんでした。');
        $response->assertForbidden();

        $this->assertDatabaseCount('enrollment_notes', 2);
        $this->assertSame($before, $note->fresh()->getAttributes());
        $this->assertSame($otherBefore, $other->fresh()->getAttributes());
        $this->assertSame($enrollmentBefore, $enrollment->fresh()->getAttributes());
        // 同一トランザクションへ差し込んだ退会も、拒否時には元に戻る。
        $this->assertSame($actorBefore, $actor->fresh()->getAttributes());
        $this->assertDatabaseHas('certification_coach_assignments', [
            'certification_id' => $enrollment->certification_id,
            'user_id' => $coach->id,
            'unassigned_at' => null,
        ]);
    }

    public static function actorWithdrawalWrites(): array
    {
        return [
            '担当コーチの追加' => ['POST', UserRole::Coach],
            '担当コーチの更新' => ['PATCH', UserRole::Coach],
            '管理者の追加' => ['POST', UserRole::Admin],
            '管理者の更新' => ['PATCH', UserRole::Admin],
        ];
    }

    public function test_update_rolls_back_a_body_written_before_an_exception(): void
    {
        $note = EnrollmentNote::factory()->create(['body' => 'ロールバック前の本文']);
        $before = $note->fresh()->getAttributes();
        $connection = DB::connection();
        $dispatcher = $connection->getEventDispatcher();
        $connection->setEventDispatcher(clone $dispatcher);
        $connection->listen(function (QueryExecuted $query) use ($note): void {
            if (preg_match('/^\s*update\s+[`"]?enrollment_notes\b/i', $query->sql) === 1) {
                $this->assertDatabaseHas('enrollment_notes', ['id' => $note->id, 'body' => 'ロールバック対象']);
                throw new RuntimeException('メモ更新後のテスト例外');
            }
        });

        try {
            $this->withoutExceptionHandling()->actingAs(User::factory()->admin()->create())
                ->patch($this->noteUrl($note), ['body' => 'ロールバック対象']);
            $this->fail('更新後の例外が発生しませんでした。');
        } catch (RuntimeException $exception) {
            $this->assertSame('メモ更新後のテスト例外', $exception->getMessage());
        } finally {
            $connection->setEventDispatcher($dispatcher);
        }

        $this->assertSame($before, $note->fresh()->getAttributes());
    }

    private function beforeEnrollmentLock(Closure $intervene, bool &$hasIntervened): void
    {
        DB::connection()->beforeExecuting(static function (string $sql) use ($intervene, &$hasIntervened): void {
            if (! $hasIntervened && preg_match('/\bfrom\s+[`"]?enrollments\b.*\bfor\s+update\b/is', $sql) === 1) {
                $hasIntervened = true;
                $intervene();
            }
        });
    }

    private function writes(EnrollmentNote $note): array
    {
        return [
            ['POST', $this->storeUrl($note->enrollment)],
            ['PATCH', $this->noteUrl($note)],
        ];
    }

    private function storeUrl(Enrollment $enrollment): string
    {
        return url("/enrollments/{$enrollment->id}/notes");
    }

    private function noteUrl(EnrollmentNote $note): string
    {
        return url("/enrollment-notes/{$note->id}");
    }

    private function assignCoach(Enrollment $enrollment): User
    {
        $coach = User::factory()->coach()->create();
        CertificationCoachAssignment::factory()->create([
            'certification_id' => $enrollment->certification_id,
            'user_id' => $coach->id,
        ]);

        return $coach;
    }
}
