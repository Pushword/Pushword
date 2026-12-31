<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Inbox;

use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Entity\Media;
use Pushword\Core\Repository\MediaRepository;
use Pushword\Core\Service\MediaStorageAdapter;
use Pushword\Newsletter\Inbox\ImagePublisher;
use Pushword\Newsletter\Inbox\IncomingImage;
use Pushword\Newsletter\Tests\AbstractNewsletterTestCase;

#[Group('integration')]
final class ImagePublisherTest extends AbstractNewsletterTestCase
{
    /** @var list<string> */
    private array $published = [];

    protected function tearDown(): void
    {
        foreach ($this->published as $fileName) {
            $media = self::getContainer()->get(MediaRepository::class)->findOneBy(['fileName' => $fileName]);
            if ($media instanceof Media) {
                $this->entityManager->remove($media);
            }
        }
        $this->entityManager->flush();
        parent::tearDown();
    }

    public function testAnAnimatedGifKeepsItsAnimation(): void
    {
        $frame = "\x21\xF9\x04\x00\x0A\x00\x00\x00\x2C\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02\x44\x01\x00";
        $gif = "GIF89a\x01\x00\x01\x00\x80\x00\x00\x12\x34\x56\xFF\xFF\xFF".$frame.$frame.';';

        self::assertSame($gif, $this->publish($gif, 'gif'));
    }

    /** A logo or a cut-out product keeps its transparency, and loses what its file says. */
    public function testAPngStaysAPngWithoutItsMetadata(): void
    {
        $png = $this->publish($this->png(20, 10, $this->chunk('tEXt', "Author\0Jane Doe")), 'png');

        self::assertSame([20, 10], \array_slice((array) getimagesizefromstring($png), 0, 2));
        self::assertStringNotContainsString('Jane Doe', $png);
    }

    /** A few kilobytes can declare an image that takes gigabytes once decoded. */
    public function testAnImageTooLargeToDecodeIsRefused(): void
    {
        self::assertNull(self::getContainer()->get(ImagePublisher::class)->publish(
            new IncomingImage('', 'huge.png', $this->png(10_000, 5_001)),
            'News',
        ));
    }

    /** @return string what the media library holds */
    private function publish(string $bytes, string $extension): string
    {
        $url = self::getContainer()->get(ImagePublisher::class)->publish(new IncomingImage('', 'photo', $bytes), 'News') ?? self::fail('The image was refused.');
        $this->published[] = basename($url);
        self::assertMatchesRegularExpression('#^/media/newsletter-[0-9a-f]{16}\.'.$extension.'$#', $url);

        return self::getContainer()->get(MediaStorageAdapter::class)->read(basename($url));
    }

    private function png(int $width, int $height, string $metadata = ''): string
    {
        $rows = $width * $height < 1000 ? str_repeat("\0".str_repeat("\x20\x40\x60\x80", $width), $height) : '';

        return "\x89PNG\r\n\x1A\n"
            .$this->chunk('IHDR', pack('NNC5', $width, $height, 8, 6, 0, 0, 0))
            .$metadata
            .$this->chunk('IDAT', (string) gzcompress($rows))
            .$this->chunk('IEND', '');
    }

    private function chunk(string $type, string $data): string
    {
        return pack('N', \strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }
}
