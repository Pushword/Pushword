<?php

declare(strict_types=1);

namespace Pushword\Admin\Tests\Controller;

use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Pushword\Admin\Tests\AbstractAdminTestClass;
use Pushword\Core\Collaboration\LivePresence;
use Pushword\Core\Entity\LiveEditingState;
use Pushword\Core\Entity\Page;
use Pushword\Core\Repository\UserRepository;
use Pushword\Core\Site\SiteRegistry;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

#[Group('integration')]
final class PageDraftControllerTest extends AbstractAdminTestClass
{
    #[TestWith([null, false, false])]
    #[TestWith(['2020-01-01', true, false])]
    #[TestWith(['2020-01-01', false, true])]
    #[TestWith(['2099-01-01', true, false])]
    public function testCoeditingBuffersBodyUntilAnExplicitSave(?string $date, bool $shortcut, bool $held): void
    {
        $client = $this->loginUser();
        $client->disableReboot();

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $page = new Page();
        $page->host = 'localhost.dev';
        $page->slug = 'buffer-'.bin2hex(random_bytes(5));
        $page->h1 = 'Buffered page';
        $page->mainContent = 'Initial text';
        $page->publishedAt = null === $date ? null : new DateTime($date);
        $page->setHoldPublication($held);

        $em->persist($page);
        $em->flush();

        $id = $page->id;
        self::assertNotNull($id);
        $edit = $this->generateAdminUrl('admin_page_edit', ['id' => $id]);
        $crawler = $client->request(Request::METHOD_GET, $edit);
        $form = $crawler->filter('form[name="Page"]')->form();
        $draft = $crawler->filter('[data-pw-page-draft]');
        $url = $draft->attr('data-url');
        self::assertIsString($url);
        $headers = ['HTTP_X_COLLABORATION_TOKEN' => $draft->attr('data-token')];
        $version = $page->writeVersion;

        try {
            $client->jsonRequest(Request::METHOD_POST, $url, ['after' => 0], $headers);
            self::assertResponseIsSuccessful();
            $join = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsArray($join);
            self::assertFalse($join['accepted']);
            $room = $join['room'];
            self::assertIsString($room);
            /** @var array{page: array<string, string>} $fixture */
            $fixture = json_decode((string) file_get_contents(__DIR__.'/../../../core/tests/Collaboration/fixtures/live-editing.json'), true, flags: \JSON_THROW_ON_ERROR);
            $snapshot = $fixture['page']['First live edit'];
            $client->jsonRequest(Request::METHOD_POST, $url, [
                'room' => $room, 'after' => 0, 'snapshot' => $snapshot, 'content' => 'First live edit',
            ], $headers);
            self::assertResponseIsSuccessful();
            $page = $em->find(Page::class, $id);
            self::assertNotNull($page);
            $em->refresh($page);
            self::assertSame('Initial text', $page->mainContent);
            self::assertSame($version, $page->writeVersion);
            self::assertSame($held, $page->isHoldPublication());
            // The durable copy also protects page writes between heartbeats.
            $presence = self::getContainer()->get(LivePresence::class);
            self::assertFalse($presence->isActive('page:'.$id));
            $classicWrite = static fn (): JsonResponse => new JsonResponse([]);
            self::assertSame(423, $presence->guardPageWrite(new Request(), $page, $classicWrite)->getStatusCode());
            $client->request(Request::METHOD_GET, $edit);
            self::assertSelectorTextContains('[data-pw-page-draft] [role="status"]', 'Join collaborative mode to resume shared changes.');
            $client->jsonRequest(Request::METHOD_POST, $url, ['after' => 0], $headers + ['HTTP_IF_MATCH' => (string) $version]);
            self::assertResponseIsSuccessful();
            $joined = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsArray($joined);
            self::assertSame($snapshot, $joined['snapshot']);
            self::assertSame(['baseline' => 'Initial text', 'snapshot' => null], $joined['anchor']);

            // A classic tab or a client that missed a peer's latest change cannot replace the shared body.
            $client->submit($form, serverParameters: ['HTTP_HX_REQUEST' => 'true']);
            self::assertResponseStatusCodeSame(409);
            $form['Page[mainContent]'] = 'First live edit';
            $values = $form->getPhpValues();
            $values['_pwDraft'] = $room.':0';
            $client->request(Request::METHOD_POST, $edit, $values, server: ['HTTP_HX_REQUEST' => 'true']);
            self::assertResponseStatusCodeSame(409);
            $values['_pwDraft'] = $room.':1';
            $client->request(Request::METHOD_POST, $edit, $values, server: $shortcut ? ['HTTP_HX_REQUEST' => 'true'] : []);
            self::assertResponseStatusCodeSame($shortcut ? 204 : 302);
            $page = $em->find(Page::class, $id);
            self::assertNotNull($page);
            $em->refresh($page);
            self::assertSame('First live edit', $page->mainContent);
            self::assertSame($date, $page->publishedAt?->format('Y-m-d'));
            self::assertSame($held, $page->isHoldPublication());
            self::assertSame(200, $presence->guardPageWrite(new Request(), $page, $classicWrite)->getStatusCode());
            $state = $em->find(LiveEditingState::class, 'page:'.$id);
            self::assertNotNull($state);
            self::assertNull($state->bufferedContent);
        } finally {
            $state = $em->find(LiveEditingState::class, 'page:'.$id);
            if ($state instanceof LiveEditingState) {
                $em->remove($state);
            }
            $page = $em->find(Page::class, $id);
            if ($page instanceof Page) {
                $em->remove($page);
            }
            $em->flush();
        }
    }

