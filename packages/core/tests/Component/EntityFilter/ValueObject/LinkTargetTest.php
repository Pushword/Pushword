<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Component\EntityFilter\ValueObject;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Pushword\Core\Component\EntityFilter\ValueObject\LinkTarget;
use Pushword\Core\Entity\Page;

final class LinkTargetTest extends TestCase
{
    #[TestWith(['/', 'example.test', 'homepage'])]
    #[TestWith(['/guides/ecrins/', 'example.test', 'guides/ecrins'])]
    #[TestWith(['/contact?from=menu#form', 'example.test', 'contact'])]
    #[TestWith(['https://other.test', 'other.test', 'homepage'])]
    #[TestWith(['http://other.test/a/b?c=1#d', 'other.test', 'a/b'])]
    public function testReadsTheHostAndSlugOfAPageLink(string $href, string $host, string $slug): void
    {
        $target = LinkTarget::fromHref($href, $this->page());

        self::assertInstanceOf(LinkTarget::class, $target);
        self::assertSame([$host, $slug], [$target->host, $target->slug]);
    }

    #[TestWith([''])]
    #[TestWith(['#section'])]
    #[TestWith(['mailto:contact@example.test'])]
    #[TestWith(['tel:+33123456789'])]
    #[TestWith(['javascript:void(0)'])]
    #[TestWith(['data:text/plain,x'])]
    #[TestWith(['relative/path'])]
    #[TestWith(['https:///no-host'])]
    #[TestWith(['ftp://example.test/file'])]
    public function testAnythingElseIsNotAPageLink(string $href): void
    {
        self::assertNull(LinkTarget::fromHref($href, $this->page()));
    }

    public function testGroupsTheLinksOfABodyByHost(): void
    {
        $body = '<p><a class="x" href="/a">A</a> <a href=\'https://other.test/b\'>B</a> <a href="#c">C</a> <a href="/d">D</a></p>';

        self::assertSame(['example.test' => ['a', 'd'], 'other.test' => ['b']], LinkTarget::slugsByHost($body, $this->page()));
        self::assertSame([], LinkTarget::slugsByHost('<p>No link</p>', $this->page()));
    }

    private function page(): Page
    {
        $page = new Page(false);
        $page->host = 'example.test';

        return $page;
    }
}
