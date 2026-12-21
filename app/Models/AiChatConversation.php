<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AiChatContextType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiChatConversation extends Model
{
    use HasFactory, HasUlids;

    protected $fillable = [
        'user_id',
        'enrollment_id',
        'section_id',
        'context_type',
        'title',
        'title_manually_edited',
        'last_message_at',
        'pending_response_id',
        'processing_expires_at',
    ];

    protected $casts = [
        'context_type' => AiChatContextType::class,
        'title_manually_edited' => 'boolean',
        'last_message_at' => 'datetime',
        'processing_expires_at' => 'datetime',
    ];

    protected $attributes = [
        'context_type' => 'general',
        'title_manually_edited' => false,
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(AiChatMessage::class, 'conversation_id')->orderBy('position');
    }

    public function scopeLatestActivity(Builder $query): Builder
    {
        return $query->orderByRaw('COALESCE(last_message_at, created_at) DESC')->orderByDesc('id');
    }

    public function isProcessing(): bool
    {
        return $this->pending_response_id !== null;
    }
}
