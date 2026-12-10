<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Notification\IndexRequest;
use App\UseCases\Notification\IndexAction;
use App\UseCases\Notification\MarkAllAsReadAction;
use App\UseCases\Notification\MarkAsReadAction;
use App\UseCases\Notification\ShowAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\View\View;

final class NotificationController extends Controller
{
    public function index(IndexRequest $request, IndexAction $action): View
    {
        $data = $action($request->user(), $request->tab(), (int) $request->validated('page', 1), $request->url());
        $request->attributes->set('visibleUnreadNotificationCount', $data['unreadCount']);

        return view('notifications.index', $data);
    }

    public function markAsRead(Request $request, DatabaseNotification $notification, MarkAsReadAction $action): RedirectResponse
    {
        $user = $request->user();
        abort_unless($notification->notifiable_type === $user->getMorphClass() && $notification->notifiable_id === $user->id, 403);
        $target = $action($user, $notification);

        return $target === null
            ? redirect()->route('notifications.index')->with('error', '対象の情報を確認できません。')
            : redirect()->to($target);
    }

    public function markAllAsRead(Request $request, MarkAllAsReadAction $action): RedirectResponse
    {
        $action($request->user());

        return redirect()->route('notifications.index')->with('success', 'すべての通知を既読にしました。');
    }

    public function show(Request $request, DatabaseNotification $notification, ShowAction $action): View
    {
        $user = $request->user();
        abort_unless($notification->notifiable_type === $user->getMorphClass() && $notification->notifiable_id === $user->id, 403);

        return view('notifications.show', [
            'notification' => $action($user, $notification, $request->isMethod('GET')),
        ]);
    }
}
