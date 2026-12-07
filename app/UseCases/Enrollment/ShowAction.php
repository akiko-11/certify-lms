<?php

declare(strict_types=1);

namespace App\UseCases\Enrollment;

use App\Models\Enrollment;
use App\Models\EnrollmentGoal;
use App\Models\EnrollmentNote;

/**
 * Enrollment 詳細取得 Action。受講生 / コーチ / admin 共通(認可は Controller の Policy で済ませる前提)。
 *
 * 詳細ビューで必要な coaches / 修了証 / 最新の状態遷移ログを eager load する。
 * 個人目標とコーチメモは、それぞれ閲覧が許可された場合だけ取得する。
 */
final class ShowAction
{
    public function __invoke(Enrollment $enrollment, bool $withGoals = false, bool $withNotes = false): Enrollment
    {
        $enrollment->loadMissing([
            'certification.category',
            'certification.coaches',
            'certificate',
            'latestStatusLog.changedBy',
        ]);

        if ($withGoals) {
            $enrollment->load(['goals' => fn ($query) => $query->displayOrder()]);
            $enrollment->goals->each(fn (EnrollmentGoal $goal) => $goal->setRelation('enrollment', $enrollment));
        }

        if ($withNotes) {
            $enrollment->load(['notes' => fn ($query) => $query->displayOrder()->with('author')]);
            $enrollment->notes->each(fn (EnrollmentNote $note) => $note->setRelation('enrollment', $enrollment));
        }

        return $enrollment;
    }
}
