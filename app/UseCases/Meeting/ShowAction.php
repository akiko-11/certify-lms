<?php

declare(strict_types=1);

namespace App\UseCases\Meeting;

use App\Models\Meeting;
use App\Models\User;
use App\Services\NotificationReadService;
use Closure;
use Illuminate\Http\Response;

final class ShowAction
{
    public function __construct(
        private readonly NotificationReadService $notificationRead,
    ) {}

    /**
     * @param Closure(Meeting, bool): Response $render
     */
    public function __invoke(
        User $user,
        Meeting $meeting,
        Closure $render,
    ): Response {
        [$meeting, $notificationIds] = $this->notificationRead
            ->meetingSnapshot($user, $meeting);

        $meeting->loadMissing([
            'enrollment.certification',
            'coach' => fn ($relation) => $relation->withTrashed(),
            'student' => fn ($relation) => $relation->withTrashed(),
            'canceledBy',
            'meetingMemo',
        ]);

        $response = $render($meeting, false);

        return $this->notificationRead->readMeetingAfterRender(
            $user,
            $notificationIds,
            fn (): Response => $render($meeting, true),
        ) ?? $response;
    }
}
