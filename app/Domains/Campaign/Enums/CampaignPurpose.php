<?php

namespace App\Domains\Campaign\Enums;

use App\Domains\Notification\Enums\NotificationType;

/**
 * What a campaign is for, which decides whose switch it obeys.
 *
 * - service:   about using YuGo ("finish signing up", "publish your first commute"). Follows the
 *              member's trip-notification switch — on unless she turned it off.
 * - marketing: offers and promotions. Follows the marketing switch — OFF until she turns it on.
 */
enum CampaignPurpose: string
{
    case Service = 'service';
    case Marketing = 'marketing';

    public function notificationType(): NotificationType
    {
        return match ($this) {
            self::Service => NotificationType::CampaignService,
            self::Marketing => NotificationType::CampaignMarketing,
        };
    }
}
