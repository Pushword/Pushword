<?php

declare(strict_types=1);

namespace Pushword\Api\Tests\Controller;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Entity\ApiAccessToken;
use Pushword\Core\Entity\EntityClassRegistry;
use Pushword\Core\Entity\Page;
use Pushword\Core\Entity\User;
use Pushword\Core\Repository\UserRepository;
use Pushword\Core\Security\ApiTokenStore;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Version\Entity\VersionLog;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\DomCrawler\Crawler;

#[Group('integration')]
final class ApiAccessTokenTest extends WebTestCase
{
    private KernelBrowser $client;

    private EntityManagerInterface $entities;

    private User $owner;

    private string $slug;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();

        $this->entities = self::getContainer()->get(EntityManagerInterface::class);
        $this->slug = 'delegated-'.uniqid();
        $this->owner = new (EntityClassRegistry::getUserClass())();
        $this->owner->email = $this->slug.'@example.test';
        $this->owner->username = 'Robin';
        $this->owner->setRoles(['ROLE_SUPER_ADMIN']);
        $this->owner->generateApiToken();

        $this->entities->persist($this->owner);
        $this->entities->flush();
    }

    #[Override]
    protected function tearDown(): void
    {
        try {
            foreach ($this->entities->getRepository(Page::class)->findBy(['slug' => $this->slug]) as $page) {
                $this->entities->remove($page);
            }

            $owner = $this->entities->find($this->owner::class, $this->owner->id);
            if (null !== $owner) {
                $this->entities->remove($owner);
            }

            $this->entities->flush();
        } finally {
            parent::tearDown();
        }
    }

    public function testDraftAndPublicationPermissionsDoNotInheritTheOwnerRole(): void
    {
        $draft = $this->issue([ApiAccessToken::READ, ApiAccessToken::DRAFT]);
        $read = $this->issue([ApiAccessToken::READ]);
        $publish = $this->issue([ApiAccessToken::PUBLISH]);
        $path = '/api/page/localhost.dev/'.$this->slug;
        $this->send('GET', '/api/page/search?host=pushword.piedweb.com', $draft);
        self::assertResponseStatusCodeSame(403);
        $this->send('GET', '/api/media', $draft);
        self::assertResponseStatusCodeSame(403);
        $this->send('POST', '/api/flat/lock', $draft);
        self::assertResponseStatusCodeSame(403);
        $this->send('GET', '/admin/user', $draft);
        self::assertResponseStatusCodeSame(403);
        $this->send('POST', '/api/redirection/localhost.dev', $draft, ['slug' => $this->slug, 'redirectTo' => '/homepage']);
        self::assertResponseStatusCodeSame(403);

        $this->send('POST', '/api/page/localhost.dev', $draft, ['frontmatter' => ['slug' => $this->slug, 'h1' => 'Draft'], 'body' => '<em>HTML</em>']);
        self::assertResponseStatusCodeSame(403);
        $this->send('POST', '/api/page/localhost.dev', $draft, ['frontmatter' => ['slug' => $this->slug, 'h1' => 'Draft'], 'body' => '[Unsafe scheme](javascript:invalid)']);
        self::assertResponseStatusCodeSame(403);
        $this->send('POST', '/api/page/localhost.dev', $draft, [
            'frontmatter' => ['slug' => $this->slug, 'h1' => 'Draft', 'title' => 'SEO title'],
            'body' => '**Markdown**',
        ]);
        self::assertResponseStatusCodeSame(201);
        $revision = $this->client->getResponse()->headers->get('ETag');

        $this->send('DELETE', $path, $draft, ['redirectTo' => '/homepage'], $revision);
        self::assertResponseStatusCodeSame(403);

        $this->send('GET', $path, $read);
        self::assertResponseStatusCodeSame(403);
        $this->send('GET', '/api/page/search?q='.$this->slug, $read);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->decode()['total']);

        $this->send('PATCH', $path, $draft, ['frontmatter' => ['publishedAt' => '2025-01-01']], $revision);
        self::assertResponseStatusCodeSame(403);
        $this->send('PUT', $path, $publish, ['body' => 'Unauthorized edit'], $revision);
        self::assertResponseStatusCodeSame(403);
        $this->send('PATCH', $path, $publish, ['frontmatter' => ['publishedAt' => '2025-01-01']], $revision);
        self::assertResponseIsSuccessful();
        $revision = $this->client->getResponse()->headers->get('ETag');
        $this->send('PATCH', $path, $draft, ['edits' => [['find' => 'Markdown', 'replace' => 'Public change']]], $revision);
        self::assertResponseStatusCodeSame(403);
        $this->send('GET', $path, $read);
        self::assertResponseIsSuccessful();
        $frontmatter = $this->decode()['frontmatter'] ?? null;
        self::assertIsArray($frontmatter);
        self::assertSame('Draft', $frontmatter['h1']);
        self::assertSame('SEO title', $frontmatter['title']);
        self::assertFalse($frontmatter['holdPublication']);
        self::assertArrayNotHasKey('customProperties', $frontmatter);

        $page = $this->entities->getRepository(Page::class)->findOneBy(['slug' => $this->slug]);
        self::assertInstanceOf(Page::class, $page);
        $activity = $this->entities->getRepository(VersionLog::class)->findBy(['entityId' => $page->id, 'type' => 'page'], ['id' => 'ASC']);
        self::assertCount(2, $activity);
        self::assertSame('Robin (Codex)', $activity[0]->apiActor);
        self::assertNotNull($activity[0]->apiTokenId);
        self::assertSame(VersionLog::ACTION_PUBLISHED, $activity[1]->action);
        self::assertNotSame($activity[0]->apiTokenId, $activity[1]->apiTokenId);
    }

    public function testAnExistingPublicationHoldRequiresSiteOptIn(): void
    {
        $draft = $this->issue([ApiAccessToken::READ, ApiAccessToken::DRAFT]);
        $reader = $this->issue([ApiAccessToken::READ]);
        $publisher = $this->issue([ApiAccessToken::DRAFT, ApiAccessToken::PUBLISH]);
        $path = '/api/page/localhost.dev/'.$this->slug;
        $legacy = $this->owner->apiToken;
        self::assertNotNull($legacy);
        $this->send('POST', '/api/page/pushword.piedweb.com', $legacy, [
            'frontmatter' => ['slug' => $this->slug, 'h1' => 'A page on a different site'],
        ]);
        self::assertResponseStatusCodeSame(201);
        $this->send('POST', '/api/page/localhost.dev', $legacy, [
            'frontmatter' => [
                'slug' => $this->slug, 'h1' => 'Held', 'publishedAt' => '2025-01-01',
                'holdPublication' => true, 'customProperties' => ['subtitle' => 'Editorial subtitle'],
            ],
            'body' => 'Previous body',
        ]);
        self::assertResponseStatusCodeSame(201);
        $revision = $this->client->getResponse()->headers->get('ETag');

        $this->send('GET', '/api/page/search?q='.$this->slug, $legacy);
        self::assertResponseIsSuccessful();
        self::assertSame(2, $this->decode()['total']);
        $this->send('GET', $path, $legacy);
        self::assertResponseIsSuccessful();
        $frontmatter = $this->decode()['frontmatter'] ?? null;
        self::assertIsArray($frontmatter);
        self::assertArrayHasKey('customProperties', $frontmatter);

        $this->send('GET', $path, $reader);
        self::assertResponseStatusCodeSame(403);
        $this->send('GET', $path, $draft);
        self::assertResponseIsSuccessful();
        $this->send('PUT', $path, $draft, ['body' => 'Revised body'], $revision);
        self::assertResponseStatusCodeSame(403);

        $site = self::getContainer()->get(SiteRegistry::class)->get('localhost.dev');
        $site->setCustomProperty('api_drafts_on_held_pages', true);

        try {
            $this->send('PUT', $path, $draft, ['body' => 'Revised body'], $revision);
            self::assertResponseIsSuccessful();
            $revised = $this->client->getResponse()->headers->get('ETag');
            $this->send('PATCH', $path, $draft, ['frontmatter' => ['h1' => '<i>Active markup</i>']], $revised);
            self::assertResponseStatusCodeSame(403);
            $this->send('GET', '/api/page/search?q='.$this->slug, $draft);
            self::assertResponseIsSuccessful();
            self::assertSame(1, $this->decode()['total']);

            $this->send('PATCH', $path, $publisher, ['frontmatter' => ['h1' => 'Reviewed', 'holdPublication' => false]], $revised);
            self::assertResponseIsSuccessful();
            $this->send('PUT', $path, $draft, ['body' => 'Change after release'], $this->client->getResponse()->headers->get('ETag'));
            self::assertResponseStatusCodeSame(403);
        } finally {
            $site->setCustomProperty('api_drafts_on_held_pages', false);
        }
    }

    public function testTokenIsRevokedForAdminRequestsEvenWithTheSessionCookie(): void
    {
        $secret = $this->issue([ApiAccessToken::ADMIN], null);
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$secret];
        $crawler = $this->client->request('GET', '/admin/api-access', server: $headers);
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Generate Token')->form([
            'form[name]' => 'Documentation agent',
            'form[host]' => 'localhost.dev',
            'form[permissions]' => [ApiAccessToken::READ],
        ]);
        $created = $this->client->submit($form, serverParameters: $headers);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorExists('a[href="/admin/api-access"]');
        $generated = $created->filter('#api-access-secret')->attr('value');
        self::assertNotNull($generated);
        self::assertStringStartsWith(ApiAccessToken::PREFIX, $generated);
        $this->send('GET', '/api/whoami', $generated);
        self::assertResponseIsSuccessful();
        $metadata = $this->decode()['token'] ?? null;
        self::assertIsArray($metadata);
        self::assertSame('Documentation agent', $metadata['name'] ?? null);

        $crawler = $this->client->request('GET', '/admin/api-access', server: $headers);
        self::assertCount(0, $crawler->filter('#api-access-secret'));
        $token = $this->entities->getRepository(ApiAccessToken::class)->findOneBy(['user' => $this->owner, 'name' => 'Codex']);
        self::assertInstanceOf(ApiAccessToken::class, $token);
        $this->entities->refresh($token);
        self::assertNotNull($token->lastUsedAt);

        $token->revokedAt = new DateTimeImmutable();
        $this->entities->flush();
        $this->send('GET', '/admin/api-access', $secret);
        self::assertResponseStatusCodeSame(401);
        $this->client->request('GET', '/admin/api-access');
        self::assertResponseRedirects();
    }

    public function testTokenManagementShowsStatesAndConfirmsRevocation(): void
    {
        $this->client->loginUser($this->owner);
        $crawler = $this->client->request('GET', '/admin/api-access');
        $legacy = $crawler->filter('li:has(form[action="/admin/api-access/0/revoke"])');
        self::assertStringContainsString('Active', $legacy->text());
        self::assertCount(1, $legacy->filter('details:not([open]) summary'));

        $this->client->submit($legacy->selectButton('Revoke token')->form());
        self::assertResponseRedirects('/admin/api-access', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('p', 'Create a token to give an integration access to Pushword.');
        self::assertSelectorExists('details[open] form[name="form"]');

        $this->issue([ApiAccessToken::READ], expires: '-1 day');
        $crawler = $this->client->request('GET', '/admin/api-access');
        $expired = $crawler->filter('li')->reduce(static fn (Crawler $row): bool => str_starts_with($row->text(), 'Codex'));
        self::assertCount(1, $expired);
        self::assertStringContainsString('Expired', $expired->text());
        self::assertCount(0, $expired->filter('form'));
        self::assertSelectorExists('details:not([open]) form[name="form"]');
    }

    public function testTokenManagementKeepsInvalidScopeVisible(): void
    {
        $this->client->loginUser($this->owner);
        $crawler = $this->client->request('GET', '/admin/api-access');
        $form = $crawler->selectButton('Generate Token')->form([
            'form[name]' => 'Invalid site scope',
            'form[host]' => 'localhost.dev',
        ]);
        $values = $form->getPhpValues();
        self::assertIsArray($values['form']);
        $values['form']['sections'] = ['section:media'];
        $this->client->request($form->getMethod(), $form->getUri(), $values);

        self::assertSelectorExists('details[open] form[name="form"] details[open] input[value="section:media"][checked]');
        self::assertSelectorTextContains('.invalid-feedback', 'Select All sites');
        self::assertSelectorNotExists('#api-access-secret');
    }

    public function testAdminImpersonationIsBoundToTheSpecificBearerToken(): void
    {
        $editor = new (EntityClassRegistry::getUserClass())();
        $editor->email = $this->slug.'-editor@example.test';
        $editor->setRoles(['ROLE_EDITOR']);

        $this->entities->persist($editor);
        $this->entities->flush();

        try {
            $secret = $this->issue([ApiAccessToken::ADMIN], null);
            $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$secret];
            $crawler = $this->client->request('GET', '/admin/user?query='.urlencode($editor->email), server: $headers);
            self::assertResponseIsSuccessful();
            $form = $crawler->filter('form[action="/admin/_switch-user"]')->first()->form();
            $this->client->submit($form, serverParameters: $headers);
            self::assertResponseRedirects();

            $this->send('GET', '/admin/user', $secret);
            self::assertResponseStatusCodeSame(403);
            $this->send('GET', '/admin/user', $this->issue([ApiAccessToken::ADMIN], null));
            self::assertResponseIsSuccessful();
        } finally {
            $storedEditor = $this->entities->find($editor::class, $editor->id);
            if (null !== $storedEditor) {
                $this->entities->remove($storedEditor);
            }

            $this->entities->flush();
        }
    }

    public function testSelectedSectionsGrantTheirAdminAndApiRoutes(): void
    {
        $this->client->loginUser($this->owner);
        $crawler = $this->client->request('GET', '/admin/api-access');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('input[name="form[sections][]"][value="section:media"]'));
        self::assertCount(1, $crawler->filter('input[name="form[sections][]"][value="section:Newsletter"]'));
        $form = $crawler->selectButton('Generate Token')->form([
            'form[name]' => 'Media and newsletter agent',
            'form[host]' => '@all',
        ]);
        $values = $form->getPhpValues();
        self::assertIsArray($values['form']);
        $values['form']['sections'] = ['section:media', 'section:Newsletter'];
        $created = $this->client->request($form->getMethod(), $form->getUri(), $values);
        self::assertResponseIsSuccessful();
        $secret = $created->filter('#api-access-secret')->attr('value');
        self::assertNotNull($secret);

        foreach (['/admin/media', '/api/media', '/api/newsletter/audience'] as $path) {
            $this->send('GET', $path, $secret);
            self::assertResponseIsSuccessful();
        }

        foreach (['/admin/user', '/api/page/search', '/api/flat/status'] as $path) {
            $this->send('GET', $path, $secret);
            self::assertResponseStatusCodeSame(403);
        }

        $flat = $this->issue(['section:Flat'], null);
        $this->send('GET', '/api/flat/status?host=localhost.dev', $flat);
        self::assertResponseIsSuccessful();

        $pages = $this->issue(['section:pages'], null);
        $this->send('GET', '/admin/page', $pages);
        self::assertResponseIsSuccessful();
        $this->send('GET', '/api/page/search?host=pushword.piedweb.com', $pages);
        self::assertResponseIsSuccessful();
    }

    public function testExpiredTokenAndLegacyHistory(): void
    {
        $secret = $this->issue([ApiAccessToken::READ], expires: '-1 day');
        $this->send('GET', '/api/whoami', $secret);
        self::assertResponseStatusCodeSame(401);

        $this->owner->username = 'Robin <Editorial>';
        $this->entities->flush();
        self::assertNotNull($this->owner->apiToken);
        $this->send('POST', '/api/page/localhost.dev', $this->owner->apiToken, ['frontmatter' => ['slug' => $this->slug, 'h1' => 'Legacy']]);
        self::assertResponseStatusCodeSame(201);
        $page = $this->entities->getRepository(Page::class)->findOneBy(['slug' => $this->slug]);
        self::assertInstanceOf(Page::class, $page);
        $log = $this->entities->getRepository(VersionLog::class)->findOneBy(['entityId' => $page->id, 'type' => 'page']);
        self::assertInstanceOf(VersionLog::class, $log);
        self::assertSame('Robin <Editorial> (Global API)', $log->apiActor);
        self::assertNull($log->apiTokenId);

        $this->client->loginUser($this->owner);
        $this->client->request('GET', '/admin/version-log');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('td[data-column="editor"]', 'Robin <Editorial> (Global API)');

        $this->client->request('GET', '/admin/version/page/'.$page->id.'/list');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('tbody', 'Robin <Editorial> (Global API)');
    }

    /** @param list<string> $permissions */
    private function issue(array $permissions, ?string $host = 'localhost.dev', string $expires = '+1 day'): string
    {
        $users = self::getContainer()->get(UserRepository::class);
        $owner = $users->find($this->owner->id);
        self::assertInstanceOf(User::class, $owner);

        return new ApiTokenStore($this->entities, $users, Clock::get())->issue($owner, 'Codex', $host, $permissions, new DateTimeImmutable($expires));
    }

    /** @param array<string, mixed>|null $payload */
    private function send(string $method, string $path, string $secret, ?array $payload = null, ?string $revision = null): void
    {
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$secret, 'CONTENT_TYPE' => 'application/json'];
        if (null !== $revision) {
            $headers['HTTP_IF_MATCH'] = $revision;
        }

        $this->client->request($method, $path, server: $headers, content: null === $payload ? null : json_encode($payload, \JSON_THROW_ON_ERROR));
    }

    /** @return array<mixed> */
    private function decode(): array
    {
        $content = $this->client->getResponse()->getContent();
        self::assertIsString($content);
        $payload = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return $payload;
    }
}
