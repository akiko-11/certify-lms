<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // InnoDB が暗黙に作った外部キー用索引を、複合索引追加時にも明示的に保持する。
        DB::statement(<<<'SQL'
            ALTER TABLE meetings
                ADD COLUMN active_slot_guard TINYINT
                    GENERATED ALWAYS AS (CASE WHEN status IN ('reserved', 'completed') THEN 1 ELSE NULL END) VIRTUAL,
                DROP INDEX meetings_coach_id_foreign,
                ADD INDEX meetings_coach_id_foreign (coach_id),
                ADD UNIQUE KEY meetings_active_slot_unique (coach_id, scheduled_at, active_slot_guard)
            SQL);
    }

    public function down(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE meetings
                DROP INDEX meetings_active_slot_unique,
                DROP COLUMN active_slot_guard
            SQL);
    }
};
