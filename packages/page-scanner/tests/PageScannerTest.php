<?php

declare(strict_types=1);

namespace Pushword\PageScanner;

use DateTime;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Entity\Page;
use Pushword\Core\Service\Markdown\BrokenImageComment;
use Pushword\Core\Site\RequestContext;
use Pushword\PageScanner\Scanner\BrokenImageScanner;
use Pushword\PageScanner\Scanner\PageScannerService;
use Pushword\PageScanner\Scanner\ScanErrorCode;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[Group('integration')]
final class PageScannerTest extends KernelTestCase
{
    public function testIt(): void
    {
        self::bootKernel();

        /** @var PageScannerService $scanner */
        $scanner = self::getContainer()->get(PageScannerService::class);

        $errors = $scanner->scan($this->getPage());

        self::assertTrue(\is_array($errors) || $errors); // TODO @phpstan-ignore-line
    }

    public function testScanUsesOnlyTheCurrentListingsPagination(): void
    {
        $scanner = self::getContainer()->get(PageScannerService::class);
        $scanner->linkedDocsScanner->enableCollectMode();
        $context = self::getContainer()->get(RequestContext::class);
        $context->currentSite->setStatic(true);
        $context->setPager('stale', 8);
        $context->registerPagination(20);
        $page = $this->getPage();
        $page->host = 'localhost.dev';
        $page->slug = 'scan-list';
        $page->mainContent = '{% set list = paginate(["A","B","C"], 1) %}{{ pager(list) }}'
            .'<a href="https://localhost.dev/scan-list/3">Last</a>'
            .'<a href="/scan-list/4">Too far</a><a href="/scan-list/1">Alias</a>'
            .'<a href="/scan-list/+2">Signed</a><a href="/scan-list/02">Padded</a>'
            .'<a href="https://pushword.piedweb.com/scan-list/3">Other host</a>'
            .'<a href="/elsewhere/2">Other</a>';
        $errors = $scanner->scan($page);
        self::assertSame(1, $context->currentPager);
        self::assertSame('scan-list', $context->currentSlug);
        self::assertSame(3, $context->lastPager);
        self::assertIsArray($errors);
        $messages = implode("\n", array_column($errors, 'message'));
        self::assertStringNotContainsString('/scan-list/2', $messages);
        self::assertStringNotContainsString('localhost.dev/scan-list/3', $messages);
        foreach (['/scan-list/4', '/scan-list/1', '/scan-list/+2', '/scan-list/02', 'pushword.piedweb.com/scan-list/3', '/elsewhere/2'] as $invalid) {
            self::assertStringContainsString($invalid, $messages);
        }

        $plain = $this->getPage();
        $plain->host = $page->host;
        $plain->slug = 'plain';
        $plain->mainContent = '<a href="/plain/2">Missing</a>';
        $errors = $scanner->scan($plain);
        self::assertNull($context->lastPager);
        self::assertIsArray($errors);
        self::assertStringContainsString('/plain/2', implode("\n", array_column($errors, 'message')));
    }

    public function testAPageIsRenderedWithoutTheLinksOfThePreviousOne(): void
    {
        $scanner = self::getContainer()->get(PageScannerService::class);
        self::getContainer()->get(RequestContext::class)->currentSite->setStatic(true);

        $previous = $this->getPage();
        $previous->host = 'localhost.dev';
        $previous->slug = 'links-the-kitchen-sink';
        $previous->mainContent = '[Kitchen sink](/kitchen-sink)';

        // The registry pages_list(excludeAlreadyLinked: true) reads to drop a page.
        $page = $this->getPage();
        $page->host = 'localhost.dev';
        $page->slug = 'lists-the-kitchen-sink';
        $page->mainContent = "{% if is_slug_linked('kitchen-sink') %}<a href='/dropped'>Dropped</a>{% else %}<a href='/listed'>Listed</a>{% endif %}";

        $scanner->scan($previous);
        $errors = $scanner->scan($page);

        self::assertIsArray($errors);
        $messages = array_column($errors, 'message');
        self::assertContains('<code>/listed</code> not found', $messages);
        self::assertNotContains('<code>/dropped</code> not found', $messages);
    }

