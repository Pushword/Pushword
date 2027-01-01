<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Rust;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Pushword\Core\Component\EntityFilter\Filter\Markdown;
use Pushword\Core\Content\ContentPipelineFactory;
use Pushword\Core\Entity\Page;
use Pushword\Core\Event\PushwordEvents;
use Pushword\Core\Service\LinkProvider;
use Pushword\Core\Service\Markdown\MarkdownParser;
use Pushword\Core\Site\SiteConfig;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Core\Tests\Support\HtmlEquivalence;
use Pushword\Core\Tests\Support\MarkdownCacheVersion;
use Pushword\Core\Twig\MediaExtension;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Twig\Environment;

final class NativeMarkdownRendererTest extends KernelTestCase
{
    private const string BINARY = __DIR__.'/../target/release/pushword-content-analyzer';

    private function parser(?string $binary = null, ?ArrayAdapter $cache = null, ?LoggerInterface $logger = null): MarkdownParser
    {
        $container = self::getContainer();

        return new MarkdownParser(
            $container->get(LinkProvider::class),
            $container->get(MediaExtension::class),
            $container->get(SiteRegistry::class),
            $container->get(Environment::class),
            $cache,
            nativeBinary: $binary,
            logger: $logger ?? new NullLogger(),
        );
    }

    public function testBatchPreservesOrderAndDeclinesSiteFeatures(): void
    {
        self::bootKernel();
        $sites = self::getContainer()->get(SiteRegistry::class);
        $sites->switchSite('localhost.dev');

        $parser = $this->parser(self::BINARY);
        self::assertSame([], $parser->renderNativeMany([]));
        self::assertTrue($parser->hasNativeMarkdown());

        $sources = [
            'First **bold** paragraph.',
            '#[private](/path)',
            '#[*Café*](https://example.com/café){.button target="_blank"}',
            'A [normal link](/path).',
            '![alt](/image.jpg)',
            '> [!note] Notice',
            'Call 01 23 45 67 89',
            'Call +33 1 23 45 67 89',
            'Call +39 0165 84 40 80 or 01 23 45 67 89',
            "Call +39 0165 84 40 80\n01 23 45 67 89",
            'Call 01&nbsp;23&nbsp;45&nbsp;67&nbsp;89',
            "Call 01\u{a0}23\u{a0}45\u{a0}67\u{a0}89",
            'contact@example.com',
            'Before <span>contact@example.com</span> after',
            'date(Y)',
        ];
        $result = $parser->renderNativeMany($sources);
        $php = $this->parser();
        foreach ($sources as $index => $source) {
            if (null !== $result[$index]) {
                self::assertSame(HtmlEquivalence::structure($php->transform($source)), HtmlEquivalence::structure($result[$index]), $source);
            }
        }

        self::assertSame([false, false, false, false, true, true, false, false, false, false, false, true, false, false, false], array_map(static fn (?string $html): bool => null === $html, $result));
        $parser->reset();
    }

    public function testDateShortcodesUsePhpValuesAndDeclineAmbiguousSyntax(): void
    {
        self::bootKernel();
        self::getContainer()->get(SiteRegistry::class)->switchSite('localhost.dev');
        $native = $this->parser(self::BINARY);
        $php = $this->parser();
        $sources = [
            'Copyright date(Y) / date(Y+1) / date(Y-1)',
            'Seasons date(S) and date(W)',
            'Today date(M), date(B), date(A), date(e)',
            'Quoted date("%Y") and unknown date(Q)',
            '[Article date(Y)](/archive)',
            '[Article date(Y)](/archive/date(Y))',
            '`date(Y)` and date(Y)',
            '<span title="date(Y)">date(Y)</span>',
            '\\date(Y)',
        ];

        $results = $native->renderNativeMany($sources);
        foreach ($sources as $index => $source) {
            if (null !== $results[$index]) {
                self::assertSame(HtmlEquivalence::structure($php->transform($source)), HtmlEquivalence::structure($results[$index]), $source);
            }
        }

        self::assertSame([false, false, false, false, false, true, false, true, true], array_map(static fn (?string $html): bool => null === $html, $results));
        $native->reset();
    }

