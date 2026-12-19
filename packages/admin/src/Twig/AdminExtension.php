<?php

declare(strict_types=1);

namespace Pushword\Admin\Twig;

use Pushword\Core\Entity\Page;
use Pushword\Core\Repository\MediaRepository;
use Pushword\Core\Repository\PageRepository;
use Pushword\Core\Twig\MediaExtension;

use function Safe\json_encode;

use Symfony\Contracts\Service\ResetInterface;
use Twig\Attribute\AsTwigFunction;

class AdminExtension implements ResetInterface
{
    /** @var array<string, string> */
    private array $cache = [];

    public function __construct(
        private readonly PageRepository $pageRepository,
        private readonly MediaExtension $mediaExtension,
        private readonly MediaRepository $mediaRepository,
    ) {
    }

    /**
     * Worker-mode safety (kernel.reset): drop the per-host tag cache so a tag
     * added/removed in one request is not served stale to the next request
     * handled by the same long-lived worker process.
     */
    public function reset(): void
    {
        $this->cache = [];
    }

    #[AsTwigFunction('pw_all_tags_json')]
    public function getAllTagsJson(?string $host = null): string
    {
        $key = $host ?? '';

        return $this->cache[$key] ??= json_encode($this->pageRepository->getAllTags($host));
    }

    /** @return string[] */
    #[AsTwigFunction('pw_media_tag_suggestions')]
    public function getMediaTagSuggestions(): array
    {
        return $this->mediaRepository->getAllTags();
    }

    /**
     * Body-image sources of $page that resolve to no media, so the edit screen
     * can warn the author. These degrade to an invisible marker at render (no
     * image shown) instead of 500-ing the page.
     *
     * @return string[]
     */
    #[AsTwigFunction('pw_broken_images')]
    public function getBrokenImages(Page $page): array
    {
        return $this->mediaExtension->findBrokenInternalImages($page->mainContent);
    }
}
