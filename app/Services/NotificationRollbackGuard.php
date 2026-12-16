<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\NotificationDispatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class NotificationRollbackGuard
{
    public static function ensureDrained(): void
    {
        $sources = [
            'jobs' => fn ($query) => $query,
            'failed_jobs' => fn ($query) => $query->whereIn('queue', ['notifications', 'meeting-reminders', 'announcement-fanout', 'announcement-mail']),
            'notification_dispatches' => fn ($query) => $query->whereNull('enqueued_at'),
        ];
        if (Schema::hasTable('notification_dispatches') && NotificationDispatch::query()->incompleteChatExpansion()->exists()) {
            throw new RuntimeException('Notification rollback blocked by incomplete chat expansion in notification_dispatches.');
        }

        if (Schema::hasColumn('announcements', 'fanout_completed_at')) {
            $sources['announcements'] = fn ($query) => $query->whereNull('dispatched_at')->orWhereExists(
                fn ($requests) => $requests->selectRaw('1')->from('notification_dispatches')
                    ->where('type', 'admin_announcement')->whereColumn('source_id', 'announcements.id')
                    ->whereNull('announcements.fanout_completed_at')
            );
            if (! Schema::hasTable('notification_dispatches')) {
                $sources['announcements'] = fn ($query) => $query->whereNull('dispatched_at');
            }
        }
        if (Schema::hasColumn('notification_mail_claims', 'status')) {
            $sources['notification_mail_claims'] = fn ($query) => $query->whereIn('status', ['preparing', 'sending', 'retryable', 'unknown']);
        }

        foreach ($sources as $table => $unresolved) {
            if (Schema::hasTable($table) && $unresolved(DB::table($table))->exists()) {
                throw new RuntimeException("Notification rollback blocked by unresolved records in {$table}.");
            }
        }
    }
}
