<?php

declare(strict_types=1);

namespace Pushword\Repurpose\Tests\Service;

use GdImage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pushword\Repurpose\Service\MetadataStripper;

final class MetadataStripperTest extends TestCase
{
    /** @return iterable<string, array{string, string}> picture with metadata, same picture bare */
    public static function strippable(): iterable
    {
        $secret = PictureFixture::SECRET;
        $exif = "Exif\0\0".PictureFixture::exif();
        // GD opens its files with a JFIF header and signs them with a comment.
        $jpeg = new MetadataStripper()->strip(PictureFixture::raw('jpeg')) ?? '';
        yield 'jpeg' => [PictureFixture::jpeg([
            0xE0 => 'JFXX'.$secret, 0xE1 => $exif, 0xE2 => 'MPF'.$secret, 0xED => 'Photoshop 3.0'.$secret, 0xEB => 'JP'.$secret, 0xEF => $secret, 0xFE => $secret,
        ]).$secret, $jpeg];
        yield 'jpeg with an sRGB profile' => [PictureFixture::jpeg([0xE2 => "ICC_PROFILE\0\x01\x01".PictureFixture::srgbProfile()]), $jpeg];
        yield 'jpeg with padded markers' => [substr_replace(PictureFixture::jpeg([0xFE => $secret]), "\xFF\xFF", 2, 0), $jpeg];

        $png = PictureFixture::raw('png');
        yield 'png' => [PictureFixture::png(['eXIf' => PictureFixture::exif(), 'tEXt' => "Comment\0".$secret, 'iTXt' => $secret, 'caBX' => $secret, 'tIME' => '1234567']).$secret, self::withoutChunk($png, 'pHYs')];
        yield 'png with an sRGB profile' => [PictureFixture::png(['iCCP' => "name\0\0".gzcompress(PictureFixture::srgbProfile())]), self::withoutChunk($png, 'pHYs')];

        $webp = PictureFixture::webp([], 0);
        yield 'webp' => [PictureFixture::webp(['ICCP' => PictureFixture::srgbProfile(), 'EXIF' => PictureFixture::exif(), 'XMP ' => $secret, 'C2PA' => $secret]).$secret, $webp];
        yield 'webp with a prefixed exif' => [PictureFixture::webp(['EXIF' => $exif.'!']), $webp];
    }

    private static function withoutChunk(string $png, string $type): string
    {
        $position = strpos($png, $type);
        if (false === $position) {
            return $png;
        }

        /** @var array{1: int} $length */
        $length = unpack('N', $png, $position - 4);

        return substr_replace($png, '', $position - 4, 12 + $length[1]);
    }

    #[DataProvider('strippable')]
    public function testOnlyThePictureIsKeptAndItsBytesAreUntouched(string $picture, string $bare): void
    {
        $stripped = new MetadataStripper()->strip($picture);

        self::assertSame(bin2hex($bare), bin2hex((string) $stripped));
        self::assertStringNotContainsString(PictureFixture::SECRET, (string) $stripped);
        self::assertInstanceOf(GdImage::class, imagecreatefromstring((string) $stripped));
        self::assertSame($stripped, new MetadataStripper()->strip((string) $stripped));
    }

    public function testAJpegLosesItsJfifHeaderAndTheCommentGdSignsWith(): void
    {
        $raw = PictureFixture::raw('jpeg');
        self::assertStringContainsString('gd-jpeg', $raw);

        $stripped = (string) new MetadataStripper()->strip($raw);

        self::assertStringNotContainsString('gd-jpeg', $stripped);
        self::assertStringNotContainsString('JFIF', $stripped);
        self::assertStringEndsWith("\xFF\xD9", $stripped);
        self::assertSame($this->pixels($raw), $this->pixels($stripped));
    }

    public function testAProgressiveJpegKeepsAllItsScans(): void
    {
        $image = imagecreatefromstring(PictureFixture::raw('jpeg', 64, 64));
        self::assertInstanceOf(GdImage::class, $image);
        imageinterlace($image, true);
        ob_start();
        imagejpeg($image, null, 95);
        $progressive = (string) ob_get_clean();
        self::assertGreaterThan(1, substr_count($progressive, "\xFF\xDA"));

        $stripped = (string) new MetadataStripper()->strip($progressive);

        self::assertSame(substr_count($progressive, "\xFF\xDA"), substr_count($stripped, "\xFF\xDA"));
        self::assertSame($this->pixels($progressive), $this->pixels($stripped));
    }

