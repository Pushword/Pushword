<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Service;

use Exception;
use Pushword\Core\Component\EntityFilter\Filter\Markdown;
use Pushword\Core\Component\EntityFilter\FilterRegistry;
use Pushword\Core\Component\EntityFilter\Manager;
use Pushword\Core\Content\ContentPipeline;
use Pushword\Core\Content\ContentPipelineFactory;
use Pushword\Core\Entity\Page;
use Pushword\Core\Service\LinkProvider;
use Pushword\Core\Service\Markdown\MarkdownParser;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Core\Twig\MediaExtension;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Twig\Environment as Twig;

final class MarkdownParserTextTest extends KernelTestCase
{
    private function buildParser(?ArrayAdapter $pool, ?string $nativeBinary = null): MarkdownParser
    {
        self::bootKernel();
        $container = self::getContainer();

        return new MarkdownParser(
            $container->get(LinkProvider::class),
            $container->get(MediaExtension::class),
            $container->get(SiteRegistry::class),
            $container->get(Twig::class),
            $pool,
            nativeBinary: $nativeBinary,
        );
    }

    /** @return array{Markdown, Page, Manager} */
    private function buildFilter(ArrayAdapter $pool): array
    {
        $filter = new Markdown($this->buildParser($pool));
        $page = new Page();
        $page->host = 'localhost';
        $manager = self::getContainer()->get(ContentPipelineFactory::class)->getLegacyManager($page);

        return [$filter, $page, $manager];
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

    public function testAttributesUnderACodeBlockSurviveThePageSplit(): void
    {
        [$filter, $page, $manager] = $this->buildFilter(new ArrayAdapter());
        $source = "```php\n\$a = '{{ 1 + 1 }}';\n\n\$b = 2;\n```\n{#code .b}\n\nText {{ 1 + 1 }}.\n\n{#anchor}\n\n## Title";
        $html = $filter->apply($source, $page, $manager);

        self::assertIsString($html);
        self::assertStringContainsString("<pre><code class=\"b language-php\" id=\"code\">\$a = '{{ 1 + 1 }}';\n\n\$b = 2;\n</code></pre>", $html);
        self::assertStringContainsString('<p>Text 2.</p>', $html);
        self::assertStringNotContainsString('anchor', $html);
    }

    public function testConsecutiveBlocksShareOneCacheEntryAndKeepTheirBoundaries(): void
    {
        $pool = new ArrayAdapter();
        [$filter, $page, $manager] = $this->buildFilter($pool);
        $source = "## Heading\n\n- Item\n\n**Bold**";
        $html = "<h2>Heading</h2>\n\n\n<ul>\n<li>Item</li>\n</ul>\n\n\n<p><strong>Bold</strong></p>\n\n\n";

        self::assertSame($html, $filter->apply($source, $page, $manager));
        self::assertCount(1, $pool->getValues());
        $key = array_key_first($pool->getValues());
        self::assertIsString($key);
        $pool->save($pool->getItem($key)->set('cached'));
        self::assertSame("2\n\ncached<p>After</p>\n\n", $filter->apply("{{ 1 + 1 }}\n\n".$source."\n\n<p>After</p>", $page, $manager));
        self::assertSame($html."\n\n", $filter->apply($source."\n\n", $page, $manager));
    }

    public function testLiteralParagraphsNeedNoCacheFile(): void
    {
        $pool = new ArrayAdapter();
        [$filter, $page, $manager] = $this->buildFilter($pool);

        self::assertSame("<p>One</p>\n\n\n<p>Two</p>\n\n\n", $filter->apply("One\n\nTwo", $page, $manager));
        self::assertSame([], $pool->getValues());
    }

    public function testImagesHaveTheirOwnEntryBetweenRepeatedTextBlocks(): void
    {
        $pool = new ArrayAdapter();
        [$filter, $page, $manager] = $this->buildFilter($pool);
        $text = "## Heading\n\n**Text**";
        $source = $text."\n\nPhoto: ![alt](/media/2.jpg)\n\n".$text;
        $html = $filter->apply($source, $page, $manager);

        self::assertIsString($html);
        self::assertSame(2, substr_count($html, '<h2>Heading</h2>'));
        self::assertSame(1, substr_count($html, '<picture'));
        self::assertCount(2, $pool->getValues());
        self::assertSame($html, $filter->apply($source, $page, $manager));
    }

    public function testGroupedBlocksWithoutACache(): void
    {
        $parser = $this->buildParser(null);
        self::assertSame("<p><em>one</em></p>\n\n\n<p>two</p>\n\n\n", $parser->transformBlocks(['*one*', 'two']));
    }

    public function testInlineCodeKeepsItsOwnCacheEntry(): void
    {
        $pool = new ArrayAdapter();
        [$filter, $page, $manager] = $this->buildFilter($pool);
        $html = $filter->apply("## Title\n\nUse `foo` here", $page, $manager);

        self::assertSame("<h2>Title</h2>\n\n\n<p>Use <code>foo</code> here</p>\n\n\n", $html);
        self::assertCount(2, $pool->getValues());
    }

    public function testNativeFallbackKeepsRawAndElapsedTimeBlocksInOrder(): void
    {
        $parser = $this->buildParser(new ArrayAdapter(), '/unused-native-renderer');
        $filter = new Markdown($parser);
        $page = new Page();
        $page->host = 'localhost';
        $manager = self::getContainer()->get(ContentPipelineFactory::class)->getLegacyManager($page);
        $years = (int) date('Y') - 2014;

        self::assertSame(
            "<p>Before</p>\n\n<p>$years</p>\n\n\n",
            $filter->apply("<p>Before</p>\n\nyearsSince(2014)", $page, $manager),
        );
        self::assertTrue($parser->hasNativeMarkdown());
    }

    public function testMissingTwigFilterAfterGroupedBlocksKeepsItsOriginalPosition(): void
    {
        $filter = new Markdown($this->buildParser(new ArrayAdapter()));
        $page = new Page();
        $page->host = 'localhost';
        $factory = self::getContainer()->get(ContentPipelineFactory::class);
        $manager = new Manager(new ContentPipeline($factory, $factory->eventDispatcher, new FilterRegistry([]), $page, $factory->apps));

        $this->expectException(Exception::class);
        $this->expectExceptionMessageIsOrContains('Error in markdown block #3: "{{ 1 + 1 }}" — Filter `twig` not found');
        $filter->apply("## Title\n\n**Text**\n\n{{ 1 + 1 }}", $page, $manager);
    }

    public function testSingleBlockReusesTheExistingFragmentAndMixedBlocksKeepEscaping(): void
    {
        $pool = new ArrayAdapter();
        $parser = $this->buildParser($pool);
        $heading = $parser->transform('# Heading');
        $key = array_key_first($pool->getValues());
        self::assertIsString($key);
        $pool->save($pool->getItem($key)->set('cached'));
        self::assertSame("cached\n\n", $parser->transformBlocks([4 => '# Heading']));
        self::assertCount(1, $pool->getValues());
        self::assertSame(
            $heading."\n\n<p>A &quot;quote&quot;</p>\n\n\n",
            $parser->transformBlocks(['# Heading', 'A "quote"']),
        );
    }

    public function testMarkdownKeepsInlineAndBlockOutputDistinct(): void
    {
        $parser = $this->buildParser(new ArrayAdapter());

        self::assertSame("<p>Some <strong>bold</strong> text.</p>\n", $parser->transform('Some **bold** text.'));
        self::assertSame('Some <strong>bold</strong> text.', $parser->transformInline('Some **bold** text.'));
    }
}
