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
use Pushword\Core\Repository\MediaRepository;
use Pushword\Core\Repository\PageRepository;
use Pushword\Core\Repository\UserRepository;
use Pushword\Core\Security\ApiTokenStore;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Core\Tests\Perf\QueryCountingTrait;
use Pushword\Newsletter\Entity\EmailBlock;
use Pushword\Repurpose\Entity\SocialPost;
use Pushword\Snippet\Entity\Snippet;
use Pushword\Version\Entity\VersionLog;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

#[Group('integration')]
final class ApiAccessTokenTest extends WebTestCase
{
    use QueryCountingTrait;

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
            foreach ($this->entities->getRepository(Page::class)->findBy(['slug' => [$this->slug, $this->slug.'-copy']]) as $page) {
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

    public function testAdminApiKeepsScopesAndCsrfWhenEditingAndCloning(): void
    {
        $pages = $this->issue(['section:pages'], null);
        $this->send('POST', '/api/page/localhost.dev', $pages, [
            'frontmatter' => ['slug' => $this->slug, 'h1' => 'Original', 'publishedAt' => 'draft'],
            'body' => 'Saved text',
        ]);
        self::assertResponseStatusCodeSame(201);
        $url = '/api/page/localhost.dev/'.$this->slug;
        $this->send('GET', $url.'?return=editing', $pages);
        $id = $this->decode()['id'];
        self::assertIsInt($id);
        $this->send('GET', '/api/admin/page?query='.$this->slug, $pages);
        self::assertResponseIsSuccessful();
        $list = $this->decode();
        self::assertIsArray($list['rows']);
        self::assertContains((string) $id, array_column($list['rows'], 'id'));
        $csrf = $list['csrf'];
        self::assertIsArray($csrf);
        $action = '/api/admin/page/'.$id.'/inline-update';
        $update = ['field' => 'weight', 'value' => '8', '_token' => $csrf['page_inline_'.$id]];
        $this->send('POST', $action, $this->issue(['section:redirections'], null), $update);
        self::assertResponseStatusCodeSame(403);
        $this->send('POST', $action, $pages, $update);
        self::assertResponseIsSuccessful();
        $this->send('GET', '/api/admin/page/'.$id.'/edit', $pages);
        $edit = $this->decode();
        self::assertIsArray($edit['csrf']);
        self::assertIsString($edit['csrf']['page-preview-'.$id]);
        $this->client->jsonRequest('POST', '/api/admin/page/'.$id.'/preview', ['mainContent' => 'Unsaved text'], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$pages,
            'HTTP_X_CSRF_TOKEN' => $edit['csrf']['page-preview-'.$id],
        ]);
        self::assertResponseIsSuccessful();
        $html = $this->decode()['html'];
        self::assertIsString($html);
        self::assertStringContainsString('Unsaved text', $html);
        $clone = '/api/admin/page/clone/'.$id;
        $this->send('POST', $clone, $pages, ['_token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        $this->send('POST', $clone, $pages, ['_token' => $csrf['admin_action_clonePage_'.$id]]);
        self::assertResponseIsSuccessful();
        self::assertResponseNotHasHeader('Location');
        $redirect = $this->decode()['redirect'];
        self::assertIsString($redirect);
        self::assertMatchesRegularExpression('~^/api/admin/page/\d+/edit~', $redirect);
        $this->send('GET', $url.'-copy', $pages);
        $copy = $this->decode();
        self::assertSame('Saved text', $copy['body']);
        self::assertIsArray($copy['frontmatter']);
        self::assertSame(8, $copy['frontmatter']['weight']);
        self::assertNull($copy['frontmatter']['publishedAt']);
    }

    public function testCompactIndexesKeepAdminFilteringAndPermissionsWithoutRenderingForms(): void
    {
        $pages = $this->issue(['section:pages'], null);
        $media = $this->issue(['section:media'], null);
        $this->send('POST', '/api/page/localhost.dev', $pages, [
            'frontmatter' => ['slug' => $this->slug, 'h1' => 'Compact list', 'publishedAt' => 'draft'],
        ]);
        self::assertResponseStatusCodeSame(201);
        $url = '/api/admin/page?query='.$this->slug.'&pageSize=25';
        $this->send('GET', $url, $pages);
        self::assertResponseIsSuccessful();
        $rows = $this->decode()['rows'];
        self::assertIsArray($rows);
        $ids = array_values(array_filter(array_column($rows, 'id'), is_string(...)));
        self::assertCount(1, $ids);
        $this->send('GET', $url.'&apiView=items', $pages);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertSame([
            'route' => 'admin_page_index',
            'items' => [['id' => (int) $ids[0], 'host' => 'localhost.dev', 'slug' => $this->slug, 'h1' => 'Compact list']],
            'page' => 1, 'per_page' => 25, 'total' => 1,
        ], $this->decode());
        $this->send('GET', $url.'&apiView=items', $media);
        self::assertResponseStatusCodeSame(403);
        $this->send('GET', '/api/admin/media?apiView=items', $pages);
        self::assertResponseStatusCodeSame(403);
        $this->send('GET', '/api/admin/media?apiView=items', $media);
        self::assertResponseIsSuccessful();
        $result = $this->decode();
        self::assertSame('admin_media_index', $result['route']);
        self::assertIsArray($result['items']);
        self::assertNotEmpty($result['items']);
        foreach ($result['items'] as $item) {
            self::assertIsArray($item);
            self::assertSame(['id', 'filename'], array_keys($item));
            self::assertIsInt($item['id']);
            self::assertIsString($item['filename']);
        }
    }

    public function testCompactMediaTableSkipsTagSuggestionQueries(): void
    {
        $token = $this->issue(['section:media'], null);
        $pageTagsQuery = self::getContainer()->get(PageRepository::class)->createQueryBuilder('p')
            ->select('p.tags')->setMaxResults(30000)->getQuery()->getSQL();
        $mediaTagsQuery = self::getContainer()->get(MediaRepository::class)->createQueryBuilder('m')
            ->select('m.tags')->setMaxResults(30000)->getQuery()->getSQL();
        $url = '/api/admin/media?view=table';

        $this->startCountingQueries($this->entities->getConnection());

        try {
            $this->send('GET', $url.'&apiView=items', $token);
            self::assertResponseIsSuccessful();
            self::assertArrayHasKey('items', $this->decode());
            self::assertNotContains($pageTagsQuery, $this->queryCounter->queries);
            self::assertNotContains($mediaTagsQuery, $this->queryCounter->queries);

            $this->client->request('GET', $url, server: [
                'HTTP_ACCEPT' => 'text/html', 'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            ]);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('#pw-media-table[data-all-tags]');
            self::assertContains($pageTagsQuery, $this->queryCounter->queries);
            self::assertContains($mediaTagsQuery, $this->queryCounter->queries);
        } finally {
            $this->stopCountingQueries();
        }
    }

    public function testAdminApiRequiresANamedTokenEvenWithCookiesAndReturnsTheSecretOnce(): void
    {
        $path = '/api/admin/api-access';
        $secret = $this->issue([ApiAccessToken::ADMIN], null);
        $this->send('GET', $path, $secret);
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        $form = $this->adminForm('form');
        $form['name'] = 'Media agent';
        $form['host'] = '@all';
        $form['sections'] = ['section:media'];
        $this->send('POST', $path, $secret, ['form' => $form]);
        $generated = $this->decode()['secret'];
        self::assertIsString($generated);
        $this->send('GET', $path, $secret);
        self::assertArrayNotHasKey('secret', $this->decode());
        $this->client->request('GET', $path);
        self::assertResponseStatusCodeSame(401);
        $this->send('GET', $path, $generated);
        self::assertResponseStatusCodeSame(403);
        $this->send('GET', '/api/admin/media', $generated);
        self::assertResponseIsSuccessful();
        self::assertIsString($this->owner->apiToken);
        foreach ([$this->owner->apiToken, $this->issue([ApiAccessToken::READ])] as $limited) {
            $this->send('GET', '/api/admin/page', $limited);
            self::assertResponseStatusCodeSame(403);
        }

        $token = $this->entities->getRepository(ApiAccessToken::class)->findOneBy(['user' => $this->owner, 'name' => 'Media agent']);
        self::assertInstanceOf(ApiAccessToken::class, $token);
        $this->send('GET', $path, $secret);
        $csrf = $this->decode()['csrf'];
        self::assertIsArray($csrf);
        $this->send('POST', $path.'/'.$token->id.'/revoke', $secret, ['_token' => $csrf['api-access-revoke-'.$token->id]]);
        self::assertResponseIsSuccessful();
        $this->send('GET', '/api/admin/media', $generated);
        self::assertResponseStatusCodeSame(401);
    }

    public function testAdminApiSubmitsExtensionFormsAndReturnsViolations(): void
    {
        $secret = $this->issue(['section:Newsletter', 'section:Snippet'], null);
        $path = '/api/admin/newsletter/block/new';
        $this->send('GET', $path, $secret);
        $form = $this->adminForm('EmailBlock');
        $form['name'] = $this->slug;
        $this->send('POST', $path, $secret, ['EmailBlock' => $form]);
        self::assertResponseStatusCodeSame(422);
        self::assertNotEmpty($this->decode()['errors']);
        $form['bodyMarkdown'] = 'New block';
        $this->send('POST', $path, $secret, ['EmailBlock' => $form]);
        self::assertResponseIsSuccessful();
        $block = $this->entities->getRepository(EmailBlock::class)->findOneBy(['name' => $this->slug]);
        self::assertInstanceOf(EmailBlock::class, $block);
        $this->entities->remove($block);
        $this->entities->flush();
        self::assertSame('New block', $block->bodyMarkdown);

        $path = '/api/admin/snippet/new';
        $this->send('GET', $path, $secret);
        $form = $this->adminForm('Snippet');
        $form['slug'] = $this->slug;
        $form['content'] = 'Shared';
        $form['host'] = '';
        $this->send('POST', $path, $secret, ['Snippet' => $form]);
        self::assertResponseIsSuccessful();
        $snippet = $this->entities->getRepository(Snippet::class)->findOneBy(['slug' => $this->slug]);
        self::assertInstanceOf(Snippet::class, $snippet);

        try {
            self::assertSame('', $snippet->host);
            $edit = '/api/admin/snippet/'.$snippet->id.'/edit';
            $this->send('GET', $edit, $secret);
            $form = $this->adminForm('Snippet');
            $form['slug'] = $this->slug.'-renamed';
            $form['host'] = 'localhost.dev';
            $this->send('POST', $edit, $secret, ['Snippet' => $form]);
            self::assertResponseIsSuccessful();
            $this->send('GET', '/api/snippet/localhost.dev/'.$form['slug'], $secret);
            self::assertSame('Shared', $this->decode()['content']);
        } finally {
            $stored = $this->entities->find(Snippet::class, $snippet->id);
            self::assertNotNull($stored);
            $this->entities->remove($stored);
            $this->entities->flush();
        }
    }

    public function testAdminApiCreatesAStudioDraftAndDownloadsTheExport(): void
    {
        $secret = $this->issue(['section:Repurpose'], null);
        $path = '/api/admin/repurpose/studio/new';
        $this->send('GET', $path, $secret);
        $csrf = $this->decode()['csrf'];
        self::assertIsArray($csrf);
        $this->send('POST', $path, $secret, ['_csrf_token' => $csrf['repurpose_create']]);
        $studio = $this->decode()['redirect'];
        self::assertIsString($studio);
        self::assertMatchesRegularExpression('~^/api/admin/repurpose/studio/\d+$~', $studio);
        $id = (int) basename($studio);

        try {
            $this->send('POST', $studio.'/export', $secret, ['svgs' => ['<svg xmlns="http://www.w3.org/2000/svg"/>']]);
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('Content-Type', 'application/zip');
            $zip = $this->client->getResponse()->getContent();
            self::assertIsString($zip);
            self::assertStringStartsWith("PK\x03\x04", $zip);
            self::assertStringContainsString('.svg', $zip);
        } finally {
            $post = $this->entities->find(SocialPost::class, $id);
            self::assertNotNull($post);
            $this->entities->remove($post);
            $this->entities->flush();
        }
    }

    public function testAdminApiCanEnterAndLeaveImpersonationUsingOnlyJson(): void
    {
        $editor = new (EntityClassRegistry::getUserClass())();
        $editor->email = $this->slug.'-editor@example.test';
        $editor->setRoles(['ROLE_EDITOR']);
        $this->entities->persist($editor);
        $this->entities->flush();

        try {
            $secret = $this->issue([ApiAccessToken::ADMIN], null);
            foreach (['/api/admin/user?query='.urlencode($editor->email) => 403, '/api/admin/page' => 200] as $path => $status) {
                $this->send('GET', $path, $secret);
                $forms = $this->decode()['forms'];
                self::assertIsArray($forms);
                $switch = array_column($forms, 'values', 'action')['/api/admin/_switch-user'] ?? null;
                self::assertIsArray($switch);
                $this->client->jsonRequest('POST', '/api/admin/_switch-user', $switch, ['HTTP_AUTHORIZATION' => 'Bearer '.$secret]);
                self::assertResponseIsSuccessful();
                $this->send('GET', '/api/admin/user', $secret);
                self::assertResponseStatusCodeSame($status);
            }
        } finally {
            $stored = $this->entities->find($editor::class, $editor->id);
            self::assertNotNull($stored);
            $this->entities->remove($stored);
            $this->entities->flush();
        }
    }

    public function testAdminApiPassesMultipartFilesToMediaValidation(): void
    {
        $secret = $this->issue(['section:media'], null);
        $this->send('GET', '/api/admin/multi-upload', $secret);
        $csrf = $this->decode()['csrf'];
        self::assertIsArray($csrf);
        $file = tempnam(sys_get_temp_dir(), 'pw-api-media');
        self::assertIsString($file);

        try {
            file_put_contents($file, 'invalid image');
            $this->client->request('POST', '/api/admin/multi-upload/upload', [
                '_token' => $csrf['media_multi_upload'],
            ], ['file' => new UploadedFile($file, 'invalid.png', 'image/png', test: true)], [
                'HTTP_AUTHORIZATION' => 'Bearer '.$secret,
            ]);
            self::assertResponseStatusCodeSame(400);
            self::assertNotSame('No file received.', $this->decode()['error']);
        } finally {
            unlink($file);
        }
    }

    /** @return array<mixed> */
    private function adminForm(string $name): array
    {
        $forms = $this->decode()['forms'];
        self::assertIsArray($forms);
        foreach ($forms as $form) {
            self::assertIsArray($form);
            if ($form['name'] === $name) {
                self::assertIsArray($form['values']);
                self::assertIsArray($form['values'][$name]);

                return $form['values'][$name];
            }
        }

        self::fail('Missing form '.$name);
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
