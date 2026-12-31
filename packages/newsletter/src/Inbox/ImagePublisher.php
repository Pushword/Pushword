<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Inbox;

use Doctrine\ORM\EntityManagerInterface;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\Encoders\PngEncoder;
use Psr\Log\LoggerInterface;
use Pushword\Core\Entity\Media;
use Pushword\Core\Image\ImageReader;
use Pushword\Core\Repository\MediaRepository;
use Pushword\Core\Service\MediaUploadValidator;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Throwable;

/**
 * Puts the photos of a mail in the media library, where the sent newsletter reads them.
 *
 * The library is public, so a photo is never stored as received: it is encoded
 * again without its metadata, which on a phone names the place it was taken. Its
 * name cannot be guessed either: anybody can write a sender's address on a mail,
 * and the image is online before the author has seen the preview.
 */
final readonly class ImagePublisher
{
    /** Twice the 600px column of a mail, for sharp screens, with room to spare. */
    private const int MAX_WIDTH = 1600;

    /** A phone's largest photo; decoding more could exhaust memory. */
    private const int MAX_PIXELS = 50_000_000;

    private const array PNG_METADATA = ['eXIf', 'iTXt', 'tEXt', 'zTXt'];

    public function __construct(
        private ImageReader $reader,
        private MediaRepository $mediaRepository,
        private MediaUploadValidator $validator,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
        private Filesystem $filesystem = new Filesystem(),
    ) {
    }

    /** @return string|null the media's URL, null when the image cannot be read */
    public function publish(IncomingImage $image, string $title): ?string
    {
        $path = $this->filesystem->tempnam(sys_get_temp_dir(), 'pw-newsletter-');

        try {
            $extension = $this->write($image->bytes, $path);

            return '/media/'.$this->store($path, $extension, $title)->getFileName();
        } catch (Throwable $throwable) {
            $this->logger->warning('An image received by email was left out of the newsletter.', ['name' => $image->name, 'error' => $throwable->getMessage()]);

            return null;
        } finally {
            $this->filesystem->remove($path);
        }
    }

    private function write(string $bytes, string $path): string
    {
        $this->filesystem->dumpFile($path, $bytes);
        $size = @getimagesize($path);

        if (false === $size) {
            throw new RuntimeException('This is not an image that can be read.');
        }

        if ($size[0] * $size[1] > self::MAX_PIXELS) {
            throw new RuntimeException(\sprintf('%d × %d pixels is too large.', $size[0], $size[1]));
        }

        // Re-encoding would stop the animation, and a GIF carries no location.
        if ('image/gif' === $size['mime']) {
            return 'gif';
        }

        $image = $this->reader->read($path)->scaleDown(width: self::MAX_WIDTH);

        if ('image/png' === $size['mime']) {
            $this->filesystem->dumpFile($path, $this->withoutPngMetadata($image->encode(new PngEncoder(strip: true))->toString()));

            return 'png';
        }

        $this->filesystem->dumpFile($path, $image->encode(new JpegEncoder(quality: 85, strip: true))->toString());

        return 'jpg';
    }

    /** The libvips driver ignores `strip` for this format, so the chunks are dropped here. */
    private function withoutPngMetadata(string $png): string
    {
        $clean = substr($png, 0, 8);

        for ($offset = 8; $offset < \strlen($png); $offset += $length) {
            // The declared length leaves out itself, the type and the checksum.
            $length = 12 + (int) hexdec(bin2hex(substr($png, $offset, 4)));
            if (! \in_array(substr($png, $offset + 4, 4), self::PNG_METADATA, true)) {
                $clean .= substr($png, $offset, $length);
            }
        }

        return $clean;
    }

    /** The same photo sent again, in a corrected mail, is the same media. */
    private function store(string $path, string $extension, string $title): Media
    {
        $existing = $this->mediaRepository->findOneBy(['hash' => sha1_file($path, true)]);
        if ($existing instanceof Media) {
            return $existing;
        }

        $media = new Media();
        $media->setMediaFile(new UploadedFile($path, 'newsletter.'.$extension, test: true));
        // Chosen here, or the media would be named after its alt.
        $media->setFileName($media->getMediaFromFilename('newsletter-'.bin2hex(random_bytes(8))));
        $media->setAlt($title);

        $violations = $this->validator->validateMedia($media);
        if (0 < $violations->count()) {
            throw new RuntimeException((string) $violations->get(0)->getMessage());
        }

        $this->entityManager->persist($media);
        $this->entityManager->flush();

        return $media;
    }
}
