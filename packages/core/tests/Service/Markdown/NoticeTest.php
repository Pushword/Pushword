<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Service\Markdown;

use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Component\EntityFilter\Filter\Markdown;
use Pushword\Core\Content\ContentPipelineFactory;
use Pushword\Core\Entity\Page;
use Pushword\Core\Service\LinkProvider;
use Pushword\Core\Service\Markdown\MarkdownParser;
use Pushword\Core\Site\RequestContext;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Core\Template\TemplateResolver;
use Pushword\Core\Tests\Support\MarkdownCacheVersion;
use Pushword\Core\Twig\MediaExtension;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * Notices: `> [!label]` opens a blockquote rendered through the notice
 * component; anything else stays an ordinary blockquote.
 */
#[Group('integration')]
final class NoticeTest extends KernelTestCase
{
    private function getMarkdownParser(): MarkdownParser
    {
        self::bootKernel();

        return self::getContainer()->get(MarkdownParser::class);
    }

    public function testNoticesRenderWithTheCurrentThemeAcrossSharedCacheReads(): void
    {
        $container = self::getContainer();
        $twig = new Environment(new ArrayLoader([
            '@First/component/notice/note.html.twig' => '<aside>First {{ content|raw }}</aside>',
            '@Second/component/notice/note.html.twig' => '<aside>Second {{ content|raw }}</aside>',
        ]));
        $sites = new SiteRegistry([
            'first.test' => ['hosts' => ['first.test'], 'locale' => 'en', 'template' => '@First'],
            'second.test' => ['hosts' => ['second.test'], 'locale' => 'en', 'template' => '@Second'],
        ], new TemplateResolver($twig, new ArrayAdapter()), new ParameterBag());
        $sites->setRequestContext(new RequestContext($sites));

        $pool = new ArrayAdapter();
        $link = $container->get(LinkProvider::class);
        $media = $container->get(MediaExtension::class);
        $parser = new MarkdownParser($link, $media, $sites, $twig, $pool);
        $filter = new Markdown($parser);
        $page = new Page();
        $page->host = 'localhost.dev';
        $manager = $container->get(ContentPipelineFactory::class)->getLegacyManager($page);
        $notice = "> [!NOTE]\n> Info";
        $nested = ">>[!NOTE]\n>> Info";
        $body = "## Start\n\n**Intro**\n\n".$notice;

        foreach (['first.test' => 'First', 'second.test' => 'Second'] as $host => $label) {
            $sites->switchSite($host);
            self::assertStringContainsString('<aside>'.$label, $parser->transform($notice));
            self::assertStringContainsString("<blockquote>\n<aside>".$label, $parser->transformBlocks(['Intro', $nested]));
            $html = $filter->apply($body, $page, $manager);
            self::assertIsString($html);
            self::assertStringContainsString('<aside>'.$label, $html);
        }

        // Only the two ordinary blocks share a cache entry.
        self::assertCount(1, $pool->getValues());
        self::assertStringContainsString('<blockquote>', $parser->transform('> [!NOTE]without a separating space'));
        $parser->transformInline('> [!NOTE] inline');
        self::assertCount(3, $pool->getValues());

        $key = 'pw_md.'.hash('xxh3', MarkdownCacheVersion::get().'|'.$notice);
        $pool->save($pool->getItem($key)->set('Stale notice'));
        $ordinary = '**Intro**';
        $ordinaryKey = 'pw_md.'.hash('xxh3', MarkdownCacheVersion::get().'|'.$ordinary);
        $pool->save($pool->getItem($ordinaryKey)->set('<p><strong>Intro</strong></p>'));
        $native = new MarkdownParser($link, $media, $sites, $twig, $pool, nativeBinary: '/unused-native-renderer');
        self::assertSame([null, '<p><strong>Intro</strong></p>'], $native->renderNativeMany([$notice, $ordinary]));
        self::assertTrue($native->hasNativeMarkdown());
    }

    public function testLabelAndTitle(): void
    {
        $html = $this->getMarkdownParser()->transform("> [!warning] Version\n>\n> Last updated: August 2026.");

        self::assertStringContainsString('notice notice-warning', $html);
        self::assertStringContainsString('>Version</p>', $html);
        self::assertStringContainsString('<p>Last updated: August 2026.</p>', $html);
        self::assertStringNotContainsString('[!warning]', $html);
    }

