<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingPack;

use App\Enums\PaymentStatus;
use App\Models\MeetingPack;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class PurchaseHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_counts_completed_and_detail_shows_latest_twenty_from_all_statuses(): void
    {
        $admin = User::factory()->admin()->create();
        $buyer = User::factory()->student()->create(['name' => '履歴に残す受講生']);
        $pack = MeetingPack::factory()->archived()->create(['name' => '現在のパック名']);
        $created = now()->subDay()->startOfSecond();
        $payments = collect();
        for ($index = 0; $index < 24; $index++) {
            $status = PaymentStatus::cases()[$index % 4];
            $payments->push(Payment::factory()->for($buyer)->for($pack)->create([
                'status' => $status,
                'pack_name' => '購入時のパック'.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
                'quantity' => 3,
                'amount' => 4321,
                'created_at' => $index === 23 ? $created->copy()->subDay() : $created,
                'paid_at' => $status === PaymentStatus::Completed ? Carbon::parse('2026-12-21 23:00:00', 'UTC') : null,
            ]));
        }
        $buyer->delete();

        $list = $this->actingAs($admin)->get(route('admin.meeting-packs.index'))->assertOk();
        $this->assertSame(6, $list->viewData('plans')->getCollection()->first()->completed_payments_count);
        $detail = $this->get(route('admin.meeting-packs.show', $pack))->assertOk()
            ->assertSee('履歴に残す受講生（退会済み）')
            ->assertSee('2026-12-22 08:00')
            ->assertSee('¥4,321')
            ->assertSee('返金済み')
            ->assertDontSee(route('admin.users.show', $buyer))
            ->assertDontSee('action="'.route('admin.meeting-packs.destroy', $pack).'"', false);
        $plan = $detail->viewData('plan');
        $this->assertSame(24, $plan->payments_count);
        $ordered = $payments->sortBy([['created_at', 'desc'], ['id', 'desc']]);
        $this->assertSame($ordered->take(20)->pluck('id')->values()->all(), $plan->payments->pluck('id')->all());
        $this->assertTrue($plan->payments->every(fn (Payment $payment): bool => $payment->relationLoaded('user')));
        $detail->assertDontSee($ordered->last()->pack_name);
    }

    public function test_purchase_history_blocks_direct_deletion_in_every_state(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        foreach (PaymentStatus::cases() as $status) {
            $pack = MeetingPack::factory()->draft()->create();
            Payment::factory()->for($pack)->create(['status' => $status]);
            $this->deleteJson(route('admin.meeting-packs.destroy', $pack))->assertConflict()
                ->assertJsonPath('message', '購入履歴がある面談パックは削除できません。');
            $this->assertModelExists($pack);
        }

        $emptyPack = MeetingPack::factory()->archived()->create();
        $this->delete(route('admin.meeting-packs.destroy', $emptyPack))->assertRedirect(route('admin.meeting-packs.index'));
        $this->assertModelMissing($emptyPack);
    }
}