    public function testAJpegKeepsTheAdobeSegmentThatTellsItsColours(): void
    {
        $adobe = "Adobe\0\x64\0\0\0\0\x01";
        self::assertStringContainsString($adobe, (string) new MetadataStripper()->strip(PictureFixture::jpeg([0xEE => $adobe])));
    }

    public function testATransparentWebpKeepsItsAlphaFlagOnly(): void
    {
        $stripped = (string) new MetadataStripper()->strip(PictureFixture::webp([], 0x3C));

        self::assertSame(0x10, \ord($stripped[20]));
    }

    /** @return iterable<string, array{string}> */
    public static function uprightExif(): iterable
    {
        yield 'upright, little endian' => [PictureFixture::exif(1, true)];
        yield 'unset orientation' => [PictureFixture::exif(0)];
        yield 'no orientation tag' => ['MM'.pack('nNnN', 42, 8, 0, 0)];
        yield 'truncated' => ['MM'];
    }

    #[DataProvider('uprightExif')]
    public function testAnExifThatDoesNotTurnThePictureIsDropped(string $exif): void
    {
        $stripped = new MetadataStripper()->strip(PictureFixture::jpeg([0xE1 => "Exif\0\0".$exif]));

        self::assertSame(new MetadataStripper()->strip(PictureFixture::raw('jpeg')), $stripped);
    }

    public function testAProfileSplitOverSeveralSegmentsIsReadWhole(): void
    {
        foreach ([[PictureFixture::srgbProfile(), true], [PictureFixture::wideGamutProfile(), false]] as [$profile, $kept]) {
            // The primaries sit past the first hundred bytes, in the second segment.
            $picture = PictureFixture::jpeg([0xE2 => "ICC_PROFILE\0\x01\x02".substr($profile, 0, 100)]);
            $second = "ICC_PROFILE\0\x02\x02".substr($profile, 100);
            $end = 2 + 4 + 14 + 100;
            $picture = substr($picture, 0, $end)."\xFF\xE2".pack('n', 2 + \strlen($second)).$second.substr($picture, $end);

            self::assertSame($kept, null !== new MetadataStripper()->strip($picture));
        }
    }

    public function testRestartMarkersAndStuffedBytesStayInTheCompressedData(): void
    {
        $jpeg = substr_replace((string) new MetadataStripper()->strip(PictureFixture::raw('jpeg')), "\xFF\x00\xFF\xD0\x2A\xFF\xD7\x2A", -2, 0);

        self::assertSame(bin2hex($jpeg), bin2hex((string) new MetadataStripper()->strip($jpeg)));
    }

    public function testAPalettePngKeepsItsColoursAndTransparency(): void
    {
        $image = imagecreate(4, 4);
        imagecolortransparent($image, (int) imagecolorallocate($image, 200, 60, 40));
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        self::assertStringContainsString('PLTE', $png);
        self::assertStringContainsString('tRNS', $png);

        $stripped = (string) new MetadataStripper()->strip($png);

        self::assertStringContainsString('PLTE', $stripped);
        self::assertStringContainsString('tRNS', $stripped);
        self::assertSame($this->pixels($png), $this->pixels($stripped));
    }

    public function testATransparentOrLosslessWebpKeepsItsPixels(): void
    {
        $image = imagecreatetruecolor(8, 8);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, 64 << 24 | 200 << 16);

