<?php

declare(strict_types=1);

namespace App\Enums;

enum InvitationMailDeliveryStatus: string
{
    case Pending = 'pending';
    case Preparing = 'preparing';
    case Sending = 'sending';
    case Sent = 'sent';
    case Skipped = 'skipped';
    case Failed = 'failed';
    case Unknown = 'unknown';
}