    public function testCollaborationDefaultsToOffAndFollowsTheEditedSite(): void
    {
        $client = $this->loginUser();
        $client->disableReboot();

        $url = $this->generateAdminUrl('admin_page_edit', ['id' => 1]);
        $client->request(Request::METHOD_GET, $url);
        self::assertSelectorExists('[data-pw-page-draft]:not([data-auto-join])');

        $site = self::getContainer()->get(SiteRegistry::class)->findByHost('localhost.dev');
        self::assertNotNull($site);
        $site->setCustomProperty('admin_collaboration_by_default', true);
        $client->request(Request::METHOD_GET, $url);
        self::assertSelectorExists('[data-pw-page-draft][data-auto-join]');

        $site->setCustomProperty('admin_collaboration_by_default', false);
        $client->request(Request::METHOD_GET, $url);
        self::assertSelectorNotExists('[data-auto-join]');
    }

    public function testTheEditorCanReadItsSavedFormWithoutRenderingThePage(): void
    {
        $client = $this->loginUser();
        $url = $this->generateAdminUrl('admin_page_edit', ['id' => 1]);
        $full = $client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        $body = $full->filter('textarea[name="Page[mainContent]"]')->text(normalizeWhitespace: false);
        $revision = $full->filter('[data-pw-page-revision]')->attr('value');

        $snapshot = $client->request(Request::METHOD_GET, $url, ['_pw_form_snapshot' => '1']);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[data-pw-revision-snapshot]');
        self::assertSelectorNotExists('[data-pw-page-draft], #pw-page-sync-banner');
        self::assertSame($revision, $snapshot->filter('[data-pw-page-revision]')->attr('value'));
        self::assertSame($body, $snapshot->filter('textarea[name="Page[mainContent]"]')->text(normalizeWhitespace: false));
    }

