<?php

declare(strict_types=1);

namespace App\Console\Commands\Auth;

use App\Services\InvitationMailEnqueue;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class EnqueuePendingInvitationMailCommand extends Command
{
    protected $signature = 'invitations:enqueue-pending {--id= : Invitation ULID}';

    protected $description = 'Enqueue a committed invitation mail delivery that has not been queued';

    public function handle(InvitationMailEnqueue $enqueue): int
    {
        if (! Str::isUlid($id = (string) $this->option('id')) || ! $enqueue->enqueue($id)) {
            $this->error('Could not recover the invitation mail delivery.');

            return self::FAILURE;
        }

        $this->info('Invitation mail recovery checked.');

        return self::SUCCESS;
    }
}