    public function testYearsSinceShortcodesFallBackToPhp(): void
    {
        self::bootKernel();
        self::getContainer()->get(SiteRegistry::class)->switchSite('localhost.dev');
        $native = $this->parser(self::BINARY);
        $sources = ['yearsSince(2014) years', 'Plain paragraph.', 'yearsSince(2014-01-01) years'];

        self::assertSame([null, "<p>Plain paragraph.</p>\n", null], $native->renderNativeMany($sources));
        foreach ([$sources[0], $sources[2]] as $source) {
            self::assertSame('<p>'.((int) date('Y') - 2014).' years</p>', trim($native->transform($source)));
        }

        $native->reset();
    }

    public function testPhoneLocaleUsesDistinctNativeCacheEntries(): void
    {
        self::bootKernel();
        $sites = self::getContainer()->get(SiteRegistry::class);
        $page = new Page();
        $page->host = 'localhost.dev';

        $sites->switchSite($page);
        $pool = new ArrayAdapter();
        $native = $this->parser(self::BINARY, $pool);
        $php = $this->parser();
        $source = 'Call +33 1 23 45 67 89';

        $page->locale = 'fr';
        $french = $native->renderNativeMany([$source]);
        self::assertSame([$php->transform($source)], $french);

        $page->locale = 'en';
        $english = $native->renderNativeMany([$source]);
        self::assertSame([$php->transform($source)], $english);
        self::assertNotSame($french, $english);
        foreach (['fr', 'en'] as $locale) {
            self::assertTrue($pool->getItem('pw_mdn6.'.hash('xxh3', MarkdownCacheVersion::get().'a1l'.$locale.'|'.$source))->isHit());
        }

        $native->reset();
    }

    public function testResetKeepsTheWorkerAndUsesTheNextPageLocale(): void
    {
        self::bootKernel();
        $sites = self::getContainer()->get(SiteRegistry::class);
        $filesystem = new Filesystem();
        $launcher = $filesystem->tempnam(sys_get_temp_dir(), 'pushword-markdown-');
        $launches = $launcher.'.launches';

        try {
            $filesystem->dumpFile(
                $launcher,
                "#!/bin/sh\nprintf . >> ".escapeshellarg($launches)."\nexec ".escapeshellarg(self::BINARY)."\n",
            );
            $filesystem->chmod($launcher, 0o700);
            $native = $this->parser($launcher);
            $php = $this->parser();
            $source = 'Call +33 1 23 45 67 89';

            $page = new Page();
            $page->host = 'localhost.dev';
            $page->locale = 'fr';
            $sites->switchSite($page);
            $french = $native->renderNativeMany([$source]);
            self::assertSame([$php->transform($source)], $french);

            $native->reset();
            $nextPage = clone $page;
            $nextPage->locale = 'en';
            $sites->switchSite($nextPage);
            $english = $native->renderNativeMany([$source]);
            self::assertSame([$php->transform($source)], $english);
            self::assertNotSame($french, $english);
            self::assertSame('.', file_get_contents($launches));
        } finally {
            $filesystem->remove([$launcher, $launches]);
        }
    }

    public function testSharedMarkdownCorpusUsesNativeOnlyForExactResults(): void
    {
        self::bootKernel();
        $sites = self::getContainer()->get(SiteRegistry::class);
        $sites->switchSite('localhost.dev');

        $json = file_get_contents(__DIR__.'/markdown.json');
        self::assertIsString($json);
        $cases = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($cases);
        $groups = [];
        foreach ($cases as $case) {
            self::assertIsArray($case);
            self::assertIsString($case['name']);
            self::assertIsString($case['markdown']);
            self::assertIsString($case['pre_class']);
            $groups[$case['pre_class']][] = $case;
        }

        $parser = $this->parser(self::BINARY);
        $php = $this->parser();
        $accepted = 0;
        $declined = 0;
        $original = $sites->get()->getStr(SiteConfig::FENCED_CODE_PRE_CLASS);
        foreach ($groups as $preClass => $group) {
            $sites->get()->setCustomProperty(SiteConfig::FENCED_CODE_PRE_CLASS, $preClass);
            $sources = array_column($group, 'markdown');
            $result = $parser->renderNativeMany($sources);
            foreach ($group as $index => $case) {
                if (null === $result[$index]) {
                    ++$declined;

                    continue;
                }

                self::assertSame($php->transform($sources[$index]), $result[$index], $case['name']);
                ++$accepted;
            }
        }

        $sites->get()->setCustomProperty(SiteConfig::FENCED_CODE_PRE_CLASS, $original);
        self::assertGreaterThan(0, $accepted);
        self::assertGreaterThan(0, $declined);
        $parser->reset();
    }

