<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Enum;

enum SmsState: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Failed = 'failed';
    case Skipped = 'skipped';

    public static function fromGateway(string $state): self
    {
        return match ($state) {
            'Sent' => self::Sent,
            'Delivered' => self::Delivered,
            'Failed' => self::Failed,
            'Cancelled' => self::Skipped,
            default => self::Accepted,
        };
    }
}
