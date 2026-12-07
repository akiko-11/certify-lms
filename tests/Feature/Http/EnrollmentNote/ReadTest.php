<?php

declare(strict_types=1);

namespace Tests\Feature\Http\EnrollmentNote;

use App\Models\CertificationCoachAssignment;
use App\Models\Enrollment;
use App\Models\EnrollmentNote;
use App\Models\User;
use App\Services\UserWithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReadTest extends TestCase
{
    use RefreshDatabase;

    public function test_assigned_coach_sees_the_empty_list_and_add_form(): void
    {
        $enrollment = Enrollment::factory()->create();
        $coach = User::factory()->coach()->create();
        $this->assignCoach($enrollment, $coach);

        $this->actingAs($coach)->get(route('enrollments.show', $enrollment))
            ->assertOk()
            ->assertSeeText('コーチメモ')
            ->assertSeeText('まだメモがありません。')
            ->assertSee('action="'.url("/enrollments/{$enrollment->id}/notes").'"', false)
            ->assertSee('name="body"', false);
    }

    public function test_student_detail_hides_notes_and_does_not_query_the_notes_table(): void
    {
        $author = User::factory()->coach()->create(['name' => 'メモ専用の作成者名']);
        $note = EnrollmentNote::factory()->for($author, 'author')->create(['body' => '受講生には見えない本文']);
        $enrollment = $note->enrollment;
        $operation = url("/enrollment-notes/{$note->id}");
        $this->actingAs($enrollment->user);

        DB::enableQueryLog();
        try {
            $this->get(route('enrollments.show', $enrollment))->assertOk()
                ->assertDontSeeText('コーチメモ')
                ->assertDontSee($note->body)
                ->assertDontSee($note->id)
                ->assertDontSee($author->name)
                ->assertDontSee(url("/enrollments/{$enrollment->id}/notes"))
                ->assertDontSee($operation);

            foreach (DB::getQueryLog() as $query) {
                $this->assertStringNotContainsString('enrollment_notes', strtolower($query['query']));
            }
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->get($operation.'/edit')->assertForbidden();
    }

    public function test_only_the_author_and_administrator_have_edit_and_delete_controls(): void
    {
        $enrollment = Enrollment::factory()->create();
        $coach = User::factory()->coach()->create();
        $this->assignCoach($enrollment, $coach);
        $own = EnrollmentNote::factory()->for($enrollment)->for($coach, 'author')->create();
        $other = EnrollmentNote::factory()->for($enrollment)->create();
        $detail = route('enrollments.show', $enrollment);
        $ownUrl = url("/enrollment-notes/{$own->id}");
        $otherUrl = url("/enrollment-notes/{$other->id}");

        $this->actingAs($coach)->get($detail)->assertOk()
            ->assertSee('href="'.$ownUrl.'/edit"', false)
            ->assertSee('action="'.$ownUrl.'"', false)
            ->assertSee("confirm('このメモを削除しますか？')", false)
            ->assertSeeText($other->body)
            ->assertDontSee($otherUrl);
        $this->get($ownUrl.'/edit')->assertOk()->assertSeeText('コーチメモを編集');
        $this->get($otherUrl.'/edit')->assertForbidden();

        $this->actingAs(User::factory()->admin()->create())->get($detail)->assertOk()
            ->assertSeeText($own->body)->assertSeeText($other->body)
            ->assertSee('href="'.$ownUrl.'/edit"', false)->assertSee('action="'.$ownUrl.'"', false)
            ->assertSee('href="'.$otherUrl.'/edit"', false)->assertSee('action="'.$otherUrl.'"', false);
        $this->get($otherUrl.'/edit')->assertOk()->assertSeeText($other->body);
    }

    public function test_reassignment_revokes_the_former_coach_and_grants_the_new_coach_read_access(): void
    {
        $enrollment = Enrollment::factory()->create();
        $former = User::factory()->coach()->create();
        $assignment = $this->assignCoach($enrollment, $former);
        $note = EnrollmentNote::factory()->for($enrollment)->for($former, 'author')->create();
        $detail = route('enrollments.show', $enrollment);
        $edit = url("/enrollment-notes/{$note->id}/edit");

        $this->actingAs($former)->get($edit)->assertOk();
        $assignment->update(['unassigned_at' => now()]);
        $this->actingAs($former->fresh())->get($detail)->assertForbidden();
        $this->get($edit)->assertForbidden();

        $newCoach = User::factory()->coach()->create();
        $this->actingAs($newCoach)->get($detail)->assertForbidden();
        $this->get($edit)->assertForbidden();
        $this->assignCoach($enrollment, $newCoach);
        $this->actingAs($newCoach->fresh())->get($detail)->assertOk()
            ->assertSeeText($note->body)
            ->assertDontSee($edit);
    }

    public function test_list_is_scoped_to_the_enrollment_and_orders_all_notes_by_creation_then_id(): void
    {
        $enrollment = Enrollment::factory()->create();
        $admin = User::factory()->admin()->create();
        $sameTime = now()->subDay();
        $oldestTime = $sameTime->copy()->subDay();
        $older = EnrollmentNote::factory()->for($enrollment)->create([
            'body' => '最古のメモ',
            'created_at' => $oldestTime,
            'updated_at' => $oldestTime,
        ]);
        $higher = EnrollmentNote::factory()->for($enrollment)->create([
            'id' => '01H00000000000000000000002',
            'body' => '同時刻の大きいID',
            'created_at' => $sameTime,
            'updated_at' => $sameTime,
        ]);
        $lower = EnrollmentNote::factory()->for($enrollment)->create([
            'id' => '01H00000000000000000000001',
            'body' => '同時刻の小さいID',
            'created_at' => $sameTime,
            'updated_at' => $sameTime,
        ]);
        $newest = [];
        foreach (range(1, 26) as $index) {
            $createdAt = $sameTime->copy()->addMinutes($index);
            $newest[] = EnrollmentNote::factory()->for($enrollment)->create([
                'body' => "表示順のメモ{$index}番",
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ])->body;
        }
        $anotherStudent = Enrollment::factory()->for($enrollment->certification)->create();
        $anotherCertificate = Enrollment::factory()->for($enrollment->user)->create();
        EnrollmentNote::factory()->for($anotherStudent)->create(['body' => '別の受講生のメモ']);
        EnrollmentNote::factory()->for($anotherCertificate)->create(['body' => '同じ受講生の別資格のメモ']);
        $detail = route('enrollments.show', $enrollment);

        $this->actingAs($admin)->get($detail)->assertOk()
            ->assertSeeTextInOrder([...array_reverse($newest), $higher->body, $lower->body, $older->body])
            ->assertDontSeeText('別の受講生のメモ')
            ->assertDontSeeText('同じ受講生の別資格のメモ');

        $this->patch(url("/enrollment-notes/{$older->id}"), ['body' => '最古のメモを更新'])
            ->assertRedirect($detail);
        $this->assertTrue($older->fresh()->updated_at->gt($sameTime->copy()->addMinutes(26)));
        $this->get($detail)->assertOk()
            ->assertSeeTextInOrder([...array_reverse($newest), $higher->body, $lower->body, '最古のメモを更新']);
    }

    public function test_list_renders_current_author_details_and_escapes_a_multiline_body(): void
    {
        $author = User::factory()->coach()->create(['name' => '初期の作成者', 'avatar_url' => '/images/demo/old-note.png']);
        $note = EnrollmentNote::factory()->for($author, 'author')->create([
            'created_at' => '2025-03-04 12:34:00',
            'body' => "メモの１行目\n<script>alert(11)</script>\n<b>文字列</b>",
        ]);
        $detail = route('enrollments.show', $note->enrollment);

        $response = $this->actingAs(User::factory()->admin()->create())->get($detail)->assertOk()
            ->assertSeeText($author->name)->assertSee($author->avatar_url)
            ->assertSeeText('2025-03-04 12:34')
            ->assertDontSee('<script>alert(11)</script>', false)
            ->assertDontSee('<b>文字列</b>', false);
        $this->assertMatchesRegularExpression(
            '/class="[^"]*\bwhitespace-pre-line\b[^"]*"[^>]*>\s*'.preg_quote(e($note->body), '/').'\s*<\/div>/u',
            $response->getContent(),
        );

        $author->update(['name' => '変更後の作成者', 'avatar_url' => '/images/demo/new-note.png']);
        $this->get($detail)->assertOk()->assertSeeText('変更後の作成者')->assertSee('/images/demo/new-note.png')
            ->assertDontSeeText('初期の作成者')->assertDontSee('/images/demo/old-note.png');

        app(UserWithdrawalService::class)->withdraw($author);
        $this->assertSoftDeleted($author);
        $this->assertDatabaseHas('enrollment_notes', ['id' => $note->id, 'author_id' => $author->id]);
        $this->get($detail)->assertOk()->assertSeeText('変更後の作成者')->assertSee($note->body);
    }

    public function test_missing_notes_are_not_found_and_deleted_enrollments_hide_notes_even_for_admins(): void
    {
        $enrollment = Enrollment::factory()->create();
        $coach = User::factory()->coach()->create();
        $this->assignCoach($enrollment, $coach);
        $note = EnrollmentNote::factory()->for($enrollment)->for($coach, 'author')->create();
        $enrollment->delete();

        foreach ([$coach, User::factory()->admin()->create()] as $actor) {
            $this->actingAs($actor)->get(route('enrollments.show', $enrollment))->assertOk()
                ->assertDontSeeText('コーチメモ')->assertDontSeeText($note->body)
                ->assertDontSee(url("/enrollment-notes/{$note->id}"))
                ->assertDontSee(url("/enrollments/{$enrollment->id}/notes"));
            $this->get(url("/enrollment-notes/{$note->id}/edit"))->assertNotFound();
        }
        $this->get(url('/enrollment-notes/'.Str::ulid().'/edit'))->assertNotFound();
    }

    public function test_named_note_routes_match_the_specification_and_redirect_guests_to_login(): void
    {
        $operations = [
            ['POST', 'enrollments/{enrollment}/notes', 'enrollments.notes.store', 'enrollment'],
            ['GET', 'enrollment-notes/{note}/edit', 'enrollment-notes.edit', 'note'],
            ['PATCH', 'enrollment-notes/{note}', 'enrollment-notes.update', 'note'],
            ['DELETE', 'enrollment-notes/{note}', 'enrollment-notes.destroy', 'note'],
        ];
        $routes = $this->app['router']->getRoutes();
        foreach ($operations as [$method, $uri, $name]) {
            $registered = $routes->getByName($name);
            $this->assertNotNull($registered, "ルート {$name} が登録されていません。");
            $this->assertSame($uri, $registered->uri());
            $this->assertSame($method === 'GET' ? ['GET', 'HEAD'] : [$method], $registered->methods());
        }

        $enrollment = Enrollment::factory()->create();
        $note = EnrollmentNote::factory()->for($enrollment)->create();
        $ids = ['enrollment' => $enrollment->id, 'note' => $note->id];
        $login = route('login');
        $this->get(route('enrollments.show', $enrollment))->assertRedirect($login);
        foreach ($operations as [$method, , $name, $parameter]) {
            $this->call($method, route($name, [$parameter => $ids[$parameter]]))->assertRedirect($login);
        }
        $this->assertDatabaseCount('enrollment_notes', 1);
        $this->assertDatabaseHas('enrollment_notes', ['id' => $note->id, 'body' => $note->body]);
    }

    public function test_enrollment_author_and_assignment_queries_do_not_grow_with_note_count(): void
    {
        $enrollment = Enrollment::factory()->create();
        $coach = User::factory()->coach()->create();
        $this->assignCoach($enrollment, $coach);
        $admin = User::factory()->admin()->create();
        $first = EnrollmentNote::factory()->for($enrollment)->for($coach, 'author')->create();
        $detail = route('enrollments.show', $enrollment);
        $viewers = [$coach, $admin];
        $baseline = [];
        foreach ($viewers as $viewer) {
            $baseline[$viewer->id] = $this->countNoteRelatedQueries($viewer, $detail, $first->body);
        }

        foreach (range(1, 12) as $index) {
            EnrollmentNote::factory()->for($enrollment)->for($coach, 'author')
                ->create(['body' => "自作メモのクエリ比較{$index}番"]);
        }
        foreach ($viewers as $viewer) {
            $this->assertNoteQueriesDoNotIncrease($viewer, $detail, '自作メモのクエリ比較12番', $baseline[$viewer->id]);
        }

        foreach (range(1, 12) as $index) {
            $author = User::factory()->coach()->create();
            EnrollmentNote::factory()->for($enrollment)->for($author, 'author')
                ->create(['body' => "他者メモのクエリ比較{$index}番"]);
        }
        foreach ($viewers as $viewer) {
            $this->assertNoteQueriesDoNotIncrease($viewer, $detail, '他者メモのクエリ比較12番', $baseline[$viewer->id]);
        }
    }

    private function assertNoteQueriesDoNotIncrease(User $viewer, string $url, string $body, array $baseline): void
    {
        $counts = $this->countNoteRelatedQueries($viewer, $url, $body);
        foreach ($counts as $table => $count) {
            $this->assertLessThanOrEqual($baseline[$table], $count, "{$viewer->role->value} の {$table} クエリ数が増加しました。");
        }
    }

    private function countNoteRelatedQueries(User $viewer, string $url, string $body): array
    {
        $this->actingAs($viewer->fresh());
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->get($url)->assertOk()->assertSeeText($body);

            $queries = DB::getQueryLog();
            $counts = [];
            foreach (['enrollments', 'users', 'certification_coach_assignments'] as $table) {
                $counts[$table] = count(array_filter($queries, static fn (array $query): bool => preg_match('/\b'.$table.'\b/i', $query['query']) === 1
                ));
            }

            return $counts;
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    private function assignCoach(Enrollment $enrollment, User $coach): CertificationCoachAssignment
    {
        return CertificationCoachAssignment::factory()->create([
            'certification_id' => $enrollment->certification_id,
            'user_id' => $coach->id,
        ]);
    }
}
