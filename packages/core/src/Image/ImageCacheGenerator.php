<?php

declare(strict_types=1);

namespace Pushword\Core\Image;

use Exception;
use Intervention\Image\Interfaces\ImageInterface;
use Pushword\Core\BackgroundTask\BackgroundTaskDispatcherInterface;
use Pushword\Core\Entity\Media;
use Pushword\Core\Service\MediaStorageAdapter;
use Spatie\ImageOptimizer\OptimizerChain;

final readonly class ImageCacheGenerator
{
    /**
     * Images per background command and per worker batch. The names travel as ONE element
     * of argv, and Linux limits a single argument to MAX_ARG_STRLEN (128 KiB), whatever
     * ARG_MAX allows overall: 11k stale medias over 2 workers put ~500 KiB in one argument
     * and posix_spawn() refused before the first image.
     */
    public const int MAX_NAMES_PER_COMMAND = 200;

    public function __construct(
        private ImageReader $imageReader,
        private ImageEncoder $imageEncoder,
        private ImageCacheManager $imageCacheManager,
        private BackgroundTaskDispatcherInterface $backgroundTaskDispatcher,
        private MediaStorageAdapter $mediaStorage,
        private OptimizerChain $optimizerChain = new OptimizerChain(),
    ) {
    }

    public function getImageReader(): ImageReader
    {
        return $this->imageReader;
    }

    /**
     * The variants are left unoptimized: see {@see runBackgroundOptimization()}.
     *
     * @return bool True if variants were generated; false when fresh or when on-demand mode only refreshes metadata
     */
    public function generateCache(Media $media, bool $force = false): bool
    {
        if ($this->imageCacheManager->isOnDemand()) {
            if ($this->decodeFitsInMemory($media)) {
                $this->readAndUpdateMetadata($media);
            }

            return false;
        }

        if (! $force && $this->imageCacheManager->hasCurrentVariants($media)) {
            return false;
        }

        $sourceDimensions = $this->imageCacheManager->getSourceDimensions($media);

        $filtersToProcess = [];
        $filtersToSymlink = [];

        foreach (array_keys($this->imageCacheManager->getFilterSets()) as $filterName) {
            if (! $force && $this->imageCacheManager->isFilterCacheFresh($media, $filterName)) {
                continue;
            }

            if ('default' !== $filterName
                && null !== $sourceDimensions
                && $this->imageCacheManager->shouldSkipFilter($filterName, $sourceDimensions[0], $sourceDimensions[1])) {
                $filtersToSymlink[] = $filterName;

                continue;
            }

            $filtersToProcess[] = $filterName;
        }

        if ([] === $filtersToProcess && [] === $filtersToSymlink) {
            return false;
        }

        // Sort filters: largest target width first, non-width filters at the end
        usort($filtersToProcess, function (string $a, string $b): int {
            if ('default' === $a) {
                return -1;
            }

            if ('default' === $b) {
                return 1;
            }

            $widthA = $this->imageCacheManager->getFilterTargetWidth($a) ?? 0;
            $widthB = $this->imageCacheManager->getFilterTargetWidth($b) ?? 0;

            return $widthB <=> $widthA;
        });

        $image = $this->readAndUpdateMetadata($media);
        $chainable = array_filter($filtersToProcess, $this->imageCacheManager->isChainableDownscale(...));
        $needsSource = \count($chainable) !== \count($filtersToProcess);
        $scaled = null;
        $lastFilter = array_key_last($filtersToProcess);

        foreach ($filtersToProcess as $index => $filterName) {
            if (isset($chainable[$index])) {
                // Keep the original available to independent crop and height filters.
                $scaled ??= $needsSource ? clone $image : $image;
                $this->generateFilteredCache($media, $filterName, $scaled, skipClone: true);

                continue;
            }

            // The final filter can consume its source. Earlier independent filters
            // leave it at full resolution for the filters that follow.
            $workImage = $index === $lastFilter ? $image : clone $image;
            $this->generateFilteredCache($media, $filterName, $workImage, skipClone: true);
            unset($workImage);
        }

        foreach ($filtersToSymlink as $filterName) {
            $this->imageCacheManager->symlinkFilterToDefault($media, $filterName);
        }

        return true;
    }

    /**
     * @param array<string, mixed>|string $filter
     */
    public function generateFilteredCache(
        Media|string $media,
        array|string $filter,
        ?ImageInterface $originalImage = null,
        bool $skipClone = false,
        ?string $format = null,
    ): ImageInterface {
        if (\is_array($filter)) {
            $filterName = array_keys($filter)[0];
            $filters = $filter;
        } else {
            $filters = $this->imageCacheManager->getFilterSets();
            $filterName = $filter;
        }

        $image = match (true) {
            ! $originalImage instanceof ImageInterface => $this->imageReader->read($media),
            $skipClone => $originalImage,
            default => 'default' === $filterName ? $originalImage : clone $originalImage,
        };

        foreach ($filters[$filterName]['filters'] as $filter => $parameters) { // @phpstan-ignore-line
            $parameters = \is_array($parameters) ? $parameters : [$parameters];
            \call_user_func_array([$image, $filter], $parameters); // @phpstan-ignore-line
        }

        $quality = (int) ($filters[$filterName]['quality'] ?? 90); // @phpstan-ignore-line
        /** @var string[] $formats */
        $formats = $filters[$filterName]['formats'] ?? ['original', 'webp']; // @phpstan-ignore-line
        if (null !== $format) {
            $formats = [$format];
        }

        $this->imageCacheManager->createFilterDir(\dirname($this->imageCacheManager->getFilterPath($media, $filterName)));

        if (\in_array('original', $formats, true)) {
            $outputPath = $this->imageCacheManager->getFilterPath($media, $filterName);
            $this->imageEncoder->encodeOriginal($image, $outputPath, $quality, $media);
            $this->imageCacheManager->publishFilter($media, $filterName);
        }

        if (\in_array('webp', $formats, true)) {
            $this->imageEncoder->encodeWebp(
                $image,
                $this->imageCacheManager->getFilterPath($media, $filterName, 'webp'),
                $quality,
            );
            $this->imageCacheManager->publishFilter($media, $filterName, 'webp');
        }

        return $image;
    }

    /**
     * Read upload metadata and, in eager mode, copy the original as a quick admin preview.
     * A rename may supply the previously persisted hash to reuse complete metadata
     * only when the file still contains those exact bytes.
     *
     * @param string|null $previousHash the previously persisted binary SHA-1
     *
     * @return ImageInterface|null null when metadata is reused, the current driver cannot read
     *                             the format, or decoding would not fit in memory
     */
    public function generateQuickPreview(Media $media, ?string $previousHash = null): ?ImageInterface
    {
        if (! $this->imageCacheManager->isOnDemand()) {
            $this->copyOriginalToFilter($media, 'md');
        }

        if (! $this->decodeFitsInMemory($media)) {
            return null;
        }

        try {
            if ($this->canReuseMetadata($media, $previousHash)) {
                return null;
            }

            return $this->readAndUpdateMetadata($media);
        } catch (Exception) {
            return null;
        }
    }

    private function canReuseMetadata(Media $media, ?string $previousHash): bool
    {
        if (null === $previousHash
            || null === $media->getWidth() || $media->getWidth() <= 0
            || null === $media->getHeight() || $media->getHeight() <= 0
            || null === $media->getRatio() || null === $media->getRatioLabel()
            || null === $media->getMainColor() || '' === $media->getMainColor()) {
            return false;
        }

        $currentHash = @sha1_file($this->mediaStorage->getLocalPath($media->getFileName()), true);

        return \is_string($currentHash) && hash_equals($previousHash, $currentHash);
    }

    /**
     * One process for all of them, which looks each name up: their rows have to be stored
     * by then. Past what an argument may hold, the full run takes over.
     */
    public function runBackgroundCacheGeneration(string ...$fileNames): void
    {
        if ([] === $fileNames) {
            return;
        }

        $names = \count($fileNames) > self::MAX_NAMES_PER_COMMAND ? [] : [implode(',', $fileNames)];
        $this->backgroundTaskDispatcher->dispatch(
            'image-cache-'.md5(implode('', $names)),
            ['php', 'bin/console', 'pw:image:cache', ...$names],
            'pw:image:cache',
        );
    }

    /**
     * One process for the whole batch, and none when no optimizer is installed: each image
     * used to start its own, a full boot per image to find nothing to run.
     */
    public function runBackgroundOptimization(string ...$fileNames): void
    {
        if ([] === $fileNames || [] === $this->optimizerChain->getOptimizers()) {
            return;
        }

        $names = implode(',', $fileNames);
        $this->backgroundTaskDispatcher->dispatch(
            'image-optimize-'.md5($names),
            ['php', 'bin/console', 'pw:image:optimize', $names],
            'pw:image:optimize',
        );
    }

    private function copyOriginalToFilter(Media $media, string $filterName): void
    {
        $sourcePath = $this->mediaStorage->getLocalPath($media->getFileName());
        $destPath = $this->imageCacheManager->getFilterPath($media, $filterName);

        $this->imageCacheManager->createFilterDir(\dirname($destPath));

        if (file_exists($sourcePath)) {
            copy($sourcePath, $destPath);
            $this->imageCacheManager->publishFilter($media, $filterName);
        }
    }

    private function readAndUpdateMetadata(Media $media): ImageInterface
    {
        $image = $this->imageReader->read($media);
        $this->updateMainColor($media, $image);
        $media->setDimensions([$image->width(), $image->height()]);

        return $image;
    }

    /**
     * No clone: `colorAt()` runs an analyzer, which reads the image without touching it.
     * The defensive copy it replaced cost a second full-size decode buffer — 192 MB for a
     * 48 Mpx master — for a single pixel, and that was the allocation that hit the limit.
     */
    private function updateMainColor(Media $media, ImageInterface $image): void
    {
        $media->setMainColor($image->colorAt(0, 0)->toHex(true));
    }

    /**
     * A gd decode allocates width × height × 4 bytes through PHP's allocator, so it counts
     * against memory_limit and overruns it as a *fatal* — uncatchable, killing the request
     * that asked for the preview. 512 MB and a 48 Mpx master were enough (production, 2026-08-16).
     * imagick and vips allocate outside the limit, so only gd needs the check.
     *
     * Dimensions and main color are filled by the background `pw:image:cache`, which
     * runs in CLI where the limit is usually lifted. Eager mode also has a preview
     * copy ready; on-demand mode leaves variant creation to the image request.
     */
    public function decodeFitsInMemory(Media $media): bool
    {
        if ('gd' !== $this->imageReader->getResolvedDriver()) {
            return true;
        }

        $size = @getimagesize($this->mediaStorage->getLocalPath($media->getFileName()));
        if (false === $size) {
            return true; // not something getimagesize reads: leave the verdict to read()
        }

        return self::decodeFitsIn($size[0], $size[1], self::memoryLimitInBytes(), memory_get_usage(true));
    }

    /**
     * A gd bitmap is width × height × 4 bytes, asked for in one allocation; 1.2× leaves the
     * decoder its headroom on top.
     *
     * @param int|null $limitBytes null when memory_limit is unlimited
     */
    public static function decodeFitsIn(int $width, int $height, ?int $limitBytes, int $usedBytes): bool
    {
        if (null === $limitBytes) {
            return true;
        }

        return $width * $height * 4 * 1.2 < $limitBytes - $usedBytes;
    }

    /** @return positive-int|null Bytes, null when unlimited. */
    public static function memoryLimitInBytes(): ?int
    {
        $raw = trim(ini_get('memory_limit'));

        if ('' === $raw || '-1' === $raw) {
            return null;
        }

        $bytes = (int) $raw;
        $bytes *= match (strtolower(substr($raw, -1))) {
            'g' => 1024 ** 3,
            'm' => 1024 ** 2,
            'k' => 1024,
            default => 1,
        };

        return $bytes > 0 ? $bytes : null;
    }
}