    public function testDocsExportRegressionCasesMatchPhpOrDecline(): void
    {
        self::bootKernel();
        self::getContainer()->get(SiteRegistry::class)->switchSite('localhost.dev');

        $sources = [
            'namespaced class in list code' => '- **Events:** See `'.PushwordEvents::class.'`.',
            'wrapped link label in list' => "- The [ELTS\n  price](/pricing) increased.",
            'separate code spans with braces' => 'A `collection` of `{name, type}` values.',
            'table with code braces' => "| Key | Value |\n|---|---|\n| `source` | `{host}/{slug}` |",
            'indented closing fence' => "```bash\n  echo hello\n  ```",
            'paragraph before a fence' => "**Before:**\n```twig\n<div class=\"example\">\n```",
            'numbered item with a fence' => "5. **Unlock**: Release the lock\n   ```bash\n   echo hello\n   ```",
            'fence closed with more backticks' => "```twig\n{{ example }}\n````",
            'fenced item among numbered items' => "1. Check spam\n2. Configure mailer\n   ```bash\n   MAILER_DSN=smtp://example.com\n   ```\n3. Check logs",
            'indented paragraph continuation' => "A sentence\n   continued here.",
            'heading containing only code' => '### `media/index.html.twig`',
            'ordered list with child bullets' => "1. **Step 1**: Begin\n2. **Step 2**: Choose\n   - Yes\n   - No",
            'task list with a continued item' => "- [ ] First\n      Continued\n- [ ] Second",
        ];
        $declines = ['table with code braces', 'paragraph before a fence'];
        $native = $this->parser(self::BINARY);
        $php = $this->parser();
        $results = $native->renderNativeMany(array_values($sources));

        foreach (array_keys($sources) as $index => $name) {
            if (\in_array($name, $declines, true)) {
                self::assertNull($results[$index], $name);
            } else {
                self::assertSame($php->transform($sources[$name]), $results[$index], $name);
            }
        }

        $native->reset();
    }

    public function testTempestEdgeCasesMatchPhpNatively(): void
    {
        self::bootKernel();
        self::getContainer()->get(SiteRegistry::class)->switchSite('localhost.dev');

        $sources = [
            'link title takes precedence over a title attribute' => '[link](/docs "original"){title="override"}',
            'several attributes on links in a sentence' => '[twitter](/twitter){rel="encrypt" class="0"} and [mail](mailto:contact@piedweb.com){rel="encrypt" class="ninja"}',
            'several link classes retain their source position' => '[link](/docs){.first rel="external" class="middle" .last}',
            'link class and id retain their source position' => '[link](/docs){#docs .button}',
            'obfuscated link with target and class' => '#[Farm](https://example.com/){target="\_blank" class="0"}',
            'obfuscated link destination takes precedence over href' => '#[Farm](/real){href="/wrong" id="farm"}',
            'obfuscated angle link with attributes' => '#[Stay](<https://example.com/form?start=2025—05—01&room=Dorm(s)>){target="\_blank" class="0"}',
            'bold line ending with a multi-attribute link' => '**- Website: [example.com](http://www.example.com/){rel="encrypt" target="\_blank" class="0"}**',
            'link attributes inside parentheses in a list' => '- Address ([map](https://maps.example.com/x){rel="encrypt" class="0"})',
            'class zero is kept' => '[week-end](/week-end){class="0"}',
            'class zero among other classes' => '[week-end](/week-end){.a class="0 b"}',
            'class starting with a digit' => '[week-end](/week-end){class="1abc"}',
            'class starting with an accent' => '[week-end](/week-end){class="é"}',
            'obfuscated link with classes starting outside letters' => '#[Farm](https://example.com/){class="0 1abc é"}',
            'class zero on the line before a heading' => "{class=\"0\"}\n## Week-end",
            'class zero on the same line as its paragraph' => '{class="0"} Un week-end.',
            'empty link followed by attributes' => '[](/trail){class="0"}The trail is open.',
            'event handler is dropped' => '[link](/docs){OnClick="bad" data-safe="yes"}',
            'link destination takes precedence over href' => '[link](/docs){href="wrong" id="ok"}',
            'table row without its closing pipe' => "| Tool | Audience |\n| --- | --- |\n| [One](https://example.com/) | Everyone\n| [Two](https://example.org/) | Members |",
            'two tables with rows without closing pipes' => "| A | B |\n| --- | --- |\n| one | two\n\nBetween.\n\n| C | D |\n| --- | --- |\n| three | four",
            'ordered list with star children' => "1. First\n2. Second:\n   * Child one\n   * Child two\n3. Third",
            'ordered list with plus children' => "1. First\n2. Second:\n   + Child one\n   + Child two\n3. Third",
            'ordered list with mixed child bullets' => "1. Parent\n   - First\n   * Second",
            'triple emphasis around a leading dash' => '***- First.- Second.***',
            'triple emphasis glued after punctuation, with a link' => 'Follow it?***Our answer, [a trail](/trail).***',
            'triple emphasis in list items' => "- ***Bring a map.***\n- ***Join a [club](/club).***",
            'bold arrows before an empty link' => '**>> Dossier : [Préparation](/dossier){class="0"}** [](/dossier)',
            'spaced triple stars after a hotel rating stay literal' => "- Le confort des hôtels 3*** et 4****\n- La gastronomie sarde",
        ];
        $native = $this->parser(self::BINARY);
        $php = $this->parser();
        $results = $native->renderNativeMany(array_values($sources));

        foreach (array_keys($sources) as $index => $name) {
            self::assertSame($php->transform($sources[$name]), $results[$index], $name);
        }

        $native->reset();
    }

