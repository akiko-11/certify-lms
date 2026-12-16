<?php

declare(strict_types=1);

namespace App\UseCases\Meeting;

use App\Enums\MeetingStatus;
use App\Enums\NotificationType;
use App\Models\Meeting;
use App\Services\NotificationDispatchService;
use App\Services\NotificationFailureLog;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class SendMeetingRemindersAction
{
    public function __construct(private readonly NotificationDispatchService $delivery) {}

    public function __invoke(NotificationType $type, int &$failures = 0): int
    {
        $now = now('Asia/Tokyo')->startOfSecond()->toImmutable();
        [$from, $endOperator, $until] = match ($type) {
            NotificationType::MeetingReminderEve => [$now->addDay()->startOfDay(), '<', $now->addDays(2)->startOfDay()],
            NotificationType::MeetingReminderOneHourBefore => [$now->addMinutes(55), '<=', $now->addMinutes(65)],
            default => throw new InvalidArgumentException('A meeting reminder type is required.'),
        };
        $count = 0;

        Meeting::query()
            ->with(['enrollment:id,certification_id', 'enrollment.certification:id,name'])
            ->where('status', MeetingStatus::Reserved->value)
            ->where('scheduled_at', '>=', $from)
            ->where('scheduled_at', $endOperator, $until)
            ->chunkById(100, function (Collection $meetings) use ($type, &$count, &$failures): void {
                foreach ($meetings as $meeting) {
                    $count++;
                    $certificationName = $meeting->enrollment?->certification?->name;
                    if ($certificationName === null) {
                        $failures++;
                        NotificationFailureLog::warning(
                            'Meeting reminder details are unavailable',
                            new RuntimeException('Missing meeting enrollment or certification'),
                            ['type' => $type->value, 'source_id' => $meeting->id, 'stage' => 'source'],
                        );

                        continue;
                    }

                    try {
                        DB::transaction(function () use ($meeting, $type, $certificationName): void {
                            foreach (array_unique([$meeting->student_id, $meeting->coach_id]) as $recipientId) {
                                $this->delivery->afterCommit($type, $meeting->id, $recipientId, [
                                    'scheduled_at' => $meeting->scheduled_at->toDateTimeString(),
                                    'enrollment_id' => $meeting->enrollment_id,
                                    'certification_name' => $certificationName,
                                ]);
                            }
                        });
                    } catch (Throwable $failure) {
                        $failures++;
                        NotificationFailureLog::warning('Meeting reminder could not be registered', $failure, [
                            'type' => $type->value, 'source_id' => $meeting->id, 'stage' => 'dispatch',
                        ]);
                    }
                }
            });

        return $count;
    }
}
