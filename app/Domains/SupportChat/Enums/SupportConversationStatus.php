<?php

namespace App\Domains\SupportChat\Enums;

enum SupportConversationStatus: string
{
    case Open = 'open';
    case Closed = 'closed';
}
