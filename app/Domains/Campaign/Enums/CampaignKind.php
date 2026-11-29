<?php

namespace App\Domains\Campaign\Enums;

enum CampaignKind: string
{
    /** Once, at `scheduled_for` (or as soon as saved). */
    case Once = 'once';

    /** On the chosen weekdays at `send_time`, Cairo time, until paused. */
    case Recurring = 'recurring';

    /** To each member who comes to match the trigger, once per member, until paused. */
    case Trigger = 'trigger';
}
