<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Validator;

use Attribute;
use Override;
use Symfony\Component\Validator\Constraint;

/**
 * An automation's `triggerWhen` is written in its source's vocabulary, and which
 * vocabulary that is only the registry knows — so this cannot be an
 * `#[Assert\Callback]` on the entity like the two contact-side rules next to it.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class ValidTriggerWhen extends Constraint
{
    public string $unknownSource = 'newsletter.automation.source.unknown';

    #[Override]
    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
