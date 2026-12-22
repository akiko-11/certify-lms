<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\MeetingPack;
use App\Models\User;
use App\Services\MeetingPackSale;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class MeetingQuotaPurchaseSeeder extends Seeder
{
    /** @param list<string> $seededUserIds */
    public function run(array $seededUserIds = []): void
    {
        $packs = app(MeetingPackSale::class)->available()->limit(4)->get();
        if ($packs->isEmpty()) {
            return;
        }

        $students = User::query()->where('role', UserRole::Student)->where('status', UserStatus::InProgress);
        $fixed = (clone $students)->where('email', 'student@certify-lms.test')->first();
        $demo = $students->whereKey($seededUserIds)
            ->whereNotIn('email', ['student@certify-lms.test', 'student-noquota@certify-lms.test'])
            ->orderBy('id')->first();

        foreach (array_filter([$fixed, $demo]) as $student) {
            DB::transaction(function () use ($student, $packs): void {
                User::query()->lockForUpdate()->findOrFail($student->id);
                foreach (PaymentStatus::cases() as $index => $status) {
                    $pack = $packs[$index % $packs->count()];
                    $this->seedPurchase($student, $pack, $status, $index);
                }
            });
        }
    }

    private function seedPurchase(User $student, MeetingPack $pack, PaymentStatus $status, int $index): void
    {
        $operationId = '01H'.str_pad((string) $index, 23, '0', STR_PAD_LEFT);
        $payment = $student->payments()->firstOrCreate(['operation_id' => $operationId], [
            'meeting_pack_id' => $pack->id,
            'pack_name' => $pack->name,
            'quantity' => $pack->meeting_count,
            'amount' => $pack->price,
            'currency' => 'jpy',
            'status' => $status,
            'paid_at' => in_array($status, [PaymentStatus::Completed, PaymentStatus::Refunded], true) ? now()->subDay() : null,
        ]);

        // 返金済みは管理画面の表示用サンプル。初期状態から付与台帳がない記録とする。
        if ($payment->status === PaymentStatus::Completed) {
            $payment->quotaTransaction()->firstOrCreate([], [
                'user_id' => $student->id,
                'type' => MeetingQuotaTransactionType::Purchased,
                'amount' => $payment->quantity,
                'occurred_at' => now(),
                'note' => '追加面談購入のデモデータ',
            ]);
        }
    }
}
