<?php

declare(strict_types=1);

namespace Pushword\Core\Twig;

use Exception;
use Pushword\Core\Entity\Media;
use Pushword\Core\Entity\Page;
use Pushword\Core\Image\ExternalImageImporter;
use Pushword\Core\Image\ImageCacheManager;
use Pushword\Core\Repository\MediaRepository;
use Pushword\Core\Service\LinkProvider;
use Pushword\Core\Service\Markdown\BrokenImageComment;
use Pushword\Core\Service\PageOpenGraphImageGenerator;
use Pushword\Core\Site\SiteRegistry;

use function Safe\preg_match;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;
use Twig\Attribute\AsTwigFunction;
use Twig\Environment as Twig;

class MediaExtension implements ResetInterface
{
    /** @var array<int, Media> media captioned by the page being rendered */
    private array $captionedMedia = [];

    public function __construct(
        public Twig $twig,
        private readonly ExternalImageImporter $externalImageImporter,
        private readonly MediaRepository $mediaRepository,
        private readonly PageOpenGraphImageGenerator $pageOpenGraphImageGenerator,
        private readonly SiteRegistry $apps,
        private readonly ImageCacheManager $imageCacheManager,
        private readonly LinkProvider $linkProvider,
        #[Autowire(param: 'pw.public_media_dir')]
        private readonly string $publicMediaDir,
    ) {
    }

    /**
     * A caption describes an image in the page that wrote it. The entity outlives that
     * page in a batch of renders, and the next one would show it under that caption.
     */
    public function reset(): void
    {
        foreach ($this->captionedMedia as $media) {
            $media->setAlt('', true);
        }

        $this->captionedMedia = [];
    }

    /**
     * @param array<string, mixed>  $attr
     * @param array<string, string> $linkAttr
     * @param array<string, mixed>  $pictureAttr
     * @param string|null           $sizes       the `sizes` attribute, carried by whichever
     *                                           element holds the srcset — the modern <source>,
     *                                           or the <img> when there is none; defaults to
     *                                           100vw. A `sizes` spelled inside $attr is
     *                                           honoured too, for the callers written before
     *                                           this argument existed, but only this one
     *                                           reaches the <source> by design — see the note
     *                                           in component/image.html.twig
     */
    #[AsTwigFunction('image', isSafe: ['html'])]
    public function renderImage(
        Media|string $media,
        ?string $alt = null,
        ?string $class = null,
        ?string $mode = null,
        bool $lazy = true,
        array $attr = [],
        string|bool|null $link = null,
        array $linkAttr = [],
        bool $obfuscate = true,
        ?string $wrapper = null,
        ?string $wrapperClass = null,
        array $pictureAttr = [],
        ?string $sizes = null,
    ): string {
        $mediaObj = $this->transformStringToMedia($media, $alt ?? '');
        $resolvedAlt = null === $alt || '' === $alt ? $mediaObj->getAltLocalized($this->apps->getLocale()) : $alt;

        $html = $this->twig->render(
            $this->apps->get()->getView('/component/image.html.twig'),
            [
                'image' => $mediaObj,
                'image_alt' => $resolvedAlt,
                'image_class' => $class,
                'image_attr' => $attr ?: null,
                'picture_attr' => $pictureAttr ?: null,
                'lazy' => $lazy,
                'mode' => $mode,
                'sizes' => $sizes,
            ],
        );

        if (null !== $link && false !== $link) {
            $href =
              true === $link ? $this->imageCacheManager->getBrowserPath($mediaObj) : $link;
            // The link is cloaked by default, leaving the lightbox no href to
            // sniff a type from — hence data-type. data-dwl is the WebP variant
            // the front swaps in when the browser takes it.
            $resolvedLinkAttr =
              [] === $linkAttr
                ? [
                    'class' => 'glightbox',
                    'data-type' => 'image',
                    'data-dwl' => $this->imageCacheManager->getBrowserPath($mediaObj, 'default', 'webp'),
                ]
                : $linkAttr;
            $html = $this->linkProvider->renderLink(
                $html,
                $href,
                $resolvedLinkAttr,
                $obfuscate,
            );
        }

        if (null !== $wrapper || null !== $wrapperClass) {
            $tag = $wrapper ?? 'p';
            $classAttr =
              null !== $wrapperClass
                ? sprintf(' class="%s"', htmlspecialchars($wrapperClass))
                : '';
            $html = sprintf('<%s%s>%s</%s>', $tag, $classAttr, $html, $tag);
        }

        return $html;
    }

    /**
     * Preload all media into repository cache for batch operations like static generation.
     * Call this before processing multiple pages to avoid N+1 queries.
     */
    public function preloadMediaCache(): void
    {
        $this->mediaRepository->loadMedias();
    }

    #[AsTwigFunction('imageUrl')]
    public function getImageUrl(
        Media|string $media,
        string $filterName = 'default',
        ?string $extension = null,
    ): string {
        $mediaObj = $media instanceof Media ? $media : $this->transformStringToMedia($media);

        return $this->imageCacheManager->getBrowserPath($mediaObj, $filterName, $extension);
    }

    #[AsTwigFunction('isInstanceOfMedia')]
    public function isInstanceOfMedia(mixed $src): bool
    {
        if (! \is_object($src)) {
            return false;
        }

        return $src instanceof Media;
    }

    #[AsTwigFunction('open_graph_image_generated_path')]
    public function getOpenGraphImageGeneratedPath(Page $page): ?string
    {
        $this->pageOpenGraphImageGenerator->page = $page;

        if (! $this->pageOpenGraphImageGenerator->exists()) {
            return null;
        }

        return $this->pageOpenGraphImageGenerator->getPath(true);
    }

