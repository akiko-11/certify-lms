<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\Enrollment;
use App\Models\EnrollmentNote;
use App\Models\User;
use Illuminate\Database\Seeder;
use Symfony\Component\Uid\Ulid;

final class EnrollmentNoteSeeder extends Seeder
{
    /**
     * @param list<string> $fixedEnrollmentIds
     * @param list<string> $demoEnrollmentIds
     */
    public function run(array $fixedEnrollmentIds = [], array $demoEnrollmentIds = []): void
    {
        $admin = User::query()
            ->where('role', UserRole::Admin)
            ->where('email', 'admin@certify-lms.test')
            ->first();

        $enrollments = Enrollment::query()
            ->whereKey(array_merge($fixedEnrollmentIds, $demoEnrollmentIds))
            ->with('certification.coaches')
            ->get();

        foreach ($enrollments as $enrollment) {
            $coaches = $enrollment->certification->coaches->sortBy('id');
            $fixed = in_array($enrollment->id, $fixedEnrollmentIds, true);
            foreach ($fixed ? $coaches : $coaches->take(2) as $coach) {
                $this->seedNote($enrollment, $coach, '次回の面談で、学習状況とつまずいた箇所を確認する。');
            }

            if ($fixed && $admin !== null) {
                $this->seedNote($enrollment, $admin, '担当コーチと進捗を共有し、次回のフォロー内容を確認する。');
            }
        }
    }

    private function seedNote(Enrollment $enrollment, User $author, string $body): void
    {
        // サンプルのIDを固定し、再実行時も編集済みメモを上書きしない。
        $timestamp = substr((new Ulid($enrollment->id))->toBinary(), 0, 6);
        $suffix = substr(hash('sha256', 'enrollment-note:'.$enrollment->id.':'.$author->id, true), 0, 10);
        $id = Ulid::fromBinary($timestamp.$suffix)->toBase32();

        EnrollmentNote::unguarded(fn () => $enrollment->notes()->firstOrCreate(
            ['id' => $id],
            ['author_id' => $author->id, 'body' => $body],
        ));
    }
}
