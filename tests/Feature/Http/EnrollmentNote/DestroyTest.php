<?php

declare(strict_types=1);

namespace Tests\Feature\Http\EnrollmentNote;

use App\Enums\UserStatus;
use App\Models\CertificationCoachAssignment;
use App\Models\Enrollment;
use App\Models\EnrollmentGoal;
use App\Models\EnrollmentNote;
use App\Models\User;
use App\Services\UserWithdrawalService;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DestroyTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('permittedActors')]
    public function test_authorized_actor_physically_deletes_only_the_target(string $role): void
    {
        $enrollment = Enrollment::factory()->create();
        $coach = User::factory()->coach()->create();
        $this->assignCoach($enrollment, $coach);
        $note = EnrollmentNote::factory()->for($enrollment)->for($coach, 'author')->create();
        $other = EnrollmentNote::factory()->for($enrollment)->for($coach, 'author')->create();
        $otherBefore = $other->fresh()->getAttributes();
        $actor = $role === 'coach' ? $coach : User::factory()->admin()->create();
        $url = $this->noteUrl($note);
        $detail = route('enrollments.show', $enrollment);

        $this->actingAs($actor)->post($url, ['_method' => 'DELETE'])
            ->assertRedirect($detail)
            ->assertSessionHas('success', 'メモを削除しました。');
        $this->get($detail)->assertOk()->assertSeeText('メモを削除しました。');
        $this->assertDatabaseMissing('enrollment_notes', ['id' => $note->id]);
        $this->assertSame($otherBefore, $other->fresh()->getAttributes());
        $this->assertNotSoftDeleted($enrollment);
        $this->assertDatabaseHas('users', ['id' => $coach->id]);

        $this->delete($url)->assertNotFound();
        $this->patch($url, ['body' => '削除済みメモへの更新'])->assertNotFound();
    }

    public static function permittedActors(): array
    {
        return [
            '自作メモの担当コーチ' => ['coach'],
            '他者メモを削除する管理者' => ['admin'],
        ];
    }

    public function test_unauthorized_actors_cannot_delete_the_note(): void
    {
        $enrollment = Enrollment::factory()->create();
        $author = User::factory()->coach()->create();
        $assignment = $this->assignCoach($enrollment, $author);
        $assignment->update(['unassigned_at' => now()]);
        $assigned = User::factory()->coach()->create();
        $this->assignCoach($enrollment, $assigned);
        $note = EnrollmentNote::factory()->for($enrollment)->for($author, 'author')->create();
        $before = $note->fresh()->getAttributes();
        $url = $this->noteUrl($note);

        foreach ([$assigned, User::factory()->coach()->create(), $author, $enrollment->user] as $actor) {
            $this->actingAs($actor)->delete($url)->assertForbidden();
            $this->assertSame($before, $note->fresh()->getAttributes());
        }
    }

    public function test_unenrollment_keeps_notes_and_removes_personal_goals(): void
    {
        $enrollment = Enrollment::factory()->learning()->create();
        $note = EnrollmentNote::factory()->for($enrollment)->create();
        $before = $note->fresh()->getAttributes();
        $goal = EnrollmentGoal::factory()->for($enrollment)->create();
        $otherEnrollment = Enrollment::factory()->for($enrollment->user)->create();
        $otherGoal = EnrollmentGoal::factory()->for($otherEnrollment)->create();

        $this->actingAs($enrollment->user)->delete(route('enrollments.destroy', $enrollment))
            ->assertRedirect(route('enrollments.index'));
        $this->assertSoftDeleted($enrollment);
        $this->assertDatabaseMissing('enrollment_goals', ['id' => $goal->id]);
        $this->assertDatabaseHas('enrollment_goals', ['id' => $otherGoal->id]);
        $this->assertSame($before, $note->fresh()->getAttributes());

        $this->actingAs(User::factory()->admin()->create())->delete($this->noteUrl($note))->assertNotFound();
        $this->assertSame($before, $note->fresh()->getAttributes());
    }

    public function test_physically_deleting_the_enrollment_cascades_only_to_its_notes(): void
    {
        $enrollment = Enrollment::factory()->create();
        $author = User::factory()->coach()->create();
        $note = EnrollmentNote::factory()->for($enrollment)->for($author, 'author')->create();
        $other = EnrollmentNote::factory()->for($author, 'author')->create();

        DB::table('enrollments')->where('id', $enrollment->id)->delete();

        $this->assertDatabaseMissing('enrollments', ['id' => $enrollment->id]);
        $this->assertDatabaseMissing('enrollment_notes', ['id' => $note->id]);
        $this->assertDatabaseHas('enrollment_notes', ['id' => $other->id]);
        $this->assertDatabaseHas('users', ['id' => $author->id]);
    }

    public function test_foreign_key_restricts_physically_deleting_the_author_until_notes_are_removed(): void
    {
        $author = User::factory()->coach()->create();
        $note = EnrollmentNote::factory()->for($author, 'author')->create();
        $before = $note->fresh()->getAttributes();

        try {
            DB::table('users')->where('id', $author->id)->delete();
            $this->fail('メモの作成者が物理削除されました。');
        } catch (QueryException $exception) {
            $this->assertSame('23000', $exception->errorInfo[0]);
            $this->assertStringContainsString('enrollment_notes', $exception->getMessage());
        }

        $this->assertDatabaseHas('users', ['id' => $author->id]);
        $this->assertSame($before, $note->fresh()->getAttributes());

        DB::table('enrollment_notes')->where('id', $note->id)->delete();
        DB::table('users')->where('id', $author->id)->delete();
        $this->assertDatabaseMissing('users', ['id' => $author->id]);
    }

    #[DataProvider('deleteConflicts')]
    public function test_delete_rechecks_the_current_state_at_the_enrollment_lock(string $conflict, int $expectedStatus): void
    {
        $enrollment = Enrollment::factory()->create();
        $coach = User::factory()->coach()->create();
        $assignment = $this->assignCoach($enrollment, $coach);
        $note = EnrollmentNote::factory()->for($enrollment)->for($coach, 'author')->create();
        $before = $note->fresh()->getAttributes();
        $hasIntervened = false;

        // ルート束縛・入口認可と親のロックSELECTの間を同一接続で再現する。
        $this->beforeEnrollmentLock(static function () use ($conflict, $enrollment, $assignment): void {
            $affected = $conflict === 'parent removed'
                ? DB::table('enrollments')->where('id', $enrollment->id)->update(['deleted_at' => now()])
                : DB::table('certification_coach_assignments')->where('id', $assignment->id)->update(['unassigned_at' => now()]);
            self::assertSame(1, $affected);
        }, $hasIntervened);

        $response = $this->actingAs($coach)->delete($this->noteUrl($note));
        $this->assertTrue($hasIntervened, '受講登録のロック取得直前に競合を再現できませんでした。');
        $response->assertStatus($expectedStatus);
        $this->assertSame($before, $note->fresh()->getAttributes());
    }

    public static function deleteConflicts(): array
    {
        return [
            '削除前の親削除' => ['parent removed', 404],
            '削除前の担当解除' => ['coach detached', 403],
        ];
    }

    #[DataProvider('permittedActors')]
    public function test_delete_rejects_an_actor_withdrawn_after_authorization(string $role): void
    {
        $enrollment = Enrollment::factory()->create();
        $coach = User::factory()->coach()->create();
        $assignment = $this->assignCoach($enrollment, $coach);
        $actor = $role === 'coach' ? $coach : User::factory()->admin()->create();
        $note = EnrollmentNote::factory()->for($enrollment)->for($coach, 'author')->create();
        $other = EnrollmentNote::factory()->for($enrollment)->create();
        $before = $note->fresh()->getAttributes();
        $otherBefore = $other->fresh()->getAttributes();
        $enrollmentBefore = $enrollment->fresh()->getAttributes();
        $actorBefore = $actor->fresh()->getAttributes();
        $assignmentBefore = $assignment->fresh()->getAttributes();
        $hasIntervened = false;

        // 認証で保持されたインスタンスは変更せず、同じ接続でDB上のユーザーだけ退会させる。
        $this->beforeEnrollmentLock(function () use ($actor, $assignment, $assignmentBefore): void {
            app(UserWithdrawalService::class)->withdraw($actor->fresh());
            $this->assertSoftDeleted($actor);
            $this->assertSame(UserStatus::Withdrawn, User::withTrashed()->findOrFail($actor->id)->status);
            $this->assertSame(UserStatus::InProgress, $actor->status);
            $this->assertFalse($actor->trashed());
            $this->assertSame($assignmentBefore, $assignment->fresh()->getAttributes());
        }, $hasIntervened);

        $response = $this->actingAs($actor)->delete($this->noteUrl($note));
        $this->assertTrue($hasIntervened, '認証後の退会を再現できませんでした。');
        $response->assertForbidden();

        $this->assertDatabaseCount('enrollment_notes', 2);
        $this->assertSame($before, $note->fresh()->getAttributes());
        $this->assertSame($otherBefore, $other->fresh()->getAttributes());
        $this->assertSame($enrollmentBefore, $enrollment->fresh()->getAttributes());
        // 同一トランザクションへ差し込んだ退会も、拒否時には元に戻る。
        $this->assertSame($actorBefore, $actor->fresh()->getAttributes());
        $this->assertSame($assignmentBefore, $assignment->fresh()->getAttributes());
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

    private function noteUrl(EnrollmentNote $note): string
    {
        return url("/enrollment-notes/{$note->id}");
    }

    private function assignCoach(Enrollment $enrollment, User $coach): CertificationCoachAssignment
    {
        return CertificationCoachAssignment::factory()->create([
            'certification_id' => $enrollment->certification_id,
            'user_id' => $coach->id,
        ]);
    }
}
