<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Inbox;

/** An image carried by a mail, inserted in its text or attached to it. */
final readonly class IncomingImage
{
    public function __construct(
        /** What a `cid:` source in the HTML part names it by. */
        public string $contentId,
        public string $name,
        public string $bytes,
    ) {
    }
}
