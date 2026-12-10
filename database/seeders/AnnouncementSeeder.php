<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\AnnouncementTargetType;
use App\Enums\UserRole;
use App\Models\Announcement;
use App\Models\User;
use App\Services\AnnouncementRecipients;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Uid\Uuid;

final class AnnouncementSeeder extends Seeder
{
    public function run(AnnouncementRecipients $recipients): void
    {
        $admin = User::query()->where('role', UserRole::Admin)->where('email', 'admin@certify-lms.test')->first();
        $student = $recipients->students()->where('email', 'student@certify-lms.test')->first();
        $certification = $student?->enrollments()->learning()
            ->whereIn('certification_id', $recipients->certifications()->select('id'))
            ->orderBy('certification_id')->first()?->certification;

        if ($admin === null || $student === null || $certification === null) {
            $this->command?->warn('AnnouncementSeeder: 固定アカウントと学習中の受講登録が必要です。');

            return;
        }

        $samples = [
            [
                AnnouncementTargetType::AllStudents,
                ['title' => 'メンテナンスのお知らせ', 'body' => 'サービスのメンテナンスを予定しています。'],
                fn () => $recipients->students()->get(),
            ],
            [
                AnnouncementTargetType::Certification,
                [
                    'title' => '資格教材の更新',
                    'body' => '対象資格の教材を更新しました。',
                    'target_certification_id' => $certification->id,
                    'target_certification_name' => $certification->name,
                ],
                fn () => $recipients->students()->whereHas('enrollments', fn ($query) => $query
                    ->where('certification_id', $certification->id)->learning())->get(),
            ],
            [
                AnnouncementTargetType::User,
                [
                    'title' => '学習フォローのご案内',
                    'body' => '学習内容についてご不明な点は担当コーチへご相談ください。',
                    'target_user_id' => $student->id,
                    'target_user_name' => $student->name,
                ],
                fn () => collect([$student]),
            ],
        ];

        foreach ($samples as [$target, $attributes, $selectStudents]) {
            $token = Uuid::v5(Uuid::fromString('6d502190-575e-46a8-a756-6d3042ec3fc7'), 'announcement-demo:'.$target->value)->toRfc4122();

            DB::transaction(function () use ($admin, $target, $attributes, $selectStudents, $token): void {
                $announcement = Announcement::firstOrCreate(['submission_token' => $token], $attributes + [
                    'target_type' => $target,
                    'created_by_user_id' => $admin->id,
                    'created_by_name' => $admin->name,
                    'dispatched_count' => 0,
                    'dispatched_at' => now(),
                ]);
                if (! $announcement->wasRecentlyCreated) {
                    return;
                }

                $students = $selectStudents();
                $notification = $announcement->notificationAttributes();
                foreach ($students as $recipient) {
                    $recipient->notifications()->create($notification + ['id' => (string) Str::uuid()]);
                }
                $announcement->update(['dispatched_count' => $students->count()]);
            });
        }
    }
}
