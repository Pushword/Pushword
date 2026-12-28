<?php

declare(strict_types=1);

namespace Pushword\Repurpose\Tests\Service;

/** Pictures carrying the metadata a camera, an editor or a phone writes. */
final class PictureFixture
{
    public const string SECRET = 'SECRET-METADATA';

    /** Left half (200, 60, 40), right half (40, 180, 60). */
    public static function raw(string $format, int $width = 32, int $height = 16): string
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        imagefilledrectangle($image, 0, 0, intdiv($width, 2) - 1, $height, 200 << 16 | 60 << 8 | 40);
        imagefilledrectangle($image, intdiv($width, 2), 0, $width, $height, 40 << 16 | 180 << 8 | 60);

        ob_start();
        match ($format) {
            'jpeg' => imagejpeg($image, null, 95),
            'png' => imagepng($image),
            'gif' => imagegif($image),
            default => imagewebp($image, null, 95),
        };

        return (string) ob_get_clean();
    }

    /** An EXIF block naming its artist, in either byte order. */
    public static function exif(int $orientation = 1, bool $littleEndian = false): string
    {
        [$short, $long] = $littleEndian ? ['v', 'V'] : ['n', 'N'];

        return ($littleEndian ? 'II' : 'MM').pack($short.$long.$short, 42, 8, 2)
            .pack($short.$short.$long.$long, 0x013B, 2, \strlen(self::SECRET), 38)
            .pack($short.$short.$long.$short.$short, 0x0112, 3, 1, $orientation, 0)
            .pack($long, 0).self::SECRET;
    }

    public static function srgbProfile(): string
    {
        return (string) file_get_contents(__DIR__.'/../../src/Resources/color/srgb.icc');
    }

    /** Display P3 the way Android writes it: other primaries, but "sRGB" in the name. */
    public static function wideGamutProfile(): string
    {
        $profile = self::srgbProfile();
        foreach (['rXYZ' => [0.51512, 0.24120, -0.00105], 'gXYZ' => [0.29198, 0.69225, 0.04189], 'bXYZ' => [0.15710, 0.06657, 0.78407]] as $tag => $values) {
            /** @var array{1: int} $offset */
            $offset = unpack('N', $profile, (int) strpos($profile, $tag) + 4);
            foreach ($values as $i => $value) {
                $profile = substr_replace($profile, pack('N', (int) round($value * 65536) & 0xFFFFFFFF), $offset[1] + 8 + 4 * $i, 4);
            }
        }

        return $profile;
    }

    /** @param array<int<0, 255>, string> $segments marker => payload */
    public static function jpeg(array $segments, string $picture = ''): string
    {
        $picture = '' === $picture ? self::raw('jpeg') : $picture;
        $out = '';
        foreach ($segments as $marker => $payload) {
            $out .= "\xFF".\chr($marker).pack('n', 2 + \strlen($payload)).$payload;
        }

        return substr($picture, 0, 2).$out.substr($picture, 2);
    }

    /** @param array<string, string> $chunks type => payload, set right after the header */
    public static function png(array $chunks): string
    {
        $picture = self::raw('png');
        $out = '';
        foreach ($chunks as $type => $payload) {
            $out .= pack('N', \strlen($payload)).$type.$payload.pack('N', crc32($type.$payload));
        }

        return substr($picture, 0, 33).$out.substr($picture, 33);
    }

    /**
     * @param array<string, string> $chunks type => payload, after the pixels
     * @param int<0, 255>           $flags  what the header announces
     */
    public static function webp(array $chunks, int $flags = 0x2C): string
    {
        $body = 'VP8X'.pack('V', 10).\chr($flags)."\0\0\0".substr(pack('V', 31), 0, 3).substr(pack('V', 15), 0, 3)
            .substr(self::raw('webp'), 12);
        foreach ($chunks as $type => $payload) {
            $body .= $type.pack('V', \strlen($payload)).$payload.str_repeat("\0", \strlen($payload) % 2);
        }

        return 'RIFF'.pack('V', 4 + \strlen($body)).'WEBP'.$body;
    }
}
