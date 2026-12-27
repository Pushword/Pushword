<?php

declare(strict_types=1);

namespace Pushword\Admin\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Pushword\Core\Entity\EntityClassRegistry;
use Pushword\Core\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\Request;

/** The admin is told in words, those of the language chosen on the account. */
#[Group('integration')]
final class AdminWordsTest extends WebTestCase
{
    private const string EMAIL = 'admin-words@example.tld';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
    }

    protected function tearDown(): void
    {
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        foreach ($em->getRepository(EntityClassRegistry::getUserClass())->findBy(['email' => self::EMAIL]) as $user) {
            $em->remove($user);
        }

        $em->flush();

        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function screens(): iterable
    {
        foreach (['page', 'media', 'user', 'notification', 'snippet', 'conversation', 'social-post', 'newsletter/campaign', 'newsletter/contact', 'newsletter/campaign-recipient', 'newsletter/automation-delivery'] as $screen) {
            yield $screen => ['/admin/'.$screen];
            yield $screen.' filters' => ['/admin/'.$screen.'/render-filters'];
        }

        yield 'media upload' => ['/admin/multi-upload'];
        yield 'new media' => ['/admin/media/new'];
        yield 'new page' => ['/admin/page/new'];
    }

    /** A key left without its translation, or looked up in the wrong domain, reads as itself. */
    #[DataProvider('screens')]
    public function testNoScreenShowsATranslationKey(string $url): void
    {
        $this->logIn('fr');
        $crawler = $this->client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();

        $translator = self::getContainer()->get('translator');
        $messages = $translator->getCatalogue('fr')->all('messages');
        $shown = array_filter(
            $this->texts($crawler),
            static fn (string $text): bool => isset($messages[$text]) && $messages[$text] !== $text && 1 === preg_match('/^[a-z]+(?:[A-Z_.]\w*)+/', $text),
        );

        self::assertSame([], array_values(array_unique($shown)));
    }

    #[TestWith(['fr', 'Sans licence', 'noindex'])]
    #[TestWith(['en', 'Not licensed', 'noindex'])]
    public function testTheFiltersNameTheirChoices(string $locale, string $license, string $robots): void
    {
        $this->logIn($locale);

        $media = $this->client->request(Request::METHOD_GET, '/admin/media/render-filters');
        self::assertContains($license, $media->filter('select[name^="filters[licenseState][value]"] option')->extract(['_text']));

        $page = $this->client->request(Request::METHOD_GET, '/admin/page/render-filters');
        $choice = $page->filter('select[name^="filters[metaRobots][value]"] option[value="'.$robots.'"]');
        self::assertCount(1, $choice);
        self::assertStringNotContainsString('adminPageMetaRobots', $choice->text());
    }

    #[TestWith(['fr', 'Tous les sites', 'Générateur statique', 'Médias'])]
    #[TestWith(['en', 'All sites', 'Static Generator', 'Medias'])]
    public function testTheMenuIsTranslated(string $locale, string $allSites, string $generator, string $medias): void
    {
        $this->logIn($locale, 'ROLE_ADMIN');

        $menu = $this->client->request(Request::METHOD_GET, '/admin/page')->filter('#main-menu');

        self::assertContains($generator, $this->texts($menu));
        self::assertSame($medias, trim($menu->filter('a[href$="/admin/media"] .ea-sidebar-item-label')->text()));
        self::assertSame($allSites, trim($menu->filter('a.pw-menu-all[href*="/static"]')->text()));
    }

    #[TestWith(['fr', 'Aide-Mémoire Markdown', 'Titre 2 (h2)', 'Repliable'])]
    #[TestWith(['en', 'Markdown Cheatsheet', 'Heading 2 (h2)', 'Collapsible'])]
    public function testTheCheatSheetIsWrittenInOneLanguage(string $locale, string $title, string $heading, string $collapsible): void
    {
        $this->logIn($locale);

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/markdown-cheatsheet');

        self::assertResponseIsSuccessful();
        self::assertSame($locale, $crawler->filter('html')->attr('lang'));
        self::assertStringContainsStringIgnoringCase($title, $crawler->filter('h1')->text());
        self::assertSame($heading, $crawler->filter('#title .prose h2')->text());
        self::assertSame($collapsible, $crawler->filter('#showmore strong')->text());
        self::assertStringContainsString('## '.$heading, $crawler->filter('#title pre')->text(normalizeWhitespace: false));
        // The example is rendered above its source.
        self::assertCount(1, $crawler->filter('#style figure mark'));
        self::assertStringContainsString('<mark>', $crawler->filter('#style pre')->text());
        self::assertSame([], array_values(array_filter($this->texts($crawler), static fn (string $text): bool => str_starts_with($text, 'md_cs'))));
    }

    /** The English text a script falls back to is the one published to an English editor. */
    public function testEveryWordOfTheScriptsIsPublished(): void
    {
        $this->logIn('en');
        $published = $this->scriptLabels('/admin/page');

        $packages = \dirname(__DIR__, 3);
        $used = [];
        foreach (new Finder()->files()->in([$packages.'/admin/src/Resources/assets', $packages.'/admin-monaco-editor/markdown'])->name('*.js')->notName('*.test.js') as $file) {
            preg_match_all("/\\blabel\\('(\\w+)', '([^']*)'/", $file->getContents(), $matches);
            $used = [...$used, ...array_combine($matches[1], $matches[2])];
        }

        $toolbar = (string) file_get_contents($packages.'/admin-monaco-editor/markdown/MarkdownToolbar.js');
        preg_match_all("/name: '([\\w-]+)',(?:[^{}]*?)title: '([^']+)'/", $toolbar, $matches);
        foreach ($matches[1] as $i => $name) {
            $used['markdown'.str_replace('-', '', ucwords($name, '-'))] = $matches[2][$i];
        }

        // Shown only when there is a text for it.
        $used['licenseThirdParty'] = $published['licenseThirdParty'] ?? '';
        ksort($used);
        ksort($published);
        self::assertSame($used, $published);
    }

    public function testTheScriptsSpeakTheLanguageOfTheUser(): void
    {
        $this->logIn('fr');

        $labels = $this->scriptLabels('/admin/media/new');

        self::assertSame('Vider la licence', $labels['licenseClear']);
        self::assertSame('Mots : %words% · Lignes : %lines%', $labels['markdownCounts']);
    }

    /** @return array<string, string> */
    private function scriptLabels(string $url): array
    {
        $this->client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        self::assertSame(1, preg_match('/window\.pwAdminLabels = (\{.*\})\s*<\/script>/', (string) $this->client->getResponse()->getContent(), $matches));

        /** @var array<string, string> */
        return json_decode($matches[1], true, flags: \JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    private function texts(Crawler $crawler): array
    {
        $texts = [];
        foreach ($crawler->filterXPath('descendant-or-self::*[not(self::script or self::style)]/text() | descendant-or-self::*/@title | descendant-or-self::*/@aria-label | descendant-or-self::*/@placeholder') as $node) {
            $text = trim($node->textContent);
            if ('' !== $text) {
                $texts[] = $text;
            }
        }

        return $texts;
    }

    private function logIn(string $locale, string $role = 'ROLE_SUPER_ADMIN'): void
    {
        $class = EntityClassRegistry::getUserClass();
        /** @var User $user */
        $user = new $class();
        $user->email = self::EMAIL;
        $user->locale = $locale;
        $user->setRoles([$role]);

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $em->persist($user);
        $em->flush();
        $this->client->loginUser($user);
    }
}
