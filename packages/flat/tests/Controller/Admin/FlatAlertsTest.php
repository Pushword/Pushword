<?php

declare(strict_types=1);

namespace Pushword\Flat\Tests\Controller\Admin;

use Override;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Pushword\Core\Entity\EntityClassRegistry;
use Pushword\Core\Entity\Page;
use Pushword\Core\Entity\User;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Flat\Service\FlatLockManager;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

/** The alerts, from the request to the screen: they were computed before the login, for nobody. */
#[Group('integration')]
final class FlatAlertsTest extends WebTestCase
{
    private const string EMAIL = 'flat-alerts@example.tld';

    private const string HOST = 'localhost.dev';

    private KernelBrowser $client;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->releaseLocks();
    }

    protected function tearDown(): void
    {
        $this->releaseLocks();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        foreach ($em->getRepository(EntityClassRegistry::getUserClass())->findBy(['email' => self::EMAIL]) as $user) {
            $em->remove($user);
        }

        $em->flush();

        parent::tearDown();
    }

    #[TestWith(['fr', 'localhost.dev – Édition flat en cours (verrou manuel) - Risque de conflit si vous sauvegardez.'])]
    #[TestWith(['en', 'localhost.dev – Flat editing in progress (manual lock) - Risk of conflict if you save.'])]
    public function testAnEditorReadsTheLockInTheLanguageOfTheAccount(string $locale, string $warning): void
    {
        $this->logIn($locale);
        $this->lockManager()->acquireLock(self::HOST);

        self::assertContains($warning, $this->warnings());
    }

    public function testTheReasonOfALockIsPrintedAsText(): void
    {
        $this->logIn('en');
        $this->lockManager()->acquireLock(self::HOST, '<img src="x" onerror="alert(1)">');

        self::assertContains(
            'localhost.dev – Flat editing in progress (<img src="x" onerror="alert(1)">) - Risk of conflict if you save.',
            $this->warnings(),
        );
        self::assertSelectorNotExists('#flash-messages img');
    }

    public function testARequestMadeByAScriptLeavesNoAlertForTheNextPage(): void
    {
        $this->logIn('en');
        $this->lockManager()->acquireLock(self::HOST);
        $this->client->request(Request::METHOD_GET, '/admin/page/render-filters', server: ['HTTP_SEC_FETCH_DEST' => 'empty']);
        self::assertResponseIsSuccessful();

        $this->lockManager()->releaseLock(self::HOST);

        self::assertStringNotContainsString('manual lock', implode("\n", $this->warnings()));
    }

    /** The banner read the host of the address bar, one site out of all those the admin edits. */
    #[TestWith([null])]
    #[TestWith(['admin-block-editor.test'])]
    public function testAWebhookLockShowsItsBannerAndRefusesToSave(?string $lockedHost): void
    {
        $this->logIn('en');
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $page = $em->getRepository(Page::class)->findOneBy(['host' => 'admin-block-editor.test']);
        self::assertNotNull($page);
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/page/'.$page->id.'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#pw-webhook-lock-banner');

        $this->lockManager()->acquireWebhookLock($lockedHost, 'Deploy', userEmail: 'ci@example.tld');
        $this->client->catchExceptions(true);
        $this->client->submit($crawler->filter('form[name="Page"]')->form());
        self::assertResponseStatusCodeSame(403);

        $this->client->request(Request::METHOD_GET, '/admin/page/'.$page->id.'/edit');
        self::assertSelectorTextContains('#pw-webhook-lock-banner', 'Locked by ci@example.tld: Deploy');
    }

    /** @return string[] */
    private function warnings(): array
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/page', server: ['HTTP_SEC_FETCH_DEST' => 'document']);
        self::assertResponseIsSuccessful();

        return $crawler->filter('#flash-messages .alert-warning')->each(static fn (Crawler $alert): string => trim($alert->text()));
    }

    private function lockManager(): FlatLockManager
    {
        return self::getContainer()->get(FlatLockManager::class);
    }

    private function releaseLocks(): void
    {
        foreach ([null, ...self::getContainer()->get(SiteRegistry::class)->getHosts()] as $host) {
            $this->lockManager()->releaseLock($host);
        }
    }

    private function logIn(string $locale): void
    {
        $class = EntityClassRegistry::getUserClass();
        /** @var User $user */
        $user = new $class();
        $user->email = self::EMAIL;
        $user->locale = $locale;
        $user->setRoles(['ROLE_EDITOR']);

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $em->persist($user);
        $em->flush();
        $this->client->loginUser($user);
    }
}
