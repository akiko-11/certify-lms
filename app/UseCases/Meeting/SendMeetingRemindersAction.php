<?php

declare(strict_types=1);

namespace App\UseCases\Meeting;

use App\Enums\MeetingStatus;
use App\Enums\NotificationType;
use App\Models\Meeting;
use App\Services\NotificationDeliveryService;
use App\Services\NotificationEvent;
use App\Services\NotificationFailureLog;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;
use RuntimeException;

final class SendMeetingRemindersAction
{
    public function __construct(private readonly NotificationDeliveryService $delivery) {}

    public function __invoke(NotificationType $type): int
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
            ->chunkById(100, function (Collection $meetings) use ($type, &$count): void {
                foreach ($meetings as $meeting) {
                    $count++;
                    $certificationName = $meeting->enrollment?->certification?->name;
                    if ($certificationName === null) {
                        NotificationFailureLog::warning(
                            'Meeting reminder details are unavailable',
                            new RuntimeException('Missing meeting enrollment or certification'),
                            ['type' => $type->value, 'source_id' => $meeting->id, 'stage' => 'source'],
                        );

                        continue;
                    }

                    $this->delivery->deliverMeetingReminder(
                        new NotificationEvent($type, $meeting, certificationName: $certificationName),
                    );
                }
            });

        return $count;
    }
}