        foreach (['ALPH' => 80, 'VP8L' => \IMG_WEBP_LOSSLESS] as $chunk => $quality) {
            ob_start();
            imagewebp($image, null, $quality);
            $webp = (string) ob_get_clean();
            self::assertStringContainsString($chunk, $webp);

            $stripped = (string) new MetadataStripper()->strip($webp);

            self::assertStringContainsString($chunk, $stripped);
            self::assertSame($this->pixels($webp), $this->pixels($stripped));
        }
    }

    public function testAWebpChunkOfOddLengthStaysPadded(): void
    {
        $picture = PictureFixture::webp(['ALPH' => 'odd'], 0x10);

        self::assertSame(bin2hex($picture), bin2hex((string) new MetadataStripper()->strip($picture)));
    }

    /** @return iterable<string, array{string}> */
    public static function dependentOnTheirMetadata(): iterable
    {
        $wide = PictureFixture::wideGamutProfile();
        yield 'jpeg to rotate' => [PictureFixture::jpeg([0xE1 => "Exif\0\0".PictureFixture::exif(6)])];
        yield 'jpeg to rotate, little endian' => [PictureFixture::jpeg([0xE1 => "Exif\0\0".PictureFixture::exif(6, true)])];
        yield 'jpeg to mirror' => [PictureFixture::jpeg([0xE1 => "Exif\0\0".PictureFixture::exif(2)])];
        yield 'png to rotate' => [PictureFixture::png(['eXIf' => PictureFixture::exif(3)])];
        yield 'webp to rotate' => [PictureFixture::webp(['EXIF' => PictureFixture::exif(8)])];
        yield 'wide-gamut jpeg' => [PictureFixture::jpeg([0xE2 => "ICC_PROFILE\0\x01\x01".$wide])];
        yield 'wide-gamut png' => [PictureFixture::png(['iCCP' => "name\0\0".gzcompress($wide)])];
        yield 'wide-gamut webp' => [PictureFixture::webp(['ICCP' => $wide])];
        // The right primaries with another tone curve, which only the name tells.
        yield 'sRGB primaries, other name' => [PictureFixture::webp(['ICCP' => str_replace(['sRGB', "s\0R\0G\0B"], ['lRGB', "l\0R\0G\0B"], PictureFixture::srgbProfile())])];
        yield 'profile without primaries' => [PictureFixture::webp(['ICCP' => 'sRGB'])];
        yield 'png with a damaged profile' => [PictureFixture::png(['iCCP' => "name\0\0damaged"])];
    }

    /** @return iterable<string, array{string}> */
    public static function unreadable(): iterable
    {
        $jpeg = PictureFixture::raw('jpeg');
        $png = PictureFixture::raw('png');
        $webp = PictureFixture::raw('webp');
        yield 'empty' => [''];
        yield 'text' => ['not a picture'];
        yield 'gif' => [PictureFixture::raw('gif')];
        yield 'wave file' => ['RIFF'.pack('V', 4).'WAVE'];
        yield 'jpeg without its end' => [substr($jpeg, 0, -2)];
        yield 'jpeg cut in a header' => [substr($jpeg, 0, 30)];
        yield 'jpeg with an impossible length' => ["\xFF\xD8\xFF\xFE\0\x01".substr($jpeg, 2)];
        yield 'png without its end' => [substr($png, 0, -12)];
        yield 'png cut in a chunk' => [substr($png, 0, -14)];
        yield 'webp cut in its pixels' => [substr($webp, 0, -4)];
        yield 'webp without pixels' => ['RIFF'.pack('V', 4).'WEBP'];
        yield 'animated webp' => [PictureFixture::webp([], 0x02)];
    }

    #[DataProvider('dependentOnTheirMetadata')]
    #[DataProvider('unreadable')]
    public function testAPictureThatCannotBeKeptAsItLooksIsRefused(string $picture): void
    {
        self::assertNull(new MetadataStripper()->strip($picture));
    }

    /** Walking up to the announced size would hang the preview for half a minute. */
    public function testAWebpAnnouncingMoreThanItHoldsIsReadToItsEndOnly(): void
    {
        $webp = PictureFixture::raw('webp');
        $announcing = substr_replace($webp, pack('V', 0xFFFFFFFF), 4, 4);
        $start = hrtime(true);

        self::assertSame(new MetadataStripper()->strip($webp), new MetadataStripper()->strip($announcing));
        self::assertLessThan(1, (hrtime(true) - $start) / 1e9);
    }

    /** @return list<int> */
    private function pixels(string $bytes): array
    {
        $image = imagecreatefromstring($bytes);
        self::assertInstanceOf(GdImage::class, $image);
        $pixels = [];
        for ($y = 0; $y < imagesy($image); ++$y) {
            for ($x = 0; $x < imagesx($image); ++$x) {
                $pixels[] = (int) imagecolorat($image, $x, $y);
            }
        }

        return $pixels;
    }
}
