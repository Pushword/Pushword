<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Inbox;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pushword\Newsletter\Inbox\BodyConverter;
use Pushword\Newsletter\Inbox\IncomingImage;
use Pushword\Newsletter\Inbox\IncomingMail;

final class BodyConverterTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function htmlBodies(): iterable
    {
        yield 'one paragraph per Gmail line' => [
            '<div dir="ltr"><div>Hello <b>everyone</b>,</div><div><br></div><div>See <a href="https://example.tld/shop">the shop</a>.</div></div>',
            "Hello **everyone**,\n\nSee [the shop](https://example.tld/shop).",
        ];
        yield 'lists and headings' => [
            '<h2>New</h2><ul><li>Praline</li><li>Lemon</li></ul>',
            "## New\n\n- Praline\n- Lemon",
        ];
        yield 'the first name variable keeps its fallback' => ['<div>Hello %firstName|there%!</div>', 'Hello %firstName|there%!'];
        yield 'typed characters are not Markdown nor HTML' => ['<div># 1 * 2 &lt;b&gt;</div>', '\# 1 \* 2 &lt;b&gt;'];
        yield 'the Gmail signature is left out' => [
            '<div>Hello</div><span class="gmail_signature_prefix">-- </span><br><div class="gmail_signature">Me, 06 00 00 00 00</div>',
            'Hello',
        ];
        yield 'the phone signature is left out' => ['<div>Bonjour</div><div>Envoyé de mon iPhone</div>', 'Bonjour'];
        yield 'an ordinary last sentence is kept' => ['<div>Bonjour</div><div>Envoyé de Marseille avec plaisir</div>', "Bonjour\n\nEnvoyé de Marseille avec plaisir"];
        yield 'the conversation answered is left out' => [
            '<div>News</div><div class="gmail_quote"><div class="gmail_attr">On Monday, X wrote:</div><blockquote>Old</blockquote></div>',
            'News',
        ];
        yield 'a forwarded mail is the message' => [
            '<div dir="ltr"><br><div class="gmail_quote"><div class="gmail_attr">---------- Forwarded message ---------</div><div>News</div></div></div>',
            'News',
        ];
        yield 'a forwarded mail below blank lines' => ["<div>&nbsp;</div>\n<blockquote type=\"cite\">News</blockquote>", '> News'];
        yield 'scripts, styles and trackers are left out' => [
            '<style>p{}</style><script>alert(1)</script><p>Hello</p><img src="https://track.example/p.gif" width="1" height="1"><img src="data:image/png;base64,AAAA">',
            'Hello',
        ];
        yield 'an image already online is kept' => ['<p>Hi</p><img src="https://example.tld/a.jpg" alt="A">', "Hi\n\n![A](https://example.tld/a.jpg)"];
        yield 'nothing written' => ['<div><br></div>', ''];
    }

    #[DataProvider('htmlBodies')]
    public function testHtmlBecomesTheMarkdownOfACampaign(string $html, string $expected): void
    {
        self::assertSame($expected, $this->convert(MailFixture::mail($html)));
    }

    /** @return iterable<string, array{string, string}> */
    public static function plainBodies(): iterable
    {
        yield 'paragraphs and lines' => ["Hello,\r\n\r\nLine one\r\nLine two", "Hello,\n\nLine one  \nLine two"];
        yield 'flowed lines are joined' => ["A long line \r\nthat goes on", 'A long line that goes on'];
        yield 'the signature is left out' => ["Hello\r\n-- \r\nMe", 'Hello'];
        yield 'typed characters are not Markdown nor HTML' => ['# *a* <b>', '\# \*a\* &lt;b&gt;'];
    }

    #[DataProvider('plainBodies')]
    public function testPlainTextIsReadWhenThereIsNoHtml(string $text, string $expected): void
    {
        self::assertSame($expected, $this->convert(MailFixture::mail('', text: $text)));
    }

    public function testABlankHtmlPartLeavesTheTextToSpeak(): void
    {
        self::assertSame('Plain', $this->convert(MailFixture::mail("\r\n  \r\n", text: 'Plain')));
    }

    public function testHtmlWinsOverItsPlainAlternative(): void
    {
        self::assertSame('Rich', $this->convert(MailFixture::mail('<p>Rich</p>', text: 'Plain')));
    }

    public function testImagesGoWhereTheyWereInsertedAndAttachedOnesAfterTheText(): void
    {
        $markdown = $this->convert(MailFixture::mail(
            '<div>Before</div><div><img src="cid:in.jpg" alt="in.jpg"></div><div>After</div>',
            files: [
                'attached.jpg' => ['type' => 'image/jpeg', 'bytes' => MailFixture::photo()],
                'in.jpg' => ['type' => 'image/jpeg', 'bytes' => MailFixture::photo(), 'inline' => true],
            ],
        ));

        self::assertSame("Before\n\n![](/media/in.jpg)\n\nAfter\n\n![](/media/attached.jpg)", $markdown);
    }

    public function testEveryInsertedImageStaysInPlaceAndIsPublishedOnce(): void
    {
        $photo = ['type' => 'image/jpeg', 'bytes' => MailFixture::photo(), 'inline' => true];
        $published = [];

        $markdown = $this->convert(MailFixture::mail(
            '<p><img src="https://example.tld/online.jpg"></p><p><img src="cid:a.jpg"></p><p>Between</p><p><img src="cid:b.jpg"></p>',
            files: ['a.jpg' => $photo, 'b.jpg' => $photo, 'c.jpg' => ['inline' => false] + $photo],
        ), $published);

        self::assertSame("![](https://example.tld/online.jpg)\n\n![](/media/a.jpg)\n\nBetween\n\n![](/media/b.jpg)\n\n![](/media/c.jpg)", $markdown);
        self::assertSame(['a.jpg', 'b.jpg', 'c.jpg'], $published);
    }

    /** Published, a logo out of a signature would end up under the text it was removed from. */
    public function testAnImageOfTheSignatureIsNeverPublished(): void
    {
        $published = [];
        $markdown = $this->convert(MailFixture::mail(
            '<div>Hello</div><div class="gmail_signature"><img src="cid:logo.png"></div>',
            files: ['logo.png' => ['type' => 'image/jpeg', 'bytes' => MailFixture::photo(), 'inline' => true]],
        ), $published);

        self::assertSame('Hello', $markdown);
        self::assertSame([], $published);
    }

    public function testAnImageThatCannotBeShownLeavesNoTrace(): void
    {
        $mail = IncomingMail::fromRaw(MailFixture::mail(
            '<div>Hello</div><img src="cid:in.jpg"><img src="cid:missing.jpg">',
            files: [
                'attached.jpg' => ['type' => 'image/jpeg', 'bytes' => MailFixture::photo()],
                'in.jpg' => ['type' => 'image/jpeg', 'bytes' => MailFixture::photo(), 'inline' => true],
            ],
        ));

        self::assertSame('Hello', new BodyConverter()->convert($mail, static fn (IncomingImage $image): null => null));
    }

    /** @param list<string> $published */
    private function convert(string $raw, array &$published = []): string
    {
        return new BodyConverter()->convert(IncomingMail::fromRaw($raw), static function (IncomingImage $image) use (&$published): string {
            $published[] = $image->name;

            return '/media/'.$image->name;
        });
    }
}