    public function testBlockAttributesMatchPhpOrDecline(): void
    {
        self::bootKernel();
        $sites = self::getContainer()->get(SiteRegistry::class);
        $sites->switchSite('localhost.dev');

        $rendered = [
            'under a fence' => "```php\ncode\n```\n{.b}",
            'under a fence without a language' => "```\ncode\n```\n{class=\"b c\"}",
            'under a tilde fence' => "~~~language-js\ncode\n~~~\n{.b}",
            'under a fence, before a paragraph' => "```\ncode\n```\n{.b}\n\nText",
            'between a fence and its paragraph' => "```\ncode\n```\n{.b}\nText",
            'above a paragraph' => "{class=\"b\"}\nText",
            'above a list' => "{class=\"b\"}\n- One\n- Two",
            'opening a list item' => "- {class=\"b\"} One\n- Two",
            'braces that are not attributes' => 'A {brace}, {} and {# note #}.',
        ];
        $declined = [
            'above a fence' => "{.b}\n```php\ncode\n```",
            'above and under a fence' => "{.b}\n```php\ncode\n```\n{.c}",
            'above a table' => "{.b}\n| A | B |\n|---|---|\n| 1 | 2 |",
            'above a quote' => "{.b}\n> Quote",
            'above a heading with its own id' => "{#a}\n## Title {#b}",
            'glued to a word' => 'Text{.b}',
            'inside a line' => 'Text {.b} here.',
            'under a paragraph' => "Text\n{.b}",
            'under a list, after a blank line' => "- One\n\n{.b}",
            'ending a list item' => '- One {.b}',
            'opening a loose list item' => "- {.b} One\n\n- Two",
            'alone in a list item' => '- {.b}',
            'opening a task' => '- [ ] {.b} One',
            'under a fence in a list item' => "1. One\n   ```\n   code\n   ```\n   {.b}",
            'under indented code' => "    code\n{.b}",
            'two lines under a fence' => "```\ncode\n```\n{.b}\n{.c}",
            'boolean' => "{hidden=true}\nText",
            'with a colon' => "{:.b}\nText",
            'closed on the next line' => "Text {.b\n#c}",
        ];
        $native = $this->parser(self::BINARY);
        $php = $this->parser();

        self::assertSame(array_map($php->transform(...), array_values($rendered)), $native->renderNativeMany(array_values($rendered)));
        self::assertSame(
            array_fill_keys(array_keys($declined), null),
            array_combine(array_keys($declined), $native->renderNativeMany(array_values($declined))),
        );
        $native->reset();
    }