    public function testSwitchToCollaborativeIsVisibleBeforeASave(): void
    {
        $client = $this->loginUser();
        $client->disableReboot();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $page = new Page();
        $page->host = 'localhost.dev';
        $page->h1 = 'Collaboration presence';
        $page->slug = 'presence-'.bin2hex(random_bytes(5));
        $page->mainContent = 'Saved body';

        $em->persist($page);
        $em->flush();

        $id = $page->id;
        self::assertNotNull($id);

        try {
            $crawler = $client->request(Request::METHOD_GET, $this->generateAdminUrl('admin_page_edit', ['id' => $id]));
            self::assertSelectorExists('.page-actions [data-pw-page-draft] button[type="button"]');
            $draft = $crawler->filter('[data-pw-page-draft]');
            $url = $draft->attr('data-url');
            $token = $draft->attr('data-token');
            $revision = $crawler->filter('[data-pw-page-revision]')->attr('value');
            self::assertIsString($url);
            self::assertIsString($token);
            self::assertIsString($revision);

            $headers = ['HTTP_X_COLLABORATION_TOKEN' => $token, 'HTTP_X_COLLABORATION_TAB' => bin2hex(random_bytes(16))];
            $ping = '/admin/page/'.$id.'/lock/ping';

            try {
                $client->jsonRequest(Request::METHOD_POST, $url, ['after' => 0], $headers + ['HTTP_IF_MATCH' => $revision]);
                self::assertResponseIsSuccessful();
                $client->jsonRequest(Request::METHOD_POST, $ping, ['tabId' => 'classic']);
                self::assertResponseIsSuccessful();
                $snapshot = json_decode((string) $client->getResponse()->getContent(), true);
                self::assertIsArray($snapshot);
                self::assertTrue($snapshot['collaborative']);
                self::assertSame([], $snapshot['participants']);
                self::assertSame($revision, $snapshot['revision']);
            } finally {
                $client->request(Request::METHOD_DELETE, $url, server: $headers);
            }

            self::assertResponseStatusCodeSame(204);
            $client->jsonRequest(Request::METHOD_POST, $ping, ['tabId' => 'classic']);
            $snapshot = json_decode((string) $client->getResponse()->getContent(), true);
            self::assertIsArray($snapshot);
            self::assertFalse($snapshot['collaborative']);

            $user = self::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'admin@example.tld']);
            self::assertNotNull($user?->apiToken);
            $client->jsonRequest(Request::METHOD_POST, '/api/pages/'.$id.'/draft', ['after' => 0], ['HTTP_AUTHORIZATION' => 'Bearer '.$user->apiToken]);
            self::assertResponseIsSuccessful();
            $client->jsonRequest(Request::METHOD_POST, $ping, ['tabId' => 'classic']);
            self::assertResponseIsSuccessful();
            $snapshot = json_decode((string) $client->getResponse()->getContent(), true);
            self::assertIsArray($snapshot);
            self::assertTrue($snapshot['collaborative']);
            self::assertSame([['id' => $user->id, 'name' => $user->username ?: 'admin', 'api' => true]], $snapshot['participants']);
        } finally {
            $state = $em->find(LiveEditingState::class, 'page:'.$id);
            if ($state instanceof LiveEditingState) {
                $em->remove($state);
            }

            $saved = $em->find(Page::class, $id);
            if ($saved instanceof Page) {
                $em->remove($saved);
            }

            $em->flush();
        }
    }

    public function testBrowserAndAgentUseTheSamePageDraft(): void
    {
        $client = $this->loginUser();
        $crawler = $client->request(Request::METHOD_GET, $this->generateAdminUrl('admin_page_edit', ['id' => 1]));
        self::assertResponseIsSuccessful();
        $draft = $crawler->filter('[data-pw-page-draft]');
        $url = $draft->attr('data-url');
        $token = $draft->attr('data-token');
        $revision = $crawler->filter('[data-pw-page-revision]')->attr('value');
        self::assertIsString($url);
        self::assertIsString($token);
        self::assertIsString($revision);

        $client->jsonRequest(Request::METHOD_POST, $url, ['after' => 0], ['HTTP_IF_MATCH' => $revision]);
        self::assertResponseStatusCodeSame(403);
        self::assertJsonStringEqualsJsonString('{"error":"invalid_token"}', (string) $client->getResponse()->getContent());
        $client->jsonRequest(Request::METHOD_POST, $url, ['after' => 0], ['HTTP_X_COLLABORATION_TOKEN' => $token, 'HTTP_IF_MATCH' => $revision]);
        self::assertResponseIsSuccessful();
        $browser = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertIsArray($browser);
        self::assertIsString($browser['room']);
        self::assertArrayHasKey('baseline', $browser);

        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'admin@example.tld']);
        self::assertNotNull($user?->apiToken);
        $client->jsonRequest(Request::METHOD_POST, '/api/pages/1/draft', ['after' => 0], ['HTTP_AUTHORIZATION' => 'Bearer '.$user->apiToken]);
        self::assertResponseIsSuccessful();
        $response = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertIsArray($response);
        self::assertSame($browser['room'], $response['room']);
        self::assertSame($revision, $response['revision']);
    }
}
