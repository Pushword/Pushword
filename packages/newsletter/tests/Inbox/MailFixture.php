<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Inbox;

/** Raw mails, laid out the way the clients people write from lay them out. */
final class MailFixture
{
    public const string SENDER = 'author@example.tld';

    /**
     * @param array<string, array{type: string, bytes: string, inline?: bool}> $files   by name; an inline one is `cid:<name>`
     * @param list<string>                                                     $headers
     */
    public static function mail(string $html, string $subject = 'Hello', string $from = self::SENDER, array $files = [], array $headers = [], ?string $id = null, ?string $text = null): string
    {
        $lines = [
            'Message-ID: <'.($id ?? bin2hex(random_bytes(8))).'@mail.example.tld>',
            'From: '.$from,
            'To: list@example.tld',
            'Subject: '.$subject,
            'MIME-Version: 1.0',
            ...$headers,
            'Content-Type: multipart/mixed; boundary="mix"',
            '',
        ];

        if (null !== $text) {
            $lines = [...$lines, '--mix', 'Content-Type: text/plain; charset="utf-8"', 'Content-Transfer-Encoding: base64', '', chunk_split(base64_encode($text))];
        }

        if ('' !== $html) {
            $lines = [...$lines, '--mix', 'Content-Type: text/html; charset="utf-8"', 'Content-Transfer-Encoding: base64', '', chunk_split(base64_encode($html))];
        }

        foreach ($files as $name => $file) {
            $inline = $file['inline'] ?? false;
            $lines = [
                ...$lines,
                '--mix',
                'Content-Type: '.$file['type'].'; name="'.$name.'"',
                'Content-Disposition: '.($inline ? 'inline' : 'attachment').'; filename="'.$name.'"',
                'Content-Transfer-Encoding: base64',
                ...($inline ? ['Content-ID: <'.$name.'>'] : []),
                '',
                chunk_split(base64_encode($file['bytes'])),
            ];
        }

        return implode("\r\n", [...$lines, '--mix--', '']);
    }

    /** A JPEG carrying an EXIF block, as a phone writes one. */
    public static function photo(int $width = 40, int $height = 20, int $red = 200): string
    {
        \assert($width > 0 && $height > 0 && $red >= 0 && $red <= 255);
        $image = imagecreatetruecolor($width, $height);
        \assert(false !== $image);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, $red, 90, 40));
        ob_start();
        imagejpeg($image);
        $jpeg = (string) ob_get_clean();

        // Big-endian TIFF, one IFD0 entry: ImageDescription (0x010E), ASCII, at offset 26.
        $description = "GPS 43.2965 5.3698\0";
        $tiff = "MM\0\x2A".pack('N', 8).pack('n', 1).pack('nnNN', 0x010E, 2, \strlen($description), 26).pack('N', 0).$description;
        $exif = "Exif\0\0".$tiff;

        return substr($jpeg, 0, 2)."\xFF\xE1".pack('n', \strlen($exif) + 2).$exif.substr($jpeg, 2);
    }
}