    public function testLabelIsCaseInsensitive(): void
    {
        $html = $this->getMarkdownParser()->transform("> [!WARNING] Version\n> Last updated.");

        self::assertStringContainsString('notice notice-warning', $html);
    }

    public function testTitleFallsBackToTheLabel(): void
    {
        $html = $this->getMarkdownParser()->transform("> [!note]\n> Just a remark.");

        self::assertStringContainsString('>Note</p>', $html);
        self::assertStringContainsString('<p>Just a remark.</p>', $html);
    }

    public function testUnknownLabelKeepsItsOwnClass(): void
    {
        $html = $this->getMarkdownParser()->transform("> [!sponsored]\n> Paid content.");

        self::assertStringContainsString('notice notice-sponsored', $html);
        self::assertStringContainsString('>Sponsored</p>', $html);
    }

    public function testAttributesLineAboveTheNoticeApplies(): void
    {
        $html = $this->getMarkdownParser()->transform("{#disclosure .text-sm}\n> [!note] Titled\n> body");

        self::assertStringContainsString('id="disclosure"', $html);
        self::assertStringContainsString('text-sm', $html);
    }

    public function testBodyIsParsedAsMarkdown(): void
    {
        $html = $this->getMarkdownParser()->transform("> [!tip] Shortcuts\n>\n> - one\n> - two\n>\n> See [the docs](/docs).");

        self::assertStringContainsString('<li>one</li>', $html);
        self::assertStringContainsString('<a href="/docs">the docs</a>', $html);
    }

    public function testPlainBlockquoteIsUntouched(): void
    {
        $html = $this->getMarkdownParser()->transform('> Just a quote.');

        self::assertStringContainsString('<blockquote>', $html);
        self::assertStringNotContainsString('notice', $html);
    }

    public function testQuoteOpeningOnALinkedImageIsNotAMarker(): void
    {
        $html = $this->getMarkdownParser()->transform("> [![alt](missing.jpg)](/page)\n> A caption.");

        self::assertStringContainsString('<blockquote>', $html);
        self::assertStringNotContainsString('notice', $html);
    }

    public function testMarkerMustOpenTheQuote(): void
    {
        $html = $this->getMarkdownParser()->transform("> A quotation.\n> [!note] not a marker here");

        self::assertStringContainsString('<blockquote>', $html);
        self::assertStringNotContainsString('notice', $html);
    }

    public function testTitleWithoutASpaceIsNotAMarker(): void
    {
        $html = $this->getMarkdownParser()->transform("> [!note]Titled\n> body");

        self::assertStringContainsString('<blockquote>', $html);
        self::assertStringNotContainsString('notice', $html);
    }

    public function testTitleIsEscaped(): void
    {
        $html = $this->getMarkdownParser()->transform('> [!note] <script>alert(1)</script>');

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
    }

    public function testEscapedMarkerStaysLiteral(): void
    {
        $html = $this->getMarkdownParser()->transform("> \\[!NOTE]\n> Quoting the syntax.");

        self::assertStringContainsString('<blockquote>', $html);
        self::assertStringContainsString('[!NOTE]', $html);
    }

    public function testLabelOwningAComponentRendersThroughIt(): void
    {
        $html = $this->getMarkdownParser()->transform("> [!faq] Can luggage be carried?\n>\n> Wherever a road serves the night stop.");

        self::assertStringContainsString('https://schema.org/Question', $html);
        self::assertStringContainsString('<h3 itemprop="name">Can luggage be carried?</h3>', $html);
        self::assertStringContainsString('<p>Wherever a road serves the night stop.</p>', $html);
        self::assertStringNotContainsString('notice-faq', $html);
        self::assertStringNotContainsString('mainEntity', $html);
    }

    public function testQuestionCarriesItsMicrodata(): void
    {
        $html = $this->getMarkdownParser()->transform("> [!question] Can luggage be carried?\n>\n> Wherever a road serves the night stop.");

        self::assertStringContainsString('notice notice-question', $html);
        self::assertStringContainsString('itemtype="https://schema.org/Question"', $html);
        self::assertStringContainsString('itemprop="name">Can luggage be carried?</summary>', $html);
        self::assertStringContainsString('itemprop="acceptedAnswer" itemtype="https://schema.org/Answer"', $html);
        self::assertStringContainsString('<div itemprop="text"', $html);
        self::assertStringContainsString('<p>Wherever a road serves the night stop.</p>', $html);
    }

