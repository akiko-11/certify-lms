<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\InvitationMailDeliveryStatus;
use Illuminate\Database\Eloquent\Model;

class InvitationMailDelivery extends Model
{
    public $incrementing = false;

    protected $primaryKey = 'invitation_id';

    protected $keyType = 'string';

    protected $fillable = ['invitation_id'];

    protected $casts = [
        'status' => InvitationMailDeliveryStatus::class,
        'enqueued_at' => 'datetime',
        'lease_expires_at' => 'datetime',
        'sent_at' => 'datetime',
    ];
}
