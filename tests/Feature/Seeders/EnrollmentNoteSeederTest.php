<?php

declare(strict_types=1);

namespace Tests\Feature\Seeders;

use App\Enums\UserRole;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\EnrollmentNote;
use App\Models\User;
use Database\Seeders\CertificationCategorySeeder;
use Database\Seeders\CertificationSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\EnrollmentNoteSeeder;
use Database\Seeders\EnrollmentSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EnrollmentNoteSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_initial_seeding_populates_notes_for_demo_students_certifications_and_staff(): void
    {
        $manual = Enrollment::factory()->for(Certification::factory()->draft())->create();
        $manualNote = EnrollmentNote::factory()->for($manual)->create(['body' => '手動で登録した既存メモ']);
        $manualBefore = $manualNote->fresh()->getAttributes();

        $seeder = new class extends DatabaseSeeder
        {
            protected function resolve($class): Seeder
            {
                // DatabaseSeederの呼び出し順を通し、メモに関係する依存Seederを実行する。
                return match ($class) {
                    UserSeeder::class, CertificationCategorySeeder::class, CertificationSeeder::class,
                    EnrollmentSeeder::class, EnrollmentNoteSeeder::class => parent::resolve($class),
                    default => new class extends Seeder
                    {
                        public function run(): void {}
                    },
                };
            }
        };
        $seeder->setContainer($this->app)();

        $notes = EnrollmentNote::query()
            ->where('enrollment_id', '!=', $manual->id)
            ->with(['author', 'enrollment.user', 'enrollment.certification.coaches'])
            ->get();

        foreach ($notes as $note) {
            $this->assertNotNull($note->enrollment);
            $this->assertNotNull($note->author);
            $this->assertSame(UserRole::Student, $note->enrollment->user->role);
            $this->assertContains($note->author->role, [UserRole::Admin, UserRole::Coach]);
        }

        $this->assertGreaterThanOrEqual(2, $notes->pluck('enrollment.user_id')->unique()->count());
        $this->assertGreaterThanOrEqual(2, $notes->pluck('enrollment.certification_id')->unique()->count());
        $this->assertGreaterThanOrEqual(2, $notes->filter(
            static fn (EnrollmentNote $note): bool => $note->author->role === UserRole::Coach
        )->pluck('author.id')->unique()->count());
        $this->assertTrue($notes->contains(static fn (EnrollmentNote $note): bool => $note->author->role === UserRole::Admin));

        $fixed = User::query()->where('email', 'student@certify-lms.test')->sole();
        $coach = User::query()->where('email', 'coach@certify-lms.test')->sole();
        $fixedNotes = $notes->where('enrollment.user_id', $fixed->id);
        $assignedNotes = $fixedNotes->filter(static fn (EnrollmentNote $note): bool => $note->enrollment->certification->coaches->contains('id', $coach->id)
        );

        $this->assertTrue($assignedNotes->groupBy('enrollment_id')->contains(
            static fn ($group): bool => $group->contains('author.id', $coach->id)
                && $group->contains(static fn (EnrollmentNote $note): bool => $note->author->id !== $coach->id)
        ), '固定の担当コーチが同じ受講登録で自作メモと他者のメモを確認できること。');
        $this->assertTrue($notes->contains(static fn (EnrollmentNote $note): bool => ! $note->enrollment->certification->coaches->contains('id', $coach->id)
        ), '固定の担当コーチの担当外資格にもメモがあること。');

        $this->assertSame($manualBefore, $manualNote->fresh()->getAttributes());
        $this->assertSame([$manualNote->id], EnrollmentNote::query()->where('enrollment_id', $manual->id)->pluck('id')->all());
    }
}
