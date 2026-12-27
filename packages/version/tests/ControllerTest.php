<?php

declare(strict_types=1);

namespace Pushword\Version\Tests;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Admin\Tests\AbstractAdminTestClass;
use Pushword\Core\Entity\EntityClassRegistry;
use Pushword\Core\Entity\Page;
use Pushword\Core\Entity\User;
use Pushword\Core\Service\RevisionCalculator;
use Pushword\Snippet\Entity\Snippet;
use Pushword\Version\Entity\VersionLog;
use Pushword\Version\Versionner;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Translation\LocaleSwitcher;

#[Group('integration')]
final class ControllerTest extends AbstractAdminTestClass
{
    private function buildVersionner(string $storageDir, EntityManagerInterface $em, SerializerInterface $serializer): Versionner
    {
        return new Versionner($storageDir, $em, $serializer, new RevisionCalculator($serializer));
    }

    private function buildPlainSerializer(): Serializer
    {
        return new Serializer([new DateTimeNormalizer(), new ObjectNormalizer()], ['json' => new JsonEncoder()]);
    }

    public function testLogin(): void
    {
        $client = $this->loginUser();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $page = $em->getRepository(Page::class)->findOneBy(['host' => 'localhost.dev'])
            ?? $em->getRepository(Page::class)->findOneBy([]);
        self::assertNotNull($page, 'At least one page should exist');

        /** @var int $pageId */
        $pageId = $page->id;
        self::assertGreaterThan(0, $pageId);

        /** @var string $storageDir */
        $storageDir = self::getContainer()->getParameter('pw.pushword_version.storage_dir');
        $versionner = $this->buildVersionner($storageDir, $em, $this->buildPlainSerializer());

        // Clear stale version files from other tests in the same ParaTest worker
        $versionner->reset('page', $pageId);

        // Update the page to trigger version creation via the Doctrine postUpdate listener
        $page->title .= ' (version test)';
        $em->flush();

        $router = self::getContainer()->get('router');

        $pageVersions = $versionner->getVersions('page', $pageId);
        self::assertNotEmpty($pageVersions, 'Page should have at least one version');
        $version = $pageVersions[0];
        $loadToken = $this->csrfToken($client, 'version_load_page_'.$pageId);
        $resetToken = $this->csrfToken($client, 'version_reset_page_'.$pageId);

        // Test admin routes (these require EasyAdmin context via admin dashboard)
        $listUrl = $router->generate('admin_version_list', ['type' => 'page', 'id' => $pageId]);
        $client->request(Request::METHOD_GET, $listUrl);
        $listContent = (string) $client->getResponse()->getContent();
        self::assertSame(200, $client->getResponse()->getStatusCode(), $listContent);
        // The page_actions block must actually render (wrong block names are silently dropped).
        $editUrl = $router->generate('admin_page_edit', ['entityId' => $pageId]);
        self::assertStringContainsString($editUrl, $listContent, 'list page links back to the page edit screen');
        self::assertSelectorTextContains('thead', 'Revision');

        $loadUrl = $router->generate('admin_version_load', ['type' => 'page', 'id' => $pageId, 'version' => $version]);
        $client->request(Request::METHOD_GET, $loadUrl);
        self::assertContains($client->getResponse()->getStatusCode(), [Response::HTTP_NOT_FOUND, Response::HTTP_METHOD_NOT_ALLOWED]);
        $client->request(Request::METHOD_POST, $loadUrl, ['_token' => $loadToken]);
        self::assertSame(302, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());

        $resetUrl = $router->generate('admin_version_reset', ['type' => 'page', 'id' => $pageId]);
        $client->request(Request::METHOD_GET, $resetUrl);
        self::assertContains($client->getResponse()->getStatusCode(), [Response::HTTP_NOT_FOUND, Response::HTTP_METHOD_NOT_ALLOWED]);
        $client->request(Request::METHOD_POST, $resetUrl, ['_token' => $resetToken]);
        self::assertSame(302, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        $action = $em->getConnection()->fetchOne('SELECT action FROM version_log WHERE type = ? AND entity_id = ? ORDER BY id DESC', ['page', $pageId]);
        self::assertSame(VersionLog::ACTION_RESET, $action, 'erasing the history leaves a trace');
    }

    public function testPageHistoryComparesWithPreviousRevisionWhileReviewUsesLastLiveVersion(): void
    {
        $client = $this->loginUser();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $page = new Page();
        $page->host = 'localhost.dev';
        $page->slug = 'review-route-'.uniqid();
        $page->mainContent = 'first';

        $em->persist($page);
        $em->flush();

        $id = (int) $page->id;

        $versionner = self::getContainer()->get(Versionner::class);
        $versionner->reset('page', $id);

        $page->mainContent = 'second';
        $em->flush(); // v1 — live
        $page->title = 'Archived SEO title';
        $page->editMessage = 'Archive test edit';
        $page->setHoldPublication(true);
        $page->mainContent = 'third';

        $em->flush(); // v2 — previous revision
        $page->h1 = 'Archived page title';
        $page->mainContent = 'fourth';

        $latestEditor = new User();
        $latestEditor->email = 'diff-editor-'.uniqid().'@example.test';

        $em->persist($latestEditor);
        $tokenStorage = self::getContainer()->get('security.token_storage');
        $previousToken = $tokenStorage->getToken();
        $tokenStorage->setToken(new UsernamePasswordToken($latestEditor, 'main', $latestEditor->getRoles()));
        $em->flush(); // v3 — mirrors current
        $tokenStorage->setToken($previousToken);

        $versions = $versionner->getVersions('page', $id);
        sort($versions);
        self::assertCount(3, $versions);

        $router = self::getContainer()->get('router');

        $client->request(Request::METHOD_GET, $router->generate('admin_version_list', ['type' => 'page', 'id' => $id]));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.pw-list-title', 'Archived page title');
        self::assertSelectorTextContains('tbody', 'Archived SEO title');
        self::assertSelectorTextContains('tbody', $page->slug);
        self::assertSelectorTextContains('tbody', 'Archive test edit');
        self::assertSelectorTextContains('tbody', 'admin@example.tld');
        self::assertSelectorExists('tbody .badge');
        self::assertSelectorTextContains('tbody button[type="submit"]', 'Restore #3');

        $editUrl = $this->generateAdminUrl('admin_page_edit', ['id' => $id]);
        $client->request(Request::METHOD_GET, $editUrl);
        $client->clickLink('See history');
        self::assertResponseRedirects($router->generate('admin_version_compare', [
            'type' => 'page',
            'id' => $id,
            'versionLeft' => $versions[1],
            'versionRight' => 'current',
        ]));
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(3, '.version-history li');
        self::assertSelectorCount(1, '.version-history a[aria-current]');
        self::assertSelectorExists('.version-history a[aria-current][href$="/compare/'.$versions[1].'/current"]');
        self::assertSelectorTextContains('.version-history a[aria-current]', 'Archive test edit');
        self::assertSelectorTextSame('#version-summary', '3 changes');
        self::assertSelectorTextContains('#version-field-h1 ins', 'Archived page title');
        self::assertSelectorTextContains('#version-changes', 'fourth');
        self::assertSelectorExists('[data-version-restore-field="h1"]');
        self::assertSelectorExists('#version-bar[hidden]');
        self::assertSelectorTextContains('label[for="left-h1"]', 'Before');
        self::assertSelectorTextContains('label[for="field-h1"]', 'After');
        self::assertSelectorExists('#left-h1[readonly][placeholder="Empty"]');
        self::assertSelectorTextSame('#field-h1', 'Archived page title');
        self::assertSelectorTextSame('#version-left-editor', 'By admin@example.tld');
        self::assertSelectorTextSame('#version-right-editor', 'By '.$latestEditor->email);

        $client->request(Request::METHOD_GET, $router->generate('admin_version_compare', [
            'type' => 'page',
            'id' => $id,
            'versionLeft' => $versions[2],
            'versionRight' => $versions[0],
        ]));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('#version-left-editor', 'By '.$latestEditor->email);
        self::assertSelectorTextSame('#version-right-editor', 'By admin@example.tld');
        self::assertSelectorExists('[data-version-change]');
        self::assertSelectorNotExists('[data-version-restore], [data-version-restore-field], #version-bar');
        self::assertSelectorExists('#field-h1[readonly]');

        $reviewUrl = $router->generate('admin_version_review', ['type' => 'page', 'id' => $id]);
        $client->request(Request::METHOD_GET, $reviewUrl);
        self::assertSame(302, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        $location = (string) $client->getResponse()->headers->get('Location');
        self::assertStringContainsString('/compare/'.$versions[0].'/current', $location);

        // The page list exposes the per-row "review changes" action (wired via the
        // optional PageCrudExtension).
        $client->request(Request::METHOD_GET, $this->generateAdminUrl('admin_page_list'));
        self::assertSame(200, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        self::assertStringContainsString('Review changes', (string) $client->getResponse()->getContent(), 'the page list renders the version review action');

        $versionner->reset('page', $id);
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $em->remove($em->getRepository(Page::class)->find($id) ?? $page);

        $persistedEditor = $em->getRepository(User::class)->findOneBy(['email' => $latestEditor->email]);
        self::assertNotNull($persistedEditor);
        $em->remove($persistedEditor);
        $em->flush();
    }

    public function testPageHistoryFallsBackToListWithoutSnapshots(): void
    {
        $client = $this->loginUser();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $page = new Page();
        $page->host = 'localhost.dev';
        $page->slug = 'review-empty-'.uniqid();
        $page->mainContent = 'only';

        $em->persist($page);
        $em->flush();

        $id = (int) $page->id;

        $versionner = self::getContainer()->get(Versionner::class);
        $versionner->reset('page', $id); // wipe history so there is nothing to compare against

        $router = self::getContainer()->get('router');

        $client->request(Request::METHOD_GET, $this->generateAdminUrl('admin_page_edit', ['id' => $id]));
        $client->clickLink('See history');
        self::assertResponseRedirects($router->generate('admin_version_list', ['type' => 'page', 'id' => $id]));
        $crawler = $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#main', 'No version available.');
        self::assertSelectorNotExists('#main table');
        self::assertSame($this->generateAdminUrl('admin_page_edit', ['id' => $id]), $crawler->selectLink('Edit page')->attr('href'));

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $em->remove($em->getRepository(Page::class)->find($id) ?? $page);
        $em->flush();
    }

    public function testCurrentPageWithoutAnEditorShowsUnknownAuthor(): void
    {
        $client = $this->loginUser();
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $tokenStorage = self::getContainer()->get('security.token_storage');
        $token = $tokenStorage->getToken();
        $tokenStorage->setToken(null);

        $page = new Page();
        $page->host = 'localhost.dev';
        $page->slug = 'version-without-editor-'.uniqid();

        $em->persist($page);
        $em->flush();

        $tokenStorage->setToken($token);

        $id = (int) $page->id;
        $versionner = self::getContainer()->get(Versionner::class);
        $version = $versionner->getLatestVersion('page', $id);
        self::assertNotNull($version);

        $client->request(Request::METHOD_GET, self::getContainer()->get('router')->generate('admin_version_compare', [
            'type' => 'page',
            'id' => $id,
            'versionLeft' => $version,
            'versionRight' => 'current',
        ]));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('#version-right-editor', 'Unknown author');

        $versionner->reset('page', $id);
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $em->remove($em->getRepository(Page::class)->find($id) ?? $page);
        $em->flush();
    }

    public function testSnippetVersionRoutes(): void
    {
        $client = $this->loginUser();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $snippet = new Snippet();
        $snippet->host = 'localhost.dev';
        $snippet->slug = 'version-route-'.uniqid();
        $snippet->name = 'Snippet version route';
        $snippet->content = 'init';

        $em->persist($snippet);
        $em->flush();

        $router = self::getContainer()->get('router');

        /** @var string $storageDir */
        $storageDir = self::getContainer()->getParameter('pw.pushword_version.storage_dir');
        $versionner = $this->buildVersionner($storageDir, $em, self::getContainer()->get('serializer'));

        // ParaTest workers share the version storage dir but each has its own DB,
        // so a sibling worker may have written stale versions under the same id.
        // Reset before creating the snapshots this test asserts on.
        $versionner->reset('snippet', (int) $snippet->id);

        $snippet->content = 'first';
        $em->flush();

        $snippet->content = 'second';
        $em->flush();

        $versions = $versionner->getVersions('snippet', (int) $snippet->id);
        self::assertCount(2, $versions);
        $files = new Filesystem();
        $oldFile = $storageDir.'/snippet/'.$snippet->id.'/'.$versions[0];
        $originalJson = gzdecode($files->readFile($oldFile));
        self::assertIsString($originalJson);
        $files->dumpFile($oldFile, $originalJson);
        $token = $this->csrfToken($client, 'version_load_snippet_'.$snippet->id);

        $listUrl = $router->generate('admin_version_list', ['type' => 'snippet', 'id' => $snippet->id]);
        $client->request(Request::METHOD_GET, $listUrl);
        self::assertSame(200, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        self::assertSelectorTextContains('.pw-list-title', 'Snippet version route');

        $compareUrl = $router->generate('admin_version_compare', ['type' => 'snippet', 'id' => $snippet->id, 'versionLeft' => $versions[0], 'versionRight' => 'current']);
        $client->request(Request::METHOD_GET, $compareUrl);
        self::assertSame(200, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        self::assertSelectorTextSame('#version-left-editor', 'Unknown author');
        self::assertSelectorTextSame('#version-right-editor', 'Unknown author');
        self::assertSelectorTextSame('#version-summary', '2 changes');
        self::assertSelectorTextContains('.version-change del', 'first');
        self::assertSelectorTextContains('.version-change ins', 'second');
        self::assertSelectorTextSame('#field-name', 'Snippet version route');

        $loadUrl = $router->generate('admin_version_load', ['type' => 'snippet', 'id' => $snippet->id, 'version' => $versions[0]]);
        $client->request(Request::METHOD_POST, $loadUrl, ['_token' => $token]);
        self::assertSame(302, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());

        $versionner->reset('snippet', (int) $snippet->id);
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $restored = $em->getRepository(Snippet::class)->find($snippet->id);
        self::assertSame('first', $restored?->content);
        $em->remove($restored);
        $em->flush();
    }

    public function testSnippetSaveCompareWritesEditedFields(): void
    {
        $client = $this->loginUser();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $snippet = new Snippet();
        $snippet->host = 'localhost.dev';
        $snippet->slug = 'save-compare-'.uniqid();
        $snippet->name = 'Before';
        $snippet->content = 'before content';

        $em->persist($snippet);
        $em->flush();

        $router = self::getContainer()->get('router');

        $saveUrl = $router->generate('admin_version_save_compare', ['type' => 'snippet', 'id' => $snippet->id]);
        $client->request(Request::METHOD_POST, $saveUrl, [
            '_token' => $this->csrfToken($client, 'version_save_snippet_'.$snippet->id),
            'content' => 'after content',
            'name' => 'After',
            'slug' => $snippet->slug,
        ]);
        self::assertSame(302, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $em->clear();

        $updated = $em->getRepository(Snippet::class)->find($snippet->id);
        self::assertNotNull($updated);
        self::assertSame('after content', $updated->content);
        self::assertSame('After', $updated->name);

        /** @var string $storageDir */
        $storageDir = self::getContainer()->getParameter('pw.pushword_version.storage_dir');
        $this->buildVersionner($storageDir, $em, self::getContainer()->get('serializer'))->reset('snippet', (int) $snippet->id);
        $em->remove($updated);
        $em->flush();
    }

    public function testSaveCompareWritesCustomPropertiesFromYaml(): void
    {
        $client = $this->loginUser();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $snippet = new Snippet();
        $snippet->host = 'localhost.dev';
        $snippet->slug = 'cp-compare-'.uniqid();
        $snippet->name = 'CP';
        $snippet->content = 'content';
        $snippet->setCustomProperty('foo', 'bar');

        $em->persist($snippet);
        $em->flush();

        $router = self::getContainer()->get('router');

        // The compare view exposes the existing custom property as YAML.
        $payload = $this->postChanges($client, 'snippet', (int) $snippet->id, 'current');
        self::assertStringContainsString('foo: bar', $payload['fields']['unmanagedPropertiesAsYaml']);

        // Saving from the compare view merges the edited YAML back into customProperties.
        $saveUrl = $router->generate('admin_version_save_compare', ['type' => 'snippet', 'id' => $snippet->id]);
        $client->request(Request::METHOD_POST, $saveUrl, [
            '_token' => $this->csrfToken($client, 'version_save_snippet_'.$snippet->id),
            'content' => 'content',
            'name' => 'CP',
            'slug' => $snippet->slug,
            'unmanagedPropertiesAsYaml' => "foo: baz\nnewKey: value",
        ]);
        self::assertSame(302, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $em->clear();

        $updated = $em->getRepository(Snippet::class)->find($snippet->id);
        self::assertNotNull($updated);
        self::assertSame('baz', $updated->getCustomProperty('foo'), 'edited custom property is updated');
        self::assertSame('value', $updated->getCustomProperty('newKey'), 'new custom property is added');

        /** @var string $storageDir */
        $storageDir = self::getContainer()->getParameter('pw.pushword_version.storage_dir');
        $this->buildVersionner($storageDir, $em, self::getContainer()->get('serializer'))->reset('snippet', (int) $snippet->id);
        $em->remove($updated);
        $em->flush();
    }

    public function testOneBlockIsTakenBackThenSavedWithoutTouchingTheOthers(): void
    {
        $client = $this->loginUser();
        [$id, $version] = $this->pageWithTwoVersions(
            "Intro stays here.\n\nThe old blue door.\n\nGone later.",
            "Intro stays here.\n\nThe new blue door.\n\n- Added",
        );
        $router = self::getContainer()->get('router');

        // Comparing the current page writes nothing and needs no submitted copy.
        $payload = $this->postChanges($client, 'page', $id, $version);
        self::assertSame("Intro stays here.\n\nThe new blue door.\n\n- Added", $payload['fields']['mainContent']);
        self::assertStringContainsString('3 changes', $payload['html']);

        // A value that is not a text is ignored, the page's own stands.
        $ignored = $this->postChanges($client, 'page', $id, $version, ['mainContent' => ['forged']]);
        self::assertSame($payload['fields']['mainContent'], $ignored['fields']['mainContent']);

        // Block 1 is the edited paragraph; the submitted copy has another pending edit.
        $working = "Intro stays here, edited.\n\nThe new blue door.\n\n- Added";
        $payload = $this->postChanges($client, 'page', $id, $version, ['mainContent' => $working, 'restore' => '1']);
        self::assertSame("Intro stays here, edited.\n\nThe old blue door.\n\n- Added", $payload['fields']['mainContent']);
        self::assertStringContainsString('data-version-restore="0"', $payload['html']);
        self::assertStringNotContainsString('data-version-restore="1"', $payload['html']);

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $em->clear();
        $page = $em->getRepository(Page::class)->find($id);
        self::assertSame("Intro stays here.\n\nThe new blue door.\n\n- Added", $page?->mainContent, 'nothing is written before saving');

        $save = [
            ...$payload['fields'],
            '_token' => $this->csrfToken($client, 'version_save_page_'.$id),
            'revision' => self::getContainer()->get(RevisionCalculator::class)->compute($page),
        ];
        $saveUrl = $router->generate('admin_version_save_compare', ['type' => 'page', 'id' => $id]);
        $client->xmlHttpRequest(Request::METHOD_POST, $saveUrl, $save);
        self::assertResponseIsSuccessful();
        self::assertSame(
            ['url' => $router->generate('admin_page_edit', ['entityId' => $id])],
            json_decode((string) $client->getResponse()->getContent(), true),
        );
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $em->clear();
        self::assertSame($payload['fields']['mainContent'], $em->getRepository(Page::class)->find($id)?->mainContent);

        // The same form again: the page moved on since it was opened.
        $client->xmlHttpRequest(Request::METHOD_POST, $saveUrl, ['mainContent' => 'overwritten'] + $save);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertStringContainsString('nothing was written', (string) $client->getResponse()->getContent());
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $em->clear();
        self::assertSame($payload['fields']['mainContent'], $em->getRepository(Page::class)->find($id)?->mainContent);

        $this->deletePage($id);
    }

    public function testAWorkingCopyIsNotComparedWithoutItsToken(): void
    {
        $client = $this->loginUser();
        [$id, $version] = $this->pageWithTwoVersions('one', 'two');

        $url = self::getContainer()->get('router')->generate('admin_version_changes', ['type' => 'page', 'id' => $id, 'version' => $version]);
        $client->request(Request::METHOD_POST, $url, ['mainContent' => 'three']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->deletePage($id);
    }

    public function testAPageThatHoldsAScriptCannotRunItInTheComparison(): void
    {
        $client = $this->loginUser();
        [$id, $version] = $this->pageWithTwoVersions('one', "</script><script>alert(1)</script>\n\n<img src=\"x\" onerror=\"alert(2)\">");

        $client->request(Request::METHOD_GET, self::getContainer()->get('router')->generate('admin_version_compare', [
            'type' => 'page',
            'id' => $id,
            'versionLeft' => $version,
            'versionRight' => 'current',
        ]));
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#version-changes script, #version-changes [onerror]');
        self::assertStringNotContainsString('<script>alert(1)', (string) $client->getResponse()->getContent());

        $this->deletePage($id);
    }

    public function testAnEditorGoesBackToAVersionButOnlyAnAdminErasesTheHistory(): void
    {
        $client = $this->loginUser();
        [$id, $version] = $this->pageWithTwoVersions("one\n\nthe old blue door", "one\n\nthe new blue door");
        $versionner = self::getContainer()->get(Versionner::class);
        $latest = $versionner->getLatestVersion('page', $id);
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $userClass = EntityClassRegistry::getUserClass();
        $editor = new $userClass();
        $editor->email = 'editor-'.uniqid().'@example.test';
        $editor->setRoles(['ROLE_EDITOR']);
        $em->persist($editor);
        $em->flush();
        $client->loginUser($editor);

        $route = static fn (string $name, array $parameters = []): string => self::getContainer()->get('router')
            ->generate('admin_version_'.$name, ['type' => 'page', 'id' => $id, ...$parameters]);

        $crawler = $client->request(Request::METHOD_GET, $route('list'));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('form[action="'.$route('load', ['version' => $version]).'"]'));

        $client->request(Request::METHOD_GET, $route('review', ['previous' => 1]));
        self::assertResponseRedirects($route('compare', ['versionLeft' => $version, 'versionRight' => 'current']));
        $crawler = $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-version-restore]'));
        self::assertCount(1, $crawler->filter('[data-bs-target="#restore-version-modal"]'));

        $payload = $this->postChanges($client, 'page', $id, $version, ['restore' => '1']);
        self::assertSame("one\n\nthe old blue door", $payload['fields']['mainContent']);
        $client->request(Request::METHOD_POST, $route('save_compare'), [
            ...$payload['fields'],
            '_token' => $this->csrfToken($client, 'version_save_page_'.$id),
        ]);
        self::assertResponseRedirects();
        $content = static fn (): mixed => $em->getConnection()->fetchOne('SELECT main_content FROM page WHERE id = ?', [$id]);
        self::assertSame("one\n\nthe old blue door", $content());

        $client->request(Request::METHOD_POST, $route('load', ['version' => $latest]), ['_token' => $this->csrfToken($client, 'version_load_page_'.$id)]);
        self::assertResponseRedirects();
        self::assertSame("one\n\nthe new blue door", $content());

        $versions = $versionner->getVersions('page', $id);
        $client->request(Request::METHOD_POST, $route('reset'), ['_token' => $this->csrfToken($client, 'version_reset_page_'.$id)]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame($versions, $versionner->getVersions('page', $id));

        $this->deletePage($id);
        $stored = $em->find($userClass, $editor->id);
        self::assertInstanceOf($userClass, $stored);
        $em->remove($stored);
        $em->flush();
    }

    /** The journal keeps telling of versions the retention rules erased, and of pages since deleted. */
    public function testTheJournalOnlyLinksToVersionsThatCanStillBeCompared(): void
    {
        $client = $this->loginUser();
        [$id, $version] = $this->pageWithTwoVersions('before', 'after');
        $versionner = self::getContainer()->get(Versionner::class);
        self::assertTrue($versionner->hasVersion('page', $id, $version));
        self::assertFalse($versionner->hasVersion('page', $id, 'gone'));

        $links = static fn (): int => $client->request(Request::METHOD_GET, '/admin/version-log?sort[id]=DESC')
            ->filter('a.action-versionLogDiff[href*="/page/'.$id.'/"]')->count();
        self::assertSame(2, $links());

        $versionner->reset('page', $id);
        self::assertSame(0, $links());

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $page = $em->getRepository(Page::class)->find($id);
        self::assertInstanceOf(Page::class, $page);
        $page->mainContent = 'after all';
        $em->flush();
        self::assertSame(1, $links());

        $em->getConnection()->executeStatement('DELETE FROM page WHERE id = :id', ['id' => $id]);
        self::assertSame(0, $links(), 'the snapshot is there, the page is not');

        $versionner->reset('page', $id);
    }

    /** The labels over the compared images are CSS strings: a JSON escape prints as is there. */
    public function testAccentedImageLabelsAreEscapedForCss(): void
    {
        self::bootKernel();
        $css = self::getContainer()->get(LocaleSwitcher::class)->runWithLocale(
            'fr',
            static fn (): string => self::getContainer()->get('twig')->render('@PushwordVersion/_changes_styles.html.twig'),
        );

        self::assertStringContainsString('content: "Supprim\\E9 "', $css);
        self::assertStringContainsString('content: "Ajout\\E9 "', $css);
    }

    /** @return array{int, string} the page id and its older version */
    private function pageWithTwoVersions(string $before, string $after): array
    {
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $page = new Page();
        $page->host = 'localhost.dev';
        $page->slug = 'compare-'.bin2hex(random_bytes(5));
        $page->mainContent = 'seed';

        $em->persist($page);
        $em->flush();

        $id = (int) $page->id;
        $versionner = self::getContainer()->get(Versionner::class);
        $versionner->reset('page', $id);

        $page->mainContent = $before;
        $em->flush();
        $version = $versionner->getLatestVersion('page', $id);
        self::assertNotNull($version);

        $page->mainContent = $after;
        $em->flush();

        return [$id, $version];
    }

    private function deletePage(int $id): void
    {
        self::getContainer()->get(Versionner::class)->reset('page', $id);
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $page = $em->getRepository(Page::class)->find($id);
        self::assertNotNull($page);
        $em->remove($page);
        $em->flush();
    }

    /**
     * @param array<string, string|list<string>> $values
     *
     * @return array{fields: array<string, string>, html: string}
     */
    private function postChanges(KernelBrowser $client, string $type, int $id, string $version, array $values = []): array
    {
        $client->xmlHttpRequest(
            Request::METHOD_POST,
            self::getContainer()->get('router')->generate('admin_version_changes', ['type' => $type, 'id' => $id, 'version' => $version]),
            [...$values, '_token' => $this->csrfToken($client, 'version_save_'.$type.'_'.$id)],
        );
        self::assertResponseIsSuccessful();

        /** @var array{fields: array<string, string>, html: string} $payload */
        $payload = json_decode((string) $client->getResponse()->getContent(), true);

        return $payload;
    }
}
