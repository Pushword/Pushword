<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Event;

use Pushword\Newsletter\Entity\Audience;

/** Sites can supply fictitious trigger values for previews and tests without running a trigger. */
final class PreviewAutomation
{
    /** @var array<string, string> */
    public array $placeholders = [];

    public function __construct(
        public readonly string $source,
        public readonly Audience $audience,
    ) {
    }
}
