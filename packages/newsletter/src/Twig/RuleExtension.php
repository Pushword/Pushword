<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Twig;

use Pushword\Newsletter\Criteria\RuleReader;
use Twig\Attribute\AsTwigFunction;

final readonly class RuleExtension
{
    public function __construct(
        private RuleReader $rules,
    ) {
    }

    /** @param array<mixed> $rule */
    #[AsTwigFunction('newsletter_rule')]
    public function rule(string $side, array $rule, string $source = ''): ?string
    {
        return $this->rules->read($side, $rule, $source);
    }
}
