<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Bounce;

use PHPUnit\Framework\TestCase;
use Pushword\Newsletter\Bounce\MaildirSource;
use Symfony\Component\Filesystem\Filesystem;

final class MaildirSourceTest extends TestCase
{
    public function testOnlyTheHeadOfAMessageIsReadUnlessAskedForItAll(): void
    {
        $maildir = sys_get_temp_dir().'/pw-maildir-'.bin2hex(random_bytes(6));
        mkdir($maildir.'/new', 0o755, true);
        file_put_contents($maildir.'/new/1.host', str_repeat('a', 70000));

        try {
            foreach ([[new MaildirSource($maildir), 65536], [new MaildirSource($maildir, wholeMessages: true), 70000]] as [$source, $length]) {
                self::assertSame([$length], array_map(strlen(...), array_values([...$source->messages()])));
            }
        } finally {
            new Filesystem()->remove($maildir);
        }
    }
}
