<?php

declare(strict_types=1);

namespace App\UseCases\QaThread;

use App\Models\QaThread;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class DestroyAction
{
    public function __invoke(QaThread $thread, User $actor): Response
    {
        return DB::transaction(function () use ($thread, $actor): Response {
            $current = QaThread::query()->lockForUpdate()->findOrFail($thread->id);
            $authorization = Gate::forUser($actor)->inspect('delete', [$current, true]);

            if ($authorization->allowed()) {
                $current->delete();
            }

            return $authorization;
        });
    }
}
