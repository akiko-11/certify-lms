<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\MeetingPackStatus;
use App\Models\MeetingPack;
use Illuminate\Database\Eloquent\Builder;

final class MeetingPackSale
{
    private const MAX_PRICE = 1000000;

    private const MIN_QUANTITY = 1;

    private const MAX_QUANTITY = 100;

    public function available(): Builder
    {
        return MeetingPack::query()->published()
            ->whereBetween('price', [config('stripe.minimum_charge_jpy'), self::MAX_PRICE])
            ->whereBetween('meeting_count', [self::MIN_QUANTITY, self::MAX_QUANTITY])
            ->ordered();
    }

    public function canSell(MeetingPack $pack): bool
    {
        return $pack->status === MeetingPackStatus::Published
            && $pack->price >= config('stripe.minimum_charge_jpy')
            && $pack->price <= self::MAX_PRICE
            && $pack->meeting_count >= self::MIN_QUANTITY
            && $pack->meeting_count <= self::MAX_QUANTITY;
    }
}