    public function testPipeTablesAndDashRuleMatchPhpBytes(): void
    {
        self::bootKernel();
        self::getContainer()->get(SiteRegistry::class)->switchSite('localhost.dev');
        $native = $this->parser(self::BINARY);
        $php = $this->parser();
        $sources = [
            "| Name | Price |\n| --- | --- |\n| Map | 20 € |",
            "| Name | Price |\n| --- | ---: |\n| Map | 20 € |",
            "With transfers\n| Date | -> | Cost |\n| --- | --- | --- |\n| June | July | 160 € |",
            '---',
        ];

        self::assertSame(array_map($php->transform(...), $sources), $native->renderNativeMany($sources));
    }

    public function testAmbiguousTempestSyntaxFallsBackToPhp(): void
    {
        self::bootKernel();
        self::getContainer()->get(SiteRegistry::class)->switchSite('localhost.dev');
        $native = $this->parser(self::BINARY);
        $sources = [
            '#[See the route](/route "Route description")',
            "The climb*: 300 m per hour.  \n*Bring water.",
            'Stay at a 3*- or 4*-hotel.',
            "Equipment  \n    - A backpack",
            '[See the map](/map?position=0.123456789,2)',
            "| Two | columns |\n| --- |\n| A | B |",
            "| Name | Price |\n| --- | --- |\n| Map | 20 €\n\n<table>\n<tr><td>Keep newlines</td></tr>\n</table>",
            "*  One\n *  Indented\n*  Last",
            '&copy; &amp; &#x1F980;',
            '[Link](/docs){#docs target="_blank"}',
            'A `class="notice"` example.',
        ];

        self::assertSame(array_fill(0, \count($sources), null), $native->renderNativeMany($sources));
        self::assertTrue($native->hasNativeMarkdown());
    }

    public function testNativeBatchUsesExistingMarkdownCache(): void
    {
        self::bootKernel();
        self::getContainer()->get(SiteRegistry::class)->switchSite('localhost.dev');
        $pool = new ArrayAdapter();
        $parser = $this->parser(self::BINARY, $pool);
        $source = 'A **cached** paragraph.';
        $expected = $this->parser()->transform($source);
        self::assertSame([$expected], $parser->renderNativeMany([$source]));

        $declined = "| Key | Value |\n|---|---|\n| `source` | `{host}/{slug}` |";
        $declinedHash = hash('xxh3', MarkdownCacheVersion::get().'|'.$declined);
        $oldItem = $pool->getItem('pw_mdn5.'.$declinedHash);
        $oldItem->set('OLD INCORRECT HTML');

        $pool->save($oldItem);
        self::assertSame([null], $parser->renderNativeMany([$declined]));
        self::assertFalse($pool->getItem('pw_mdn6.'.$declinedHash)->isHit());

        $hash = hash('xxh3', MarkdownCacheVersion::get().'|'.$source);
        $key = 'pw_mdn6.'.$hash;
        $item = $pool->getItem($key);
        self::assertTrue($item->isHit());
        self::assertSame($expected, $item->get());
        $pool->save($item->set(['Invalid cached value']));
        self::assertSame([$expected], $parser->renderNativeMany([$source]));

        $item->set('FROM CACHE');
        $pool->save($item);
        self::assertSame(['FROM CACHE'], $parser->renderNativeMany([$source]));
        self::assertSame($expected, $this->parser(cache: $pool)->transform($source));
        $pool->save($pool->getItem('pw_md.'.$hash)->set('FROM PHP CACHE'));
        self::assertSame(['FROM PHP CACHE'], $parser->renderNativeMany([$source]));
        $parser->reset();
    }

    public function testMissingWorkerFallsBackAndCanReset(): void
    {
        self::bootKernel();
        self::getContainer()->get(SiteRegistry::class)->switchSite('localhost.dev');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');
        $parser = $this->parser(__DIR__.'/missing-worker', logger: $logger);
        self::assertSame([null, null], $parser->renderNativeMany(['First', 'Second']));
        self::assertFalse($parser->hasNativeMarkdown());
        self::assertSame([null], $parser->renderNativeMany(['Third']));
        $parser->reset();
        self::assertTrue($parser->hasNativeMarkdown());
    }

