<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\NotificationType;
use App\Models\Certification;
use App\Models\CertificationCategory;
use App\Models\CertificationCoachAssignment;
use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use App\Services\NotificationEvent;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Uid\Ulid;

final class NotificationSeeder extends Seeder
{
    public function run(): void
    {
        $accounts = User::query()->whereIn('email', [
            'student@certify-lms.test', 'coach@certify-lms.test', 'coach2@certify-lms.test', 'admin@certify-lms.test',
        ])->get()->keyBy('email');
        $student = $accounts->get('student@certify-lms.test');
        $coach = $accounts->get('coach@certify-lms.test');
        $otherCoach = $accounts->get('coach2@certify-lms.test');
        $admin = $accounts->get('admin@certify-lms.test');
        $category = CertificationCategory::query()->orderBy('id')->first();

        if ($student === null || $coach === null || $otherCoach === null || $admin === null || $category === null) {
            $this->command?->warn('NotificationSeeder: 固定アカウントと資格分類が必要です。');

            return;
        }

        DB::transaction(function () use ($student, $coach, $otherCoach, $admin, $category): void {
            // Keep demo messages and meetings separate from the existing learners' rooms and bookings.
            $published = $this->certification($student, $admin, $category, true);
            $draft = $this->certification($student, $admin, $category, false);
            foreach ([$published, $draft] as $certification) {
                CertificationCoachAssignment::firstOrCreate(
                    ['certification_id' => $certification->id, 'user_id' => $coach->id],
                    ['assigned_by_user_id' => $admin->id, 'assigned_at' => now()],
                );
            }

            $enrollment = Enrollment::firstOrCreate(
                ['user_id' => $student->id, 'certification_id' => $published->id],
                Enrollment::factory()->learning()->raw(['user_id' => $student->id, 'certification_id' => $published->id]),
            );

            $this->seedChat($enrollment, $student, $coach, $otherCoach);
            $this->seedMeetings($enrollment, $student, $coach);
            $this->seedAnswers($published, $student, $coach, 8);
            $this->seedAnswers($draft, $student, $coach, 1);
        });
    }

    private function certification(User $student, User $admin, CertificationCategory $category, bool $published): Certification
    {
        $sample = $published ? '公開' : '非公開';
        $id = $this->demoId($student->id, 'certification-'.$sample);
        $factory = $published ? Certification::factory()->published() : Certification::factory()->draft();

        return Certification::firstOrCreate(['id' => $id], $factory->raw([
            'name' => '通知確認用資格（'.$sample.'）',
            'category_id' => $category->id,
            'created_by_user_id' => $admin->id,
            'updated_by_user_id' => $admin->id,
        ]));
    }

    private function seedChat(Enrollment $enrollment, User $student, User $coach, User $otherCoach): void
    {
        $room = ChatRoom::firstOrCreate(['enrollment_id' => $enrollment->id]);
        foreach ([$student, $coach, $otherCoach] as $member) {
            $room->members()->firstOrCreate(['user_id' => $member->id], ['joined_at' => now()]);
        }

        foreach ([[$student, $coach], [$coach, $student]] as [$sender, $recipient]) {
            for ($i = 1; $i <= 12; $i++) {
                $message = ChatMessage::firstOrCreate(
                    ['id' => $this->demoId($room->id, 'message-'.$sender->id.'-'.$i)],
                    ['chat_room_id' => $room->id, 'sender_user_id' => $sender->id, 'body' => '通知確認用のメッセージ '.$i],
                );
                $event = new NotificationEvent(NotificationType::ChatMessage, $message, $sender->name);
                $this->seedNotification($recipient, $event, $i <= 10);

                if ($sender->is($student) && $i === 1) {
                    $this->seedNotification($otherCoach, $event);
                }
            }
        }
    }

    private function seedMeetings(Enrollment $enrollment, User $student, User $coach): void
    {
        for ($i = 1; $i <= 8; $i++) {
            $canceledBy = $i <= 4 ? $coach : $student;
            $meeting = Meeting::firstOrCreate(
                ['id' => $this->demoId($enrollment->id, 'meeting-'.$i)],
                Meeting::factory()->canceled()->forEnrollment($enrollment)->forStudent($student)->forCoach($coach)->raw([
                    'scheduled_at' => now()->subDays($i + 1)->setTime(10, 0),
                    'canceled_at' => now()->subDays($i + 1)->setTime(9, 0),
                    'canceled_by_user_id' => $canceledBy->id,
                    'topic' => '通知確認用の面談 '.$i,
                ]),
            );
            $this->seedNotification($coach, new NotificationEvent(NotificationType::MeetingReserved, $meeting, $student->name));
            $recipient = $canceledBy->is($coach) ? $student : $coach;
            $this->seedNotification($recipient, new NotificationEvent(NotificationType::MeetingCanceled, $meeting, $canceledBy->name));
        }
    }

    private function seedAnswers(Certification $certification, User $student, User $coach, int $count): void
    {
        $thread = QaThread::firstOrCreate(
            ['id' => $this->demoId($certification->id, 'thread')],
            QaThread::factory()->raw([
                'certification_id' => $certification->id, 'user_id' => $student->id,
                'title' => '通知確認用の質問', 'body' => '回答通知の確認に使う質問です。',
            ]),
        );

        for ($i = 1; $i <= $count; $i++) {
            $reply = QaReply::firstOrCreate(
                ['id' => $this->demoId($thread->id, 'reply-'.$i)],
                ['qa_thread_id' => $thread->id, 'user_id' => $coach->id, 'body' => '通知確認用の回答 '.$i],
            );
            $this->seedNotification($student, new NotificationEvent(NotificationType::QaReply, $reply, $coach->name));
        }
    }

    private function seedNotification(User $user, NotificationEvent $event, bool $read = false): void
    {
        $user->notifications()->firstOrCreate(
            ['type' => $event->type->value, 'source_id' => $event->source->id],
            $event->attributes() + ['id' => (string) Str::uuid(), 'read_at' => $read ? now() : null],
        );
    }

    private function demoId(string $parentId, string $sample): string
    {
        $time = substr((new Ulid($parentId))->toBinary(), 0, 6);
        $suffix = substr(hash('sha256', 'notification-demo:'.$parentId.':'.$sample, true), 0, 10);

        return Ulid::fromBinary($time.$suffix)->toBase32();
    }
}
