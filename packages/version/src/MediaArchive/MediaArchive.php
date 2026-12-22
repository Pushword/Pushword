<?php

declare(strict_types=1);

namespace Pushword\Version\MediaArchive;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Keeps the previous bytes of a local media file its owner replaces or deletes. The file
 * is moved aside, never copied: archiving costs no read and no extra disk write.
 */
final class MediaArchive implements ResetInterface
{
    /** Journal key holding the archive reference, next to the entity's own fields. */
    public const string CHANGE = '@file';

    /** @var array<string, string> file name => reference */
    private array $archived = [];

    public function __construct(
        #[Autowire(param: 'pw.media_dir')]
        private readonly string $mediaDir,
        #[Autowire(param: 'pw.pushword_version.media_archive_dir')]
        private readonly string $archiveDir,
        #[Autowire(param: 'pw.pushword_version.media_retention_days')]
        private readonly int $retentionDays,
        private readonly Filesystem $filesystem = new Filesystem(),
    ) {
    }

    /** Null when the file is not a local one, or archiving is turned off. */
    public function keep(string $fileName): ?string
    {
        $source = $this->mediaDir.'/'.$fileName;
        if ($this->retentionDays < 1 || ! is_file($source) || is_link($source)) {
            return null;
        }

        $reference = date('Ymd').'/'.bin2hex(random_bytes(6)).'-'.basename($fileName);
        $this->filesystem->mkdir(\dirname($this->path($reference)));
        $this->filesystem->rename($source, $this->path($reference));

        return $this->archived[$fileName] = $reference;
    }

    /** Undo {@see self::keep()} when the write that was to follow failed. */
    public function putBack(string $fileName, string $reference): void
    {
        $this->filesystem->rename($this->path($reference), $this->mediaDir.'/'.$fileName, true);
        unset($this->archived[$fileName]);
    }

    public function lastArchived(string $fileName): ?string
    {
        return $this->archived[$fileName] ?? null;
    }

    public function has(string $reference): bool
    {
        return 1 === preg_match('~^\d{8}/[^/]+$~', $reference) && is_file($this->path($reference));
    }

    public function path(string $reference): string
    {
        return $this->archiveDir.'/'.$reference;
    }

    /** @return int number of days removed */
    public function prune(): int
    {
        if (! is_dir($this->archiveDir)) {
            return 0;
        }

        $oldest = new DateTimeImmutable('-'.$this->retentionDays.' days')->format('Ymd');
        $expired = [];
        foreach (Finder::create()->directories()->in($this->archiveDir)->depth(0)->name('/^\d{8}$/') as $day) {
            if ($day->getFilename() < $oldest) {
                $expired[] = $day->getPathname();
            }
        }

        $this->filesystem->remove($expired);

        return \count($expired);
    }

    public function reset(): void
    {
        $this->archived = [];
    }
}