    public function testMarkdownWorkerRejectsInvalidDocuments(): void
    {
        foreach ([
            ['markdown' => null, 'fenced_code_pre_class' => ''],
            ['markdown' => 'Text'],
            ['markdown' => 'Text', 'fenced_code_pre_class' => '', 'unexpected' => true],
        ] as $document) {
            $frame = json_encode(['version' => 1, 'id' => 1, 'operation' => 'render_markdown', 'documents' => [$document]], \JSON_THROW_ON_ERROR)."\n";
            $process = new Process([self::BINARY], input: $frame);
            $process->run();
            self::assertFalse($process->isSuccessful());
            self::assertSame('', $process->getOutput());
        }
    }

    public function testOlderWorkerRequestsDeclineContactMarkup(): void
    {
        $documents = array_map(static fn (string $source): array => [
            'markdown' => $source,
            'fenced_code_pre_class' => '',
        ], ['contact@example.com', 'Call 01 23 45 67 89', '#[private](/path)', 'Plain text']);
        $frame = json_encode(['version' => 1, 'id' => 1, 'operation' => 'render_markdown', 'documents' => $documents], \JSON_THROW_ON_ERROR)."\n";
        $process = new Process([self::BINARY], input: $frame);
        $process->mustRun();

        $response = json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($response);

        self::assertSame([null, null, null, "<p>Plain text</p>\n"], $response['documents']);
    }

    public function testFilterBatchesAndMatchesPhpForMixedContent(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->get(SiteRegistry::class)->switchSite('localhost.dev');
        $page = new Page();
        $page->host = 'localhost.dev';

        $manager = $container->get(ContentPipelineFactory::class)->getLegacyManager($page);
        $source = "## A title\n\nA **bold** paragraph.\n\n#[private](/path)\n\n![alt](/missing.jpg)\n\n> [!note] Notice\n\nA [normal link](/path).";
        $php = new Markdown($this->parser());
        $pool = new ArrayAdapter();
        $nativeParser = $this->parser(self::BINARY, $pool);
        $linkProvider = $container->get(LinkProvider::class);
        self::assertTrue($linkProvider->canRenderObfuscatedMarkdownLinkNatively());
        $native = new Markdown($nativeParser, $linkProvider);

        self::assertSame($php->apply($source, $page, $manager), $native->apply($source, $page, $manager));
        self::assertTrue($pool->getItem('pw_mdn6.'.hash('xxh3', MarkdownCacheVersion::get().'|A **bold** paragraph.'))->isHit());
        $nativeParser->reset();
    }

    public function testFilterMatchesPhpForSameLineAttributes(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->get(SiteRegistry::class)->switchSite('localhost.dev');
        $page = new Page();
        $page->host = 'localhost.dev';

        $manager = $container->get(ContentPipelineFactory::class)->getLegacyManager($page);
        $source = "{#more .note} Details.\n\n{#café} Café.\n\n{.x}\n{.a} Stacked.\n\n{.a} Ordered {.b}\n\n> {.a} Quoted\n\n\\{.a} Escaped\n\n{.1abc} Literal\n\n```php\ncode\n```\n{.hl}";
        $pool = new ArrayAdapter();
        $native = new Markdown($this->parser(self::BINARY, $pool), $container->get(LinkProvider::class))->apply($source, $page, $manager);

        self::assertSame(new Markdown($this->parser())->apply($source, $page, $manager), $native);
        self::assertIsString($native);
        self::assertStringContainsString('<p class="note" id="more">Details.</p>', $native);
        self::assertStringContainsString('<p class="x a">Stacked.</p>', $native);
        self::assertStringContainsString('<code class="hl language-php">', $native);
        self::assertTrue($pool->getItem('pw_mdn6.'.hash('xxh3', MarkdownCacheVersion::get().'|{#more .note} Details.'))->isHit());
    }

    public function testFilterUsesPhpWhenWorkerIsUnavailable(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->get(SiteRegistry::class)->switchSite('localhost.dev');
        $page = new Page();
        $page->host = 'localhost.dev';

        $manager = $container->get(ContentPipelineFactory::class)->getLegacyManager($page);
        $source = "## Title\n\nA **paragraph**.";
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');
        $parser = $this->parser(__DIR__.'/missing-worker', logger: $logger);

        self::assertSame(new Markdown($this->parser())->apply($source, $page, $manager), new Markdown($parser)->apply($source, $page, $manager));
        self::assertFalse($parser->hasNativeMarkdown());
    }
}
