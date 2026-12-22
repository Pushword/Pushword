<?php

declare(strict_types=1);

namespace Pushword\Version\MediaArchive;

use League\Flysystem\DirectoryListing;
use League\Flysystem\FilesystemOperator;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Throwable;

/** Every writer of the media directory goes through this storage: uploads, API, rotation, removal. */
#[AsDecorator('pushword.mediaStorage')]
final readonly class ArchivingStorage implements FilesystemOperator
{
    public function __construct(private FilesystemOperator $inner, private MediaArchive $archive)
    {
    }

    public function delete(string $location): void
    {
        if (null === $this->archive->keep($location)) {
            $this->inner->delete($location);
        }
    }

    /** @param mixed[] $config */
    public function write(string $location, string $contents, array $config = []): void
    {
        $this->replacing($location, fn () => $this->inner->write($location, $contents, $config));
    }

    /** @param mixed[] $config */
    public function writeStream(string $location, $contents, array $config = []): void
    {
        $this->replacing($location, fn () => $this->inner->writeStream($location, $contents, $config));
    }

    private function replacing(string $location, callable $write): void
    {
        $archived = $this->archive->keep($location);

        try {
            $write();
        } catch (Throwable $throwable) {
            if (null !== $archived) {
                $this->archive->putBack($location, $archived);
            }

            throw $throwable;
        }
    }

    public function fileExists(string $location): bool
    {
        return $this->inner->fileExists($location);
    }

    public function directoryExists(string $location): bool
    {
        return $this->inner->directoryExists($location);
    }

    public function has(string $location): bool
    {
        return $this->inner->has($location);
    }

    public function read(string $location): string
    {
        return $this->inner->read($location);
    }

    public function readStream(string $location): mixed
    {
        return $this->inner->readStream($location);
    }

    public function listContents(string $location, bool $deep = self::LIST_SHALLOW): DirectoryListing
    {
        return $this->inner->listContents($location, $deep);
    }

    public function lastModified(string $path): int
    {
        return $this->inner->lastModified($path);
    }

    public function fileSize(string $path): int
    {
        return $this->inner->fileSize($path);
    }

    public function mimeType(string $path): string
    {
        return $this->inner->mimeType($path);
    }

    public function visibility(string $path): string
    {
        return $this->inner->visibility($path);
    }

    public function setVisibility(string $path, string $visibility): void
    {
        $this->inner->setVisibility($path, $visibility);
    }

    public function deleteDirectory(string $location): void
    {
        $this->inner->deleteDirectory($location);
    }

    /** @param mixed[] $config */
    public function createDirectory(string $location, array $config = []): void
    {
        $this->inner->createDirectory($location, $config);
    }

    /** @param mixed[] $config */
    public function move(string $source, string $destination, array $config = []): void
    {
        $this->inner->move($source, $destination, $config);
    }

    /** @param mixed[] $config */
    public function copy(string $source, string $destination, array $config = []): void
    {
        $this->inner->copy($source, $destination, $config);
    }
}
