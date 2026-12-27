<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Enum;

enum RecipientState: string
{
    case Pending = 'pending';

    case Sent = 'sent';

    /** The contact left the audience between arming and sending. Not a failure. */
    case Skipped = 'skipped';

    /** The transport refused the mail. The reason is kept on the row. */
    case Failed = 'failed';

    case Bounced = 'bounced';

    /** @return array<string, self> the states by the name the admin gives them */
    public static function choices(self ...$states): array
    {
        $states = [] === $states ? self::cases() : $states;

        return array_combine(
            array_map(static fn (self $state): string => 'newsletter.recipient.state.'.$state->value, $states),
            $states,
        );
    }
}
