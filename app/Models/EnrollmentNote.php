<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\EnrollmentNoteFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EnrollmentNote extends Model
{
    /** @use HasFactory<EnrollmentNoteFactory> */
    use HasFactory, HasUlids;

    protected $fillable = ['body'];

    /** @return BelongsTo<Enrollment, $this> */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id')->withTrashed();
    }

    public function scopeDisplayOrder(Builder $query): Builder
    {
        return $query->orderByDesc('created_at')->orderByDesc('id');
    }

    public function resolveRouteBinding($value, $field = null): ?self
    {
        return $this->resolveRouteBindingQuery($this, $value, $field)
            ->whereHas('enrollment')
            ->first();
    }

    /** 呼び出し側のトランザクション内で、受講解除と同じ親 → 子の順にロックする。 */
    public function lockForMutation(): self
    {
        $enrollment = $this->enrollment()->lockForUpdate()->firstOrFail();
        $note = $enrollment->notes()->lockForUpdate()->findOrFail($this->getKey());
        $note->setRelation('enrollment', $enrollment);

        return $note;
    }
}
