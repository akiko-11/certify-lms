<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $hasInvalidReferences = DB::table('meeting_quota_transactions as quota')
            ->leftJoin('payments as payment', 'payment.id', '=', 'quota.related_payment_id')
            ->whereNotNull('quota.related_payment_id')
            ->where(function ($query) {
                $query->whereNull('payment.id')
                    ->orWhere('quota.type', '<>', 'purchased')
                    ->orWhereColumn('quota.user_id', '<>', 'payment.user_id')
                    ->orWhereColumn('quota.amount', '<>', 'payment.quantity');
            })
            ->exists();

        $hasInvalidPurchases = DB::table('meeting_quota_transactions')
            ->where('type', 'purchased')
            ->where(fn ($query) => $query->whereNull('related_payment_id')->orWhere('amount', '<=', 0))
            ->exists();

        $hasDuplicates = DB::table('meeting_quota_transactions')
            ->select('related_payment_id')
            ->whereNotNull('related_payment_id')
            ->groupBy('related_payment_id')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($hasInvalidReferences || $hasInvalidPurchases || $hasDuplicates) {
            throw new RuntimeException('Existing meeting quota payment references require review before constraints can be added.');
        }

        // Apply the related constraints and index replacement in a single MySQL DDL statement.
        DB::statement(<<<'SQL'
            ALTER TABLE meeting_quota_transactions
                ADD UNIQUE INDEX meeting_quota_payment_unique (related_payment_id),
                ADD CONSTRAINT meeting_quota_payment_foreign FOREIGN KEY (related_payment_id)
                    REFERENCES payments (id) ON DELETE RESTRICT,
                DROP INDEX meeting_quota_transactions_related_payment_id_index
            SQL);
    }

    public function down(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE meeting_quota_transactions
                DROP FOREIGN KEY meeting_quota_payment_foreign,
                ADD INDEX meeting_quota_transactions_related_payment_id_index (related_payment_id),
                DROP INDEX meeting_quota_payment_unique
            SQL);
    }
};
