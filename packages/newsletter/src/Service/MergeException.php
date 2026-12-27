<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Service;

use InvalidArgumentException;
use Override;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Two rows {@see ContactMerger} will not join: in English for the API, translated for the admin. */
final class MergeException extends InvalidArgumentException implements TranslatableInterface
{
    /** @param string $reason a key of `newsletter.contact.merge.refused` */
    public function __construct(private readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    #[Override]
    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans('newsletter.contact.merge.refused.'.$this->reason, locale: $locale);
    }
}
