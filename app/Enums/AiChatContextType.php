<?php

declare(strict_types=1);

namespace App\Enums;

enum AiChatContextType: string
{
    case General = 'general';
    case Certification = 'certification';
    case Section = 'section';
}