    public function testACaptionDoesNotReachTheNextPage(): void
    {
        $scanner = self::getContainer()->get(PageScannerService::class);
        self::getContainer()->get(RequestContext::class)->currentSite->setStatic(true);

        $previous = $this->getPage();
        $previous->host = 'localhost.dev';
        $previous->mainContent = "{{ media_from_string('1.jpg', 'Caption')|length }}";

        $page = $this->getPage();
        $page->host = 'localhost.dev';
        $page->mainContent = "{% if media_from_string('1.jpg').alt == 'Caption' %}<a href='/leaked'>Leaked</a>{% else %}<a href='/own-alt'>Own alt</a>{% endif %}";

        $scanner->scan($previous);
        $errors = $scanner->scan($page);

        self::assertIsArray($errors);
        $messages = array_column($errors, 'message');
        self::assertContains('<code>/own-alt</code> not found', $messages);
        self::assertNotContains('<code>/leaked</code> not found', $messages);
    }

    public function testARedirectionIsReportedInItsOwnLanguage(): void
    {
        $scanner = self::getContainer()->get(PageScannerService::class);
        $previous = $this->getPage();
        $previous->host = 'localhost.dev';
        $previous->locale = 'fr';

        $redirection = $this->getPage();
        $redirection->host = 'localhost.dev';
        $redirection->locale = 'en';
        $redirection->mainContent = 'Location: /nowhere-to-be-found';

        $scanner->scan($previous);
        $errors = $scanner->scan($redirection);

        self::assertIsArray($errors);
        self::assertSame(['<code>/nowhere-to-be-found</code> not found'], array_column($errors, 'message'));
    }

    public function testTwoPageHomepageAcceptsItsPagerOnlyWhenRendered(): void
    {
        $scanner = self::getContainer()->get(PageScannerService::class)->linkedDocsScanner;
        $homepage = $this->getPage();
        $homepage->host = 'localhost.dev';
        $html = '<a href="/2">Next</a>';

        self::assertSame([], $scanner->scan($homepage, $html, lastPager: 2));
        $errors = $scanner->scan($homepage, $html);
        self::assertSame([ScanErrorCode::LinkNotFound->value], array_column($errors, 'code'));
    }

    public function testBrokenImageIsReported(): void
    {
        self::bootKernel();

        /** @var BrokenImageScanner $scanner */
        $scanner = self::getContainer()->get(BrokenImageScanner::class);

        // The renderer degrades an unresolvable body image to this marker (see
        // MarkdownExtensionTest::testBrokenBodyImageDegradesToComment); the scanner
        // surfaces it from the rendered page HTML.
        $pageHtml = '<p>'.BrokenImageComment::for('does-not-exist-broken.jpg').'</p>';

        $errors = $scanner->scan($this->getPage(), $pageHtml);

        self::assertNotEmpty(
            array_filter($errors, static fn (array $error): bool => str_contains($error['message'], 'does-not-exist-broken.jpg')),
            'A broken body image must surface as a scan error.',
        );
        self::assertSame(ScanErrorCode::ImageNotFound->value, $errors[0]['code']);
    }

    /**
     * A page that throws on render is the one finding this service raises itself,
     * rather than collecting from a scanner.
     */
    public function testAPageThatCannotRenderIsReportedAsARenderError(): void
    {
        self::bootKernel();

        /** @var PageScannerService $scanner */
        $scanner = self::getContainer()->get(PageScannerService::class);

        $page = $this->getPage();
        $page->host = 'localhost.dev';
        $page->metaRobots = 'noindex';
        $page->template = 'page/no-such-template.html.twig';

        $errors = $scanner->scan($page);

        self::assertIsArray($errors);
        self::assertSame(ScanErrorCode::RenderError->value, $errors[0]['code']);
        self::assertSame([
            'id' => 0,
            'slug' => 'homepage',
            'h1' => 'Welcome to Pushword !',
            'metaRobots' => 'noindex',
            'host' => 'localhost.dev',
        ], $errors[0]['page']);
    }

    /**
     * Read from the content, not the rendered HTML — a page that renders nothing
     * has no HTML to carry the directive that silences exactly that failure.
     */
    public function testAPageSilencesItsOwnRenderError(): void
    {
        self::bootKernel();

        /** @var PageScannerService $scanner */
        $scanner = self::getContainer()->get(PageScannerService::class);

        $page = $this->getPage();
        $page->template = 'page/no-such-template.html.twig';
        $page->mainContent = '<!-- page-scanner-ignore: render-error -->';

        self::assertTrue($scanner->scan($page));
    }

    public function getPage(): Page
    {
        $page = new Page();
        $page->h1 = 'Welcome to Pushword !';
        $page->slug = 'homepage';
        $page->locale = 'en';
        $page->createdAt = new DateTime('2 days ago');
        $page->mainContent = '...';

        return $page;
    }
}
