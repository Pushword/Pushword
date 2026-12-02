<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Service;

use Pushword\Core\Service\LinkProvider;
use Pushword\Core\Service\Markdown\MarkdownParser;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Core\Twig\MediaExtension;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Twig\Environment as Twig;

final class MarkdownParserTextTest extends KernelTestCase
{
    private function buildParser(ArrayAdapter $pool): MarkdownParser
    {
        self::bootKernel();
        $container = self::getContainer();

        return new MarkdownParser(
            $container->get(LinkProvider::class),
            $container->get(MediaExtension::class),
            $container->get(SiteRegistry::class),
            $container->get(Twig::class),
            $pool,
        );
    }

    public function testPlainTextRendersWithoutCreatingCacheEntries(): void
    {
        $pool = new ArrayAdapter();
        $parser = $this->buildParser($pool);
        $markdown = 'Une "idée" pour l’été, à 5 km. ';
        $text = 'Une &quot;idée&quot; pour l’été, à 5 km. ';

        self::assertSame('<p>'.$text."</p>\n", $parser->transform($markdown));
        self::assertSame(rtrim($text), $parser->transformInline($markdown));
        self::assertSame('', $parser->transform(''));
        self::assertSame('', $parser->transformInline(''));
        self::assertSame([], $pool->getValues());
    }

    public function testMarkdownKeepsInlineAndBlockOutputDistinct(): void
    {
        $parser = $this->buildParser(new ArrayAdapter());

        self::assertSame("<p>Some <strong>bold</strong> text.</p>\n", $parser->transform('Some **bold** text.'));
        self::assertSame('Some <strong>bold</strong> text.', $parser->transformInline('Some **bold** text.'));
    }
}
