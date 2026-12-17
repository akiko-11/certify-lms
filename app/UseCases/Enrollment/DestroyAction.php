<?php

declare(strict_types=1);

namespace App\UseCases\Enrollment;

use App\Cache\AdminDashboardCache;
use App\Enums\EnrollmentStatus;
use App\Exceptions\Enrollment\EnrollmentInvalidTransitionException;
use App\Models\Enrollment;
use App\Services\DefaultEnrollmentService;

/**
 * 受講生による受講解除(SoftDelete) Action。learning 状態の Enrollment のみ削除可。
 * passed / failed は履歴として残すため拒否する。
 *
 * 当該 Enrollment が受講生のデフォルト資格だった場合は、他の learning|passed 残存件数で自動振替 / NULL リセット。
 */
final class DestroyAction
{
    public function __construct(
        private readonly DefaultEnrollmentService $defaultEnrollmentService,
        private readonly AdminDashboardCache $dashboardCache,
    ) {}

    /**
     * @throws EnrollmentInvalidTransitionException
     */
    public function __invoke(Enrollment $enrollment): void
    {
        $enrollment->getConnection()->transaction(function () use ($enrollment): void {
            $current = $enrollment->newQuery()->lockForUpdate()->findOrFail($enrollment->getKey());

            if ($current->status !== EnrollmentStatus::Learning) {
                throw EnrollmentInvalidTransitionException::forDestroy();
            }

            $user = $current->user;
            $current->delete();
            $current->goals()->delete();

            $this->defaultEnrollmentService->resolveAfterStatusChange($user, $current);

            $this->dashboardCache->invalidateAfterCommit($current->getConnection());
        });
    }
}
