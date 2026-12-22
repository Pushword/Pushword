<?php

declare(strict_types=1);

namespace Pushword\Version\Change;

final readonly class ChangeActor
{
    public function __construct(
        public string $label,
        public ?int $apiTokenId = null,
    ) {
    }
}
