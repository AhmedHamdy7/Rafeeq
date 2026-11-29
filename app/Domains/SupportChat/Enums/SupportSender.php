<?php

namespace App\Domains\SupportChat\Enums;

/** Who wrote a support message. `system` is the out-of-hours auto-reply. */
enum SupportSender: string
{
    case Member = 'member';
    case Staff = 'staff';
    case System = 'system';
}
