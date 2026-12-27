<?php

declare(strict_types=1);

namespace Pushword\Admin\Tests\EventSubscriber;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Pushword\Core\Entity\EntityClassRegistry;
use Pushword\Core\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelEvents;

#[Group('integration')]
final class UserLocaleSubscriberTest extends WebTestCase
{
    private const string EMAIL = 'user-locale@example.tld';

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

    #[TestWith(['fr', 'fr', 'Médias'])]
    #[TestWith(['fr-CA', 'fr-CA', 'Médias'], 'a regional locale reads the words of its language')]
    #[TestWith(['', 'en', 'Medias'], 'no choice follows the default locale of the app')]
    public function testTheAdminSpeaksTheLanguageOfTheUser(string $locale, string $lang, string $word): void
    {
        $this->client->loginUser($this->createUser($locale));

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/media');

        self::assertResponseIsSuccessful();
        self::assertSame($lang, $crawler->filter('html')->attr('lang'));
        self::assertSelectorTextSame('h1', $word);
    }

    public function testTheSiteKeepsTheLanguageOfThePageAndTheNextUserTheirOwn(): void
    {
        $this->client->loginUser($this->createUser('fr'));
        $this->client->request(Request::METHOD_GET, '/admin/media');
        self::assertSelectorExists('html[lang="fr"]');

        $this->client->request(Request::METHOD_GET, '/homepage');
        self::assertSelectorExists('html[lang="en"]');
        self::assertSame('en', self::getContainer()->get('translator')->getLocale());
    }

    #[TestWith(['fr', '/admin/media', 'fr'])]
    #[TestWith(['fr', '/login', 'fr'])]
    #[TestWith(['fr', '/homepage', 'en'], 'a visitor of the site is not told the language of their account')]
    #[TestWith([null, '/login', 'en'], 'nobody is signed in')]
    public function testOnlyTheAdminTranslatesForTheUser(?string $account, string $url, string $expected): void
    {
        if (null !== $account) {
            $this->client->loginUser($this->createUser($account));
        }

        $translated = null;
        self::getContainer()->get('event_dispatcher')->addListener(KernelEvents::CONTROLLER, static function () use (&$translated): void {
            $translated ??= self::getContainer()->get('translator')->getLocale();
        }, \PHP_INT_MAX);
        $this->client->request(Request::METHOD_GET, $url);

        self::assertSame($expected, $translated);
    }

    private function createUser(string $locale): User
    {
        $class = EntityClassRegistry::getUserClass();
        $user = new $class();
        $user->email = self::EMAIL;
        $user->locale = $locale;
        $user->setRoles(['ROLE_EDITOR']);

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $em->persist($user);
        $em->flush();

        return $user;
    }
}
