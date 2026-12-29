<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Trigger;

use Override;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The name a trigger source goes by in the admin. A bundle names its own by
 * translating `newsletter.automation.source.<name>`; one it left untranslated is
 * shown as it is written.
 */
final readonly class TriggerSourceLabel implements TranslatableInterface
{
    public function __construct(private string $source)
    {
    }

    #[Override]
    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        $key = 'newsletter.automation.source.'.$this->source;
        $label = $translator->trans($key, [], 'messages', $locale);

        return $label === $key ? $this->source : $label;
    }
}
