<?php

declare(strict_types=1);

namespace Pushword\Repurpose\Service;

/**
 * Removes everything but the picture from a JPEG, PNG or WebP: EXIF (GPS included),
 * XMP, IPTC, C2PA, colour profiles, comments, thumbnails and trailing data. The
 * container is rewritten and the compressed pixels copied untouched, so it is lossless
 * and cheap enough to run on every preview.
 *
 * It works from what a decoder needs, not from a list of known metadata, so a block
 * nobody thought of is dropped too.
 */
final readonly class MetadataStripper
{
    private const string PNG_SIGNATURE = "\x89PNG\r\n\x1A\n";

    private const array PNG_PICTURE_CHUNKS = ['IHDR', 'PLTE', 'tRNS', 'IDAT', 'IEND'];

    private const array WEBP_PICTURE_CHUNKS = ['VP8X', 'ALPH', 'VP8 ', 'VP8L'];

    private const int WEBP_ANIMATION_FLAG = 0x02;

    private const int WEBP_ALPHA_FLAG = 0x10;

    /**
     * @return string|null null when the picture cannot be kept as it looks without
     *                     redrawing it: its orientation or a non-sRGB profile would be
     *                     lost, or its container is animated, damaged or unknown
     */
    public function strip(string $bytes): ?string
    {
        return match (true) {
            str_starts_with($bytes, "\xFF\xD8") => $this->jpeg($bytes),
            str_starts_with($bytes, self::PNG_SIGNATURE) => $this->png($bytes),
            str_starts_with($bytes, 'RIFF') && 'WEBP' === substr($bytes, 8, 4) => $this->webp($bytes),
            default => null,
        };
    }

    private function jpeg(string $bytes): ?string
    {
        $out = "\xFF\xD8";
        $profile = '';
        $position = 2;

        while (1 === preg_match('/\G\xFF+([\x01-\xFE])/', $bytes, $marker, 0, $position)) {
            $position += \strlen($marker[0]);
            $kind = \ord($marker[1]);
            if (0xD9 === $kind) {
                // Whatever follows the end of the image is not part of it.
                return '' === $profile || $this->isSrgb($profile) ? $out."\xFF\xD9" : null;
            }

            $length = $this->uint('n', $bytes, $position);
            $segment = substr($bytes, $position, $length);
            if ($length < 2 || \strlen($segment) < $length) {
                return null;
            }

            $position += $length;
            $payload = substr($segment, 2);
            if (0xE1 === $kind && str_starts_with($payload, "Exif\0\0") && ! $this->isUpright($payload)) {
                return null;
            }

            if (0xE2 === $kind && str_starts_with($payload, "ICC_PROFILE\0")) {
                // A long profile spans several segments, each numbered on two bytes.
                $profile .= substr($payload, 14);
            }

            // APP14 is the one application segment decoders read: it tells RGB from YCbCr.
            $isMetadata = (0xE0 <= $kind && $kind <= 0xEF && 0xEE !== $kind) || 0xFE === $kind;
            if (! $isMetadata) {
                $out .= "\xFF".$marker[1].$segment;
            }

            if (0xDA === $kind) {
                // Compressed data carries no length: it runs up to the next real marker.
                if (1 !== preg_match('/\xFF[^\x00\xD0-\xD7\xFF]/', $bytes, $next, \PREG_OFFSET_CAPTURE, $position)) {
                    return null;
                }

                $out .= substr($bytes, $position, $next[0][1] - $position);
                $position = $next[0][1];
            }
        }

        return null;
    }

    private function png(string $bytes): ?string
    {
        $out = self::PNG_SIGNATURE;
        $position = \strlen(self::PNG_SIGNATURE);

        while (true) {
            // Length, type, payload, checksum.
            $size = 12 + $this->uint('N', $bytes, $position);
            $chunk = substr($bytes, $position, $size);
            if (\strlen($chunk) < $size) {
                return null;
            }

            $position += $size;
            $type = substr($chunk, 4, 4);
            $payload = substr($chunk, 8, -4);
            if ('eXIf' === $type && ! $this->isUpright($payload)) {
                return null;
            }

            if ('iCCP' === $type && ! $this->isSrgb($this->pngProfile($payload))) {
                return null;
            }

            if (\in_array($type, self::PNG_PICTURE_CHUNKS, true)) {
                $out .= $chunk;
            }

            if ('IEND' === $type) {
                return $out;
            }
        }
    }

    /** The profile follows its null-terminated name and a compression byte. */
    private function pngProfile(string $payload): string
    {
        return (string) @gzuncompress(substr($payload, (int) strpos($payload, "\0") + 2));
    }

    private function webp(string $bytes): ?string
    {
        $out = '';
        $position = 12;
        $end = min(\strlen($bytes), 8 + $this->uint('V', $bytes, 4));

        while ($position < $end) {
            $type = substr($bytes, $position, 4);
            $size = $this->uint('V', $bytes, $position + 4);
            $payload = substr($bytes, $position + 8, $size);
            if (\strlen($payload) < $size) {
                return null;
            }

            $position += 8 + $size + $size % 2;
            if ('EXIF' === $type && ! $this->isUpright($payload)) {
                return null;
            }

            if ('ICCP' === $type && ! $this->isSrgb($payload)) {
                return null;
            }

            if ('VP8X' === $type) {
                $flags = $this->uint('V', $payload, 0) & 0xFF;
                if (0 !== ($flags & self::WEBP_ANIMATION_FLAG)) {
                    return null;
                }

                // The other flags announce the metadata chunks left out below.
                $payload = \chr($flags & self::WEBP_ALPHA_FLAG).substr($payload, 1);
            }

            if (\in_array($type, self::WEBP_PICTURE_CHUNKS, true)) {
                $out .= $type.pack('V', \strlen($payload)).$payload.str_repeat("\0", \strlen($payload) % 2);
            }
        }

        return '' === $out ? null : 'RIFF'.pack('V', 4 + \strlen($out)).'WEBP'.$out;
    }

    /**
     * Whether an EXIF block leaves the pixels as they are stored: viewers turn the
     * picture when its Orientation tag says so.
     */
    private function isUpright(string $exif): bool
    {
        $tiff = str_starts_with($exif, "Exif\0\0") ? substr($exif, 6) : $exif;
        [$short, $long] = str_starts_with($tiff, 'II') ? ['v', 'V'] : ['n', 'N'];
        $directory = $this->uint($long, $tiff, 4);
        $count = $this->uint($short, $tiff, $directory);
        for ($i = 0; $i < $count; ++$i) {
            $entry = $directory + 2 + 12 * $i;
            if (0x0112 === $this->uint($short, $tiff, $entry)) {
                return $this->uint($short, $tiff, $entry + 8) <= 1;
            }
        }

        return true;
    }

    /**
     * Whether dropping the profile leaves the colours alone, sRGB being what an untagged
     * picture is read as. The name is not enough: Android calls its wide gamut "Display P3
     * Gamut with sRGB Transfer", so the red and green primaries have to match as well.
     */
    private function isSrgb(string $profile): bool
    {
        foreach (['rXYZ' => 0.4361, 'gXYZ' => 0.3851] as $tag => $primary) {
            $entry = strpos($profile, $tag);
            if (false === $entry) {
                return false;
            }

            $value = $this->uint('N', $profile, $this->uint('N', $profile, $entry + 4) + 8) / 65536;
            if (abs($value - $primary) > 0.002) {
                return false;
            }
        }

        // The description is ASCII or UTF-16 depending on the profile version.
        return str_contains(str_replace("\0", '', $profile), 'sRGB');
    }

    /** An unsigned integer in {@see unpack()}'s `n`, `N`, `v` or `V` format, 0 past the end. */
    private function uint(string $format, string $bytes, int $offset): int
    {
        $size = \in_array($format, ['n', 'v'], true) ? 2 : 4;
        $value = substr($bytes, $offset, $size);
        if (\strlen($value) < $size) {
            return 0;
        }

        /** @var array{1: int} $unpacked */
        $unpacked = unpack($format, $value);

        return $unpacked[1];
    }
}
