<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\NotificationResource;
use App\Models\User;
use App\Services\NotificationVisibility;
use App\UseCases\Notification\MarkAllAsReadAction;
use App\UseCases\Notification\MarkAsReadAction;
use App\UseCases\Notification\PopoverIndexAction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Validator;

final class NotificationController extends Controller
{
    public function __construct(private readonly NotificationVisibility $visibility) {}

    public function index(Request $request, PopoverIndexAction $action): AnonymousResourceCollection
    {
        $user = $request->user();
        $isAdmin = $user->role === UserRole::Admin;
        abort_unless($isAdmin || $this->visibility->canUseInbox($user), 403);

        $filters = Validator::make($request->query(), [
            'tab' => ['sometimes', 'required', 'string', 'in:all,unread'],
        ])->validate();

        if ($isAdmin) {
            return NotificationResource::collection(collect())->additional(['unread_count' => 0]);
        }

        $result = $action($user, $filters['tab'] ?? 'all');

        return NotificationResource::collection($result['notifications'])
            ->additional(['unread_count' => $result['unreadCount']]);
    }

    public function markAsRead(Request $request, DatabaseNotification $notification, MarkAsReadAction $action): JsonResponse
    {
        $user = $this->inboxUser($request);
        abort_unless($notification->notifiable_type === $user->getMorphClass() && $notification->notifiable_id === $user->id, 403);

        $target = $action($user, $notification);
        abort_if($target === null, 404);

        return response()->json(['redirect_url' => $target]);
    }

    public function markAllAsRead(Request $request, MarkAllAsReadAction $action): JsonResponse
    {
        $action($this->inboxUser($request));

        return response()->json(['ok' => true]);
    }

    private function inboxUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($this->visibility->canUseInbox($user), 403);

        return $user;
    }
}