    /** Find-in-page and crawlers read the answer, so the fold never hides it. */
    public function testQuestionAnswerStaysInTheDomWhileFolded(): void
    {
        $html = $this->getMarkdownParser()->transform("> [!question] Folded?\n> The answer.");

        self::assertStringContainsString('<details', $html);
        self::assertStringNotContainsString('<details open', $html);
        self::assertStringContainsString('The answer.', $html);
    }

    /**
     * Without an `itemprop` the Question stays a top-level microdata item, which is
     * what makes it extractable on a page that is not a schema.org FAQPage.
     */
    public function testQuestionIsATopLevelMicrodataItem(): void
    {
        $html = $this->getMarkdownParser()->transform("> [!question] Extractable?\n> Yes.");

        self::assertStringNotContainsString('mainEntity', $html);
    }

    public function testQuestionTitleIsEscaped(): void
    {
        $html = $this->getMarkdownParser()->transform("> [!question] <script>alert(1)</script>\n> body");

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
    }

    public function testQuestionWithoutATitleFallsBackToTheLabel(): void
    {
        $html = $this->getMarkdownParser()->transform("> [!question]\n> Answered anyway.");

        self::assertStringContainsString('itemprop="name">Question</summary>', $html);
    }

    public function testQuestionTakesTheAnchorOfItsAttributesLine(): void
    {
        $html = $this->getMarkdownParser()->transform("> [!question] Can luggage be carried? {#carry-luggage .compact}\n> Yes.");

        self::assertStringContainsString('<details id="carry-luggage"', $html);
        self::assertStringContainsString('compact', $html);
    }

    public function testLabelWithoutAComponentFallsBackToTheGenericNotice(): void
    {
        $html = $this->getMarkdownParser()->transform("> [!faqq] Typo in the label\n> body");

        self::assertStringContainsString('notice notice-faqq', $html);
    }

    public function testAttributesOtherThanIdAndClassReachTheComponent(): void
    {
        $html = $this->getMarkdownParser()->transform("{#luggage .compact tag=\"h2\"}\n> [!faq] Can luggage be carried?\n> Yes.");

        self::assertStringContainsString('<h2 itemprop="name" id="luggage">', $html);
        self::assertStringContainsString('class="faq compact"', $html);
    }

    public function testAttributesClosingTheMarkerLineApply(): void
    {
        $html = $this->getMarkdownParser()->transform("> [!faq] Can luggage be carried? {#luggage}\n> Yes.");

        self::assertStringContainsString('<h3 itemprop="name" id="luggage">Can luggage be carried?</h3>', $html);
        self::assertStringNotContainsString('{#luggage}', $html);
    }

    public function testBothAttributeFormsCombine(): void
    {
        $html = $this->getMarkdownParser()->transform("{#luggage}\n> [!faq] Can luggage be carried? {.compact tag=\"h2\"}\n> Yes.");

        self::assertStringContainsString('<h2 itemprop="name" id="luggage">', $html);
        self::assertStringContainsString('class="faq compact"', $html);
    }

    public function testAMarkerLineCarryingOnlyAttributesKeepsTheLabelAsTitle(): void
    {
        $html = $this->getMarkdownParser()->transform("> [!note] {#anchor}\n> body");

        self::assertStringContainsString('id="anchor"', $html);
        self::assertStringContainsString('>Note</p>', $html);
    }

    public function testATwigCommentClosingTheTitleIsNotReadAsAttributes(): void
    {
        $html = $this->getMarkdownParser()->transform("> [!note] Titled {# a comment #}\n> body");

        self::assertStringContainsString('>Titled {# a comment #}</p>', $html);
    }

    public function testATitleEndingOnBracesThatAreNotAttributesStaysLiteral(): void
    {
        $html = $this->getMarkdownParser()->transform("> [!note] Reading {some placeholder}\n> body");

        self::assertStringContainsString('>Reading {some placeholder}</p>', $html);
    }

    public function testInlineConverterNeverBuildsANotice(): void
    {
        $html = $this->getMarkdownParser()->transformInline('> [!warning] Version');

        self::assertStringNotContainsString('notice', $html);
    }
}