    public function mayBeAnInternalImage(string $media): bool
    {
        return str_starts_with($media, '/'.$this->publicMediaDir.'/default/')
          || str_starts_with($media, '/'.$this->publicMediaDir.'/')
          || ! str_contains($media, '/');
    }

    private function normalizeMediaPath(string $src): string
    {
        $src = urldecode($src);

        if (1 === preg_match('/^[0-9a-z-]+$/', $src)) {
            return $src.'.jpg';
        }

        $mediaDir = $this->publicMediaDir;
        if (str_starts_with($src, '/'.$mediaDir.'/default/')) {
            $src = substr($src, \strlen('/'.$mediaDir.'/default/'));
        } elseif (str_starts_with($src, '/'.$mediaDir.'/md/')) {
            $src = substr($src, \strlen('/'.$mediaDir.'/md/'));
        } elseif (
            2 === substr_count($src, '/')
            && str_starts_with($src, '/'.$mediaDir.'/')
        ) {
            $src = substr($src, \strlen('/'.$mediaDir.'/'));
        }

        return $src;
    }

    /**
     * Convert the source path (often /media/default/... or just ...) in a Media Object.
     * Handles inverted format: if $src looks like a caption and $name looks like a filename, swap them.
     * Also handles Media object passed as either argument.
     */
    #[AsTwigFunction('media_from_string')]
    public function transformStringToMedia(
        Media|string|int|null $src,
        Media|string $name = '',
    ): Media {
        if (null === $src || '' === $src) {
            throw new Exception('media_from_string() received an empty source. Check your template includes pass a valid `image`, `image_src` or `imageSrc` variable.');
        }

        // Handle Media object passed as either argument
        if ($src instanceof Media) {
            return $src;
        }

        if ($name instanceof Media) {
            return $name;
        }

        $src = (string) $src;

        // Handle inverted format: {'caption': 'image.jpg'} -> swap if $name looks like a filename
        if (
            '' !== $name
            && 1 === preg_match('/^[a-zA-Z0-9_-]+\.(jpg|jpeg|png|gif|webp)$/i', $name)
            && 0 === preg_match('/^[a-zA-Z0-9_-]+\.(jpg|jpeg|png|gif|webp)$/i', $src)
        ) {
            [$src, $name] = [$name, $src];
        }

        $src = $this->normalizeMediaPath($src);

        if ($this->mayBeAnInternalImage($src)) {
            $media =
              $this->findMediaByFileName($src) ??
              throw new Exception("Internal - Can't handle the value submitted `".$src.'`.');

            if ('' !== $name) {
                $media->setAlt($name, true);
                $this->captionedMedia[spl_object_id($media)] = $media;
            }

            return $media;
        }

        if (false !== $this->externalImageImporter->cacheExternalImage($src)) {
            return $this->externalImageImporter->importExternal($src, $name);
        }

        throw new Exception("Can't handle the value submitted (".$src.')');
    }

    /**
     * Like transformStringToMedia() but returns null instead of throwing when the
     * source resolves to no Media. Lets callers that render many images at once
     * (galleries, snippets) degrade a single broken one instead of taking down the
     * whole render — pair it with broken_image_comment() to leave a scan trace.
     */
    #[AsTwigFunction('media_from_string_or_null')]
    public function tryTransformStringToMedia(Media|string|int|null $src, Media|string $name = ''): ?Media
    {
        try {
            return $this->transformStringToMedia($src, $name);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Emit the invisible marker a broken image degrades to (see BrokenImageComment):
     * the page scanner reports it and it keeps hostile sources from breaking out of
     * the comment.
     */
    #[AsTwigFunction('broken_image_comment', isSafe: ['html'])]
    public function renderBrokenImageComment(int|string $src): string
    {
        return BrokenImageComment::for((string) $src);
    }

    /**
     * Find media by filename, handling modern format extensions (.webp).
     * When browser paths use optimized formats, the original file may have a different extension.
     */
    private function findMediaByFileName(string $fileName): ?Media
    {
        // First try exact match (uses repository cache if preloaded)
        $media = $this->mediaRepository->findOneByFileNameOrHistory($fileName);
        if ($media instanceof Media) {
            return $media;
        }

        // If extension is webp, try finding with common image extensions
        $extension = strtolower(pathinfo($fileName, \PATHINFO_EXTENSION));
        if ('webp' === $extension) {
            $baseName = pathinfo($fileName, \PATHINFO_FILENAME);
            foreach (['jpg', 'jpeg', 'png', 'gif', 'webp'] as $ext) {
                $media = $this->mediaRepository->findOneByFileNameOrHistory($baseName.'.'.$ext);
                if ($media instanceof Media) {
                    return $media;
                }
            }
        }

        return null;
    }

    /**
     * Body-image sources in $markdown that resolve to no internal Media — the
     * "broken image" case a `![](…)` degrades to at render time. Read-only: it
     * never hits the network, so external sources (whose reachability is a
     * separate concern) and non-image markdown are ignored. Mirrors the internal
     * branch of transformStringToMedia() so it flags exactly what would fail.
     *
     * @return string[] the offending sources, in order of appearance, deduplicated
     */
    public function findBrokenInternalImages(string $markdown): array
    {
        if (false === preg_match_all('/!\[[^\]]*\]\(\s*([^)\s]+)/', $markdown, $matches) || [] === $matches[1]) {
            return [];
        }

        $broken = [];
        foreach (array_unique($matches[1]) as $src) {
            $normalized = $this->normalizeMediaPath($src);
            if ($this->mayBeAnInternalImage($normalized) && ! $this->findMediaByFileName($normalized) instanceof Media) {
                $broken[] = $src;
            }
        }

        return $broken;
    }
}
