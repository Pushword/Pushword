<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Enum;

/** The tallies a campaign carries, by the field that holds each. */
enum CampaignCounter: string
{
    case Sent = 'sentCount';

    case Failed = 'failedCount';

    case Unsubscribed = 'unsubCount';

    case Bounced = 'bounceCount';

    case Clicked = 'clickCount';
}
