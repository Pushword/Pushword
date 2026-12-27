<?php

declare(strict_types=1);

namespace Pushword\Repurpose\Service;

use Pushword\Repurpose\Model\Carousel;
use Pushword\Repurpose\Model\Creator;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Flags a `creator` key no resolver knows: the byline silently falls back to the
 * brand — the same "valid but wrong" trap as a missing font. A warning, never a
 * violation, because the fallback still renders a correct (if unintended) byline.
 *
 * Host-bound (creators are per-site config), so it runs where the host is known:
 * upsert and the studio preview — not the host-less validate endpoint or CLI.
 */
final readonly class CreatorAdvisor
{
    public function __construct(
        private CreatorResolverInterface $resolver,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @return list<array{path: string, message: string}>
     */
    public function warnings(Carousel $carousel, string $host): array
    {
        if (! \is_string($carousel->creator) || 'none' === $carousel->creatorOnSlides) {
            return [];
        }

        $known = $this->resolver->available($host);
        if (isset($known[$carousel->creator])) {
            return [];
        }

        $fallback = $this->resolver->resolve($carousel, $host);

        return [[
            'path' => 'creator',
            'message' => $this->trans('message', [
                '%creator%' => $carousel->creator,
                '%byline%' => $fallback instanceof Creator ? $this->trans('brand', ['%name%' => $fallback->name]) : $this->trans('nobody'),
                '%known%' => [] === $known ? $this->trans('noneKnown') : implode(', ', array_keys($known)),
            ]),
        ]];
    }

    /** @param array<string, string> $parameters */
    private function trans(string $key, array $parameters = []): string
    {
        return $this->translator->trans('repurpose.creator.unknown.'.$key, $parameters, 'validators');
    }
}
