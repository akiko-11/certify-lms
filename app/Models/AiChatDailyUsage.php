<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiChatDailyUsage extends Model
{
    use HasFactory, HasUlids;

    protected $fillable = ['user_id', 'usage_date', 'send_count'];

    protected $attributes = ['send_count' => 0];

    protected $casts = ['usage_date' => 'immutable_date', 'send_count' => 'integer'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
