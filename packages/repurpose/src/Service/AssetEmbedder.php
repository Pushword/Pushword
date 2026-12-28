<?php

declare(strict_types=1);

namespace Pushword\Repurpose\Service;

use Intervention\Image\Colors\Profile;
use Intervention\Image\Exceptions\ModifierException;
use Intervention\Image\Format;
use Pushword\Core\Image\ImageCacheGenerator;
use Pushword\Core\Image\ImageReader;
use RuntimeException;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Throwable;

/**
 * Turns fonts and images into `data:` URIs so a slide SVG is one portable file:
 * it renders in any browser, rasterises to canvas untainted (no CORS), and never
 * falls back to a missing font. An SVG loaded as `<img>` for canvas export is a
 * closed context that cannot fetch external resources, so embedding is mandatory,
 * not an optimisation.
 *
 * Every export comes from these SVGs, so this is where a picture loses its metadata.
 */
final readonly class AssetEmbedder
{
    private const string SRGB_PROFILE = __DIR__.'/../Resources/color/srgb.icc';

    private const int REDRAW_QUALITY = 90;

    private const int REDRAW_LIFETIME = 30 * 86400;

    public function __construct(
        private MetadataStripper $stripper,
        private ImageReader $imageReader,
        private CacheInterface $cache,
    ) {
    }

    /**
     * A base64 `data:` URI for a TTF font file.
     */
    public function fontDataUri(string $ttfPath): string
    {
        return 'data:font/ttf;base64,'.base64_encode((string) @file_get_contents($ttfPath));
    }

    /**
     * A `@font-face` rule embedding the file under the given CSS family name.
     */
    public function fontFace(string $family, string $ttfPath): string
    {
        return \sprintf(
            "@font-face{font-family:'%s';src:url('%s') format('truetype');}",
            addslashes($family),
            $this->fontDataUri($ttfPath),
        );
    }

    /**
     * A base64 `data:` URI for an image file, holding the picture and nothing else.
     * Returns null when the file is missing or its metadata cannot be removed, so the
     * renderer can degrade to a placeholder rather than emit a broken slide or leak them.
     */
    public function imageDataUri(string $imagePath): ?string
    {
        if (! is_file($imagePath)) {
            return null;
        }

        $bytes = @file_get_contents($imagePath);
        if (false === $bytes || '' === $bytes) {
            return null;
        }

        $picture = $this->stripper->strip($bytes) ?? $this->redraw($imagePath, $bytes);

        return null === $picture ? null : 'data:'.$this->mime($picture).';base64,'.base64_encode($picture);
    }

    /**
     * The picture upright, in sRGB and as WebP, for a file whose metadata change how it
     * looks: a wide-gamut phone photo would turn dull without its profile. Cached, since
     * the studio renders the deck again on every edit and this decodes and encodes.
     */
    private function redraw(string $imagePath, string $bytes): ?string
    {
        try {
            return $this->cache->get('repurpose_picture_'.hash('xxh128', $bytes), function (ItemInterface $item) use ($imagePath): string {
                $item->expiresAfter(self::REDRAW_LIFETIME);

                return $this->stripper->strip($this->encodeInSrgb($imagePath))
                    ?? throw new RuntimeException('The redrawn picture still depends on its metadata.');
            });
        } catch (Throwable) {
            return null;
        }
    }

    private function encodeInSrgb(string $imagePath): string
    {
        $isGd = 'gd' === $this->imageReader->getResolvedDriver();
        $size = $isGd ? @getimagesize($imagePath) : false;
        if (false !== $size && ! ImageCacheGenerator::decodeFitsIn($size[0], $size[1], ImageCacheGenerator::memoryLimitInBytes(), memory_get_usage(true))) {
            throw new RuntimeException('Decoding the picture would exhaust the memory limit.');
        }

        $image = $this->imageReader->read($imagePath);
        // gd neither reads nor writes profiles.
        if (! $isGd) {
            try {
                $image->setProfile(Profile::fromPath(self::SRGB_PROFILE));
            } catch (ModifierException) {
                // Imagick refuses to convert from a damaged profile, or from one made for
                // other pixels. Viewers ignore such a profile, so the colours stay as they are.
                $image->removeProfile();
            }
        }

        return $image->encodeUsingFormat(Format::WEBP, quality: self::REDRAW_QUALITY)->toString();
    }

    private function mime(string $picture): string
    {
        return match (true) {
            str_starts_with($picture, "\xFF\xD8") => 'image/jpeg',
            str_starts_with($picture, "\x89PNG") => 'image/png',
            default => 'image/webp',
        };
    }
}
