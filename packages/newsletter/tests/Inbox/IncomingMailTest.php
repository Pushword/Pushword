<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Inbox;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pushword\Newsletter\Inbox\IncomingMail;

final class IncomingMailTest extends TestCase
{
    public function testItReadsWhoWroteWhat(): void
    {
        $mail = IncomingMail::fromRaw(MailFixture::mail(
            '<p>Hi</p>',
            subject: "=?UTF-8?B?TGVzIGLDu2NoZXMgZGUgTm/Dq2wgc29udA==?=\r\n =?UTF-8?B?IGFycml2w6llcw==?=",
            from: '=?UTF-8?Q?Zo=C3=A9?= <Author@Example.TLD>',
            id: 'abc',
        ));

        self::assertSame('abc@mail.example.tld', $mail->id);
        self::assertSame('author@example.tld', $mail->sender);
        self::assertSame('Les bûches de Noël sont arrivées', $mail->subject);
        self::assertStringContainsString('<p>Hi</p>', $mail->html);
        self::assertFalse($mail->isAutomatic);
    }

    /** Without an id of its own, a mail is still recognised when it is read again. */
    public function testAMailWithoutAnIdIsIdentifiedByItsContent(): void
    {
        $raw = "From: author@example.tld\r\nSubject: A\r\n\r\nHello";

        self::assertSame(IncomingMail::fromRaw($raw)->id, IncomingMail::fromRaw($raw)->id);
        self::assertNotSame(IncomingMail::fromRaw($raw)->id, IncomingMail::fromRaw($raw.'!')->id);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function headers(): iterable
    {
        yield 'out of office' => ['Auto-Submitted: auto-replied', true];
        yield 'written by hand' => ['Auto-Submitted: no', false];
        yield 'an autoresponder' => ['X-Autoreply: yes', true];
        yield 'our own newsletter' => ['List-Unsubscribe: <https://example.tld/u>', true];
        yield 'bulk' => ['Precedence: bulk', true];
        yield 'an ordinary priority' => ['X-Priority: 1', false];
    }

    #[DataProvider('headers')]
    public function testMailWrittenByAMachineIsRecognised(string $header, bool $expected): void
    {
        self::assertSame($expected, IncomingMail::fromRaw(MailFixture::mail('<p>Hi</p>', headers: [$header]))->isAutomatic);
    }

    /** The declared type is what the sender says; an SVG could make the image driver open other files. */
    public function testAnImageIsRecognisedByItsContent(): void
    {
        $mail = IncomingMail::fromRaw(MailFixture::mail('<p>Hi</p>', files: [
            'photo.bin' => ['type' => 'application/octet-stream', 'bytes' => MailFixture::photo()],
            'drawing.jpg' => ['type' => 'image/jpeg', 'bytes' => '<svg xmlns="http://www.w3.org/2000/svg"/>'],
            'logo.svg' => ['type' => 'image/svg+xml', 'bytes' => '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"/>'],
            '=?UTF-8?Q?Catalogue_No=C3=ABl.pdf?=' => ['type' => 'application/pdf', 'bytes' => '%PDF-1.4'],
        ]));

        self::assertSame(['photo.bin'], array_column($mail->images, 'name'));
        self::assertSame(['drawing.jpg', 'logo.svg', 'Catalogue Noël.pdf'], $mail->otherAttachments);
    }
}
