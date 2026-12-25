<?php

declare(strict_types=1);

namespace Pushword\Core\Service;

use Imagine\Draw\DrawerInterface;
use Imagine\Gd\Font;
use Imagine\Image\Box;
use Imagine\Image\ImageInterface;
use Imagine\Image\ImagineInterface;
use Imagine\Image\Palette\Color\ColorInterface;
use Imagine\Image\Palette\RGB;
use Imagine\Image\Point;
use Imagine\Imagick\Imagine;
use League\Flysystem\FilesystemException;
use LogicException;
use Psr\Log\LoggerInterface;
use Pushword\Core\Entity\Media;
use Pushword\Core\Entity\Page;
use Pushword\Core\Site\SiteRegistry;

use function Safe\preg_replace;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;
use Twig\Environment as Twig;

/**
 * Credit JoliCode
 * https://jolicode.com/blog/create-your-own-shiny-open-graph-images-with-imagine-php.
 */
class PageOpenGraphImageGenerator implements ResetInterface
{
    private ?RGB $rgb = null;

    public ?ImagineInterface $imagine = null;

    public ?Page $page = null;

    public function __construct(
        private readonly SiteRegistry $apps,
        private readonly Twig $twig,
        private readonly Filesystem $filesystem,
        private readonly string $publicMediaDir,
        private readonly string $mediaCacheDir,
        private readonly int $imageHeight = 600,
        private readonly int $imageWidth = 1200,
        private readonly int $marginSize = 60,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?MediaCacheStorageAdapter $mediaCacheStorage = null,
    ) {
    }

    public function setPage(Page $page): static
    {
        $this->page = $page;

        return $this;
    }

    public function getPage(): Page
    {
        // Resolve the current page lazily rather than snapshotting it at construct
        // time, so a long-lived worker instance always reflects the active request.
        return $this->page
            ?? $this->apps->getCurrentPage()
            ?? throw new LogicException('Page must be set before generating OG image');
    }

    /**
     * Worker-mode safety (kernel.reset): clear the per-request page so an
     * explicit setPage() from one request never leaks into the next. The default
     * is resolved fresh in getPage(), so it stays correct each request.
     */
    public function reset(): void
    {
        $this->page = null;
    }

    public function getPath(bool $browserPath = false): string
    {
        $key = $this->getKey();

        if ($browserPath) {
            return $this->mediaCacheStorage?->getPublicUrl($key) ?? '/'.$this->publicMediaDir.'/'.$key;
        }

        return $this->mediaCacheDir.'/'.$key;
    }

    public function exists(): bool
    {
        if ($this->mediaCacheStorage instanceof MediaCacheStorageAdapter) {
            try {
                return $this->mediaCacheStorage->fileExists($this->getKey());
            } catch (FilesystemException) {
                return false;
            }
        }

        return file_exists($this->getPath());
    }

    public function generatePreviewImage(): void
    {
        if ($this->getPage()->getMainImage() instanceof Media) {
            return;
        }

        if (! (bool) $this->apps->get()->get('generated_og_image')) {
            return;
        }

        try {
            $image = $this->getImagine()->create(
                new Box($this->imageWidth, $this->imageHeight),
            );

            $drawer = $image->draw();
            $this->drawTitle($drawer);
            $this->drawAuthorName($drawer);
            $this->drawLogo($image);
            $this->drawFooter($drawer);

            $this->filesystem->mkdir($this->mediaCacheDir.'/og/');

            $image->save($this->getPath());
            $this->mediaCacheStorage?->publish($this->getKey(), $this->getPath());
        } catch (Throwable $throwable) {
            $this->logger?->error('OG image generation failed for page "{slug}": {message}', [
                'slug' => $this->getPage()->slug,
                'message' => $throwable->getMessage(),
            ]);
        }
    }

    private function getKey(): string
    {
        return 'og/'.str_replace('/', '_', $this->getPage()->slug).'-'
            .substr(sha1($this->getPage()->slug.$this->apps->get()->hosts[0]), 0, 6).'.png';
    }

    private function drawTitle(DrawerInterface $drawer): void
    {
        $drawer->text(
            $this->getTitleText(),
            $this->getFont('regular', 40),
            new Point($this->marginSize, 150),
            0,
            $this->imageWidth - $this->marginSize * 2
        );
    }

    /**
     * An H1 may hold inline HTML and entities, which the drawer would print literally.
     */
    private function getTitleText(): string
    {
        $text = strip_tags(preg_replace('/<br\b[^>]*>/i', ' ', $this->getPage()->h1));
        $text = html_entity_decode($text, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/[ \t\r\n]+/', ' ', $text));

        if ('' === $text) {
            return '...';
        }

        // Cut on characters, not bytes: half a multibyte character garbles the rendered text.
        return mb_strlen($text) > 90 ? rtrim(mb_substr($text, 0, 87)).'…' : $text;
    }

    private function drawAuthorName(DrawerInterface $drawer): void
    {
        $author = $this->apps->get()->hosts[0];
        // $this->page->getCustomProperty('Author') ?? ' ';

        $drawer->text(
            $author,
            $this->getFont('light', 30),
            new Point($this->marginSize, 100),
        );
    }

    private function drawFooter(DrawerInterface $drawer): void
    {
        $leftTop = new Point(0, $this->imageHeight - 10);
        $rightBottom = new Point($this->imageWidth, $this->imageHeight);

        $drawer->rectangle(
            $leftTop,
            $rightBottom,
            $this->getRgb()->color($this->apps->get()->getStr('css_var:color_primary', '#EF8206')), // replace per primary
            true,
        );
    }

    private function drawLogo(ImageInterface $image): void
    {
        $logo = $this->apps->get()->getView('/page/OpenGrapImageGenerator/logo.png');
        $logo = $this->getImagine()->open($this->twig->getLoader()->getSourceContext($logo)->getPath());

        $logoSize = $logo->getSize();
        $bottomRight = new Point(
            $this->imageWidth - $logoSize->getWidth() - $this->marginSize,
            $this->imageHeight - $logoSize->getHeight() - $this->marginSize
        );
        $image->paste($logo, $bottomRight);
    }

    private function getFont(string $fontType = 'bold', int $size = 37, ?ColorInterface $color = null): Font
    {
        $font = $this->apps->get()->getView('@Pushword/page/OpenGrapImageGenerator/'.$fontType.'.ttf');

        return new Font(
            $this->twig->getLoader()->getSourceContext($font)->getPath(),
            $size,
            $color ?? $this->getRgb()->color('#0f172a')
        );
    }

    private function getImagine(): ImagineInterface
    {
        return $this->imagine ??= new Imagine();
    }

    private function getRgb(): RGB
    {
        return $this->rgb ??= new RGB();
    }
}
