<?php

declare(strict_types=1);

namespace Pushword\Version\Tests;

use DateTime;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Override;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Pushword\Admin\Tests\AbstractAdminTestClass;
use Pushword\Core\Entity\Page;
use Pushword\Core\EventListener\PageListener;
use Pushword\Snippet\Entity\Snippet;
use Pushword\Version\Entity\VersionLog;
use Pushword\Version\Versionner;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

#[Group('integration')]
final class RestoreTest extends AbstractAdminTestClass
{
    private KernelBrowser $browser;

    private Versionner $versionner;

    /** @var list<int> */
    private array $pages = [];

    #[Override]
    protected function setUp(): void
    {
        $this->browser = $this->loginUser();
        $this->browser->disableReboot();
        $this->versionner = self::getContainer()->get(Versionner::class);
    }

    protected function tearDown(): void
    {
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        foreach ($this->pages as $id) {
            $this->versionner->reset('page', $id);
            $em->getConnection()->executeStatement('DELETE FROM version_log WHERE type = ? AND entity_id = ?', ['page', $id]);
            $em->getConnection()->executeStatement('DELETE FROM page WHERE id = ?', [$id]);
        }
        parent::tearDown();
    }

    public function testARestorationIsAVersionThatSaysWhereItComesFromAndCanBeUndone(): void
    {
        $id = $this->page(['A', 'B', 'C']);
        [$a, , $c] = $this->versions($id);

        $this->open('list', $id);
        self::assertSelectorTextContains('tbody tr:first-child .badge', 'Current version');
        self::assertSelectorNotExists('tbody tr:first-child form');
        self::assertSelectorCount(2, 'tbody form[data-version-load]');

        $this->browser->submitForm('Restore #1');
        self::assertResponseRedirects();
        self::assertSame('A', $this->content($id));
        $versions = $this->versions($id);
        self::assertCount(4, $versions);
        $restored = $versions[3];
        $metadata = $this->versionner->metadataOf('page', $id, $restored);
        self::assertSame($a, $metadata['restoredFrom'] ?? null);
        self::assertSame('', $metadata['editMessage'] ?? null, 'what was said of A when it was written is not why it comes back');
        self::assertSame('admin@example.tld', $this->versionner->editorOf('page', $id, $restored));

        $this->browser->followRedirect();
        self::assertSelectorTextContains('#flash-messages', 'Version restored.');
        $undo = $this->browser->getCrawler()->filter('#flash-messages form')->form();

        $this->open('list', $id);
        self::assertSelectorTextContains('tbody tr:first-child .badge', 'Current version');
        $label = 'tbody tr:first-child [data-version-restored-from="'.$a.'"]';
        self::assertSelectorTextContains($label, 'Restored from the version of');
        self::assertSelectorExists($label.' a[href$="/compare/'.$a.'/current"]');
        self::assertSelectorTextContains('tbody tr:last-child', 'message of A');

        $this->open('compare', $id, ['versionLeft' => $c]);
        self::assertSelectorTextContains('.version-history li:first-child', 'Restored from the version of');
        self::assertSelectorNotExists('.version-history a a');

        $this->browser->submit($undo);
        self::assertResponseRedirects();
        self::assertSame('C', $this->content($id));
        $versions = $this->versions($id);
        self::assertCount(5, $versions);
        self::assertSame($c, $this->versionner->metadataOf('page', $id, $versions[4])['restoredFrom'] ?? null);
    }

    public function testTheActivityLogTellsWhatWasRestored(): void
    {
        $id = $this->page(['A', 'B']);
        [$a] = $this->versions($id);
        $this->restore($id, $a);

        $logs = self::getContainer()->get('doctrine.orm.default_entity_manager')->getRepository(VersionLog::class)
            ->findBy(['type' => 'page', 'entityId' => $id, 'action' => VersionLog::ACTION_RESTORED]);
        self::assertCount(1, $logs);
        self::assertSame([$a, $this->versions($id)[2], 'admin@example.tld'], [$logs[0]->restoredFrom, $logs[0]->version, $logs[0]->editor]);

        $this->browser->request(Request::METHOD_GET, '/admin/version-log');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('td[data-column="action"]:contains("Restored")', 'Restored from the version of '.new DateTime()->format('M j, Y'));
        self::assertSelectorTextSame('td[data-column="action"]:contains("Updated")', 'Updated');
    }

    public function testAnEditAfterARestorationIsComparedWithIt(): void
    {
        $id = $this->page(['A', 'B', 'C']);
        $this->restore($id, $this->versions($id)[0]);
        $restored = $this->versions($id)[3];
        $this->edit($id, static function (Page $page): void { $page->mainContent = 'A, corrected'; });

        self::assertSame($restored, $this->versionner->pickComparisonVersion('page', $id, preferLiveVersion: false));
        self::assertArrayNotHasKey('restoredFrom', $this->versionner->metadataOf('page', $id, $this->versions($id)[4]));
    }

    public function testAHeldDraftIsReviewedAgainstTheVersionThatWasRestored(): void
    {
        $id = $this->page(['live 1', 'live 2']);
        $this->restore($id, $this->versions($id)[0]);
        $this->edit($id, static function (Page $page): void {
            $page->setHoldPublication(true);
            $page->mainContent = 'live 1, drafted';
        });

        self::assertSame($this->versions($id)[2], $this->versionner->pickComparisonVersion('page', $id));
    }

    public function testWhatNoVersionHeldYetIsKeptBeforeBeingReplaced(): void
    {
        $id = $this->page(['A', 'B']);
        [$a] = $this->versions($id);
        // As a collaborative session does between two checkpoints.
        $connection = self::getContainer()->get('doctrine.orm.default_entity_manager')->getConnection();
        $editor = $connection->fetchOne('SELECT id FROM '.$connection->quoteSingleIdentifier('user').' WHERE email = ?', ['admin@example.tld']);
        $connection->update('page', ['main_content' => 'typed since', 'edited_by_id' => $editor], ['id' => $id]);
        $this->open('list', $id);
        self::assertSelectorTextNotContains('tbody', 'Current version');

        $this->restore($id, $a);

        $versions = $this->versions($id);
        self::assertCount(4, $versions);
        $kept = $this->versionner->populate(new Page(false), 'page', $id, $versions[2]);
        self::assertInstanceOf(Page::class, $kept);
        self::assertSame('typed since', $kept->mainContent);
        self::assertSame('admin@example.tld', $this->versionner->editorOf('page', $id, $versions[2]), 'under the name of who typed it');
        $this->browser->followRedirect();
        self::assertSelectorExists('#flash-messages form[action$="/'.$versions[2].'"]');
    }

    public function testARestorationOutlivesItsSource(): void
    {
        $id = $this->page(['A', 'B']);
        [$a] = $this->versions($id);
        $this->restore($id, $a);
        /** @var string $storage */
        $storage = self::getContainer()->getParameter('pw.pushword_version.storage_dir');
        new Filesystem()->remove($storage.'/'.$id.'/'.$a);

        $this->open('list', $id);
        self::assertSelectorTextContains('tbody [data-version-restored-from="'.$a.'"]', 'Restored from the version of');
        self::assertSelectorNotExists('tbody [data-version-restored-from="'.$a.'"] a');
    }

    #[TestWith(['now', false, 'now', false, 'This version will be online.'])]
    #[TestWith(['now', true, 'now', false, 'This version will be online.'], 'released from hold')]
    #[TestWith(['now', false, null, false, 'The page will be unpublished.'])]
    #[TestWith([null, false, null, false, 'The page stays offline for now.'])]
    #[TestWith([null, false, 'now', false, 'The page will be published.'])]
    #[TestWith(['now', false, 'now', true, 'Publication will be on hold.'])]
    public function testTheConfirmationTellsWhatVisitorsWillSee(?string $current, bool $held, ?string $target, bool $targetHeld, string $effect): void
    {
        $id = $this->page(['A', 'B'], static function (Page $page, int $index) use ($current, $held, $target, $targetHeld): void {
            $date = 0 === $index ? $target : $current;
            $page->publishedAt = null === $date ? null : new DateTime('-1 hour');
            $page->setHoldPublication(0 === $index ? $targetHeld : $held);
        });
        [$a] = $this->versions($id);

        $this->open('list', $id);
        self::assertSelectorExists('form[data-version-load="'.$a.'"][data-version-effect="'.$effect.'"]');
        $this->open('compare', $id, ['versionLeft' => $a]);
        self::assertSelectorExists('form[data-version-load="'.$a.'"][data-version-effect="'.$effect.'"]');
        self::assertSelectorExists('#restore-version-modal #restore-version-effect');

        $this->restore($id, $a);
        $page = $this->find($id);
        self::assertSame([null !== $target, $targetHeld], [$page->isPublished(), $page->isHoldPublication()]);
    }

    public function testASnapshotWithoutPublicationDatesLeavesThePublicationAsItIs(): void
    {
        $id = $this->page(['A', 'B'], static function (Page $page, int $index): void {
            $page->publishedAt = 0 === $index ? new DateTime('-1 hour') : null;
        });
        [$a] = $this->versions($id);
        /** @var string $storage */
        $storage = self::getContainer()->getParameter('pw.pushword_version.storage_dir');
        $file = $storage.'/'.$id.'/'.$a;
        /** @var array<string, mixed> $snapshot */
        $snapshot = json_decode((string) gzdecode((string) file_get_contents($file)), true, flags: \JSON_THROW_ON_ERROR);
        unset($snapshot['publishedAt'], $snapshot['holdPublicationAt']);
        new Filesystem()->dumpFile($file, (string) gzencode(json_encode($snapshot, \JSON_THROW_ON_ERROR)));

        $this->open('list', $id);
        self::assertSelectorExists('form[data-version-load="'.$a.'"][data-version-effect="The page stays offline for now."]');

        $this->restore($id, $a);
        self::assertSame('A', $this->content($id));
        self::assertFalse($this->find($id)->isPublished());
    }

    public function testARestorationLoggedByAnOlderReleaseNamesNoSource(): void
    {
        $id = $this->page(['A']);
        $this->versionner->logActivity('page', $this->find($id), $this->versions($id)[0], VersionLog::ACTION_RESTORED, 'admin@example.tld');
        $this->browser = $this->loginUser();

        $this->browser->request(Request::METHOD_GET, '/admin/version-log');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('td[data-column="action"]:contains("Restored")', 'Restored');
    }

    public function testTheCurrentVersionIsNotOfferedForRestoration(): void
    {
        $id = $this->page(['A', 'B']);
        $this->open('compare', $id, ['versionLeft' => $this->versions($id)[1]]);
        self::assertSelectorNotExists('form[data-version-load]');
        self::assertSelectorTextContains('.version-history li:first-child .badge', 'Current version');
    }

    public function testARestorationIsRefusedOverANewerSave(): void
    {
        $id = $this->page(['A', 'B']);
        $form = $this->open('list', $id)->filter('form[data-version-load]')->form();
        $this->edit($id, static function (Page $page): void { $page->mainContent = 'Saved by a colleague'; });

        $this->browser->submit($form);
        self::assertResponseRedirects();
        $this->browser->followRedirect();
        self::assertSelectorTextContains('#flash-messages', 'Nothing was restored: the content was saved in the meantime.');
        self::assertSame('Saved by a colleague', $this->content($id));
        self::assertCount(3, $this->versions($id));
    }

    public function testARestorationIsRefusedWhenAnotherPageTookItsAddress(): void
    {
        $slug = 'restore-taken-'.bin2hex(random_bytes(4));
        $id = $this->page(['A', 'B'], static function (Page $page, int $index) use ($slug): void {
            $page->slug = 0 === $index ? $slug : $slug.'-moved';
        });
        [$a] = $this->versions($id);
        $connection = self::getContainer()->get('doctrine.orm.default_entity_manager')->getConnection();
        $connection->executeStatement('DELETE FROM page WHERE slug = ? AND id != ?', [$slug, $id]);
        $other = $this->page(['Another page'], static function (Page $page) use ($slug): void { $page->slug = $slug; });

        $this->restore($id, $a);
        $this->browser->followRedirect();
        self::assertSelectorTextContains('#flash-messages', 'another page now has the address of this version');
        self::assertFalse(PageListener::$skipSlugChangeDetection, 'a worker serves its next request as usual');
        self::assertSame('B', $this->content($id));
        self::assertSame('Another page', $this->content($other));
        self::assertCount(2, $this->versions($id));
    }

    public function testASaveThatLandsDuringTheRestorationWins(): void
    {
        $id = $this->page(['A', 'B']);
        $save = new readonly class($id) {
            public function __construct(private int $id)
            {
            }

            public function onFlush(OnFlushEventArgs $event): void
            {
                $event->getObjectManager()->getConnection()->executeStatement("UPDATE page SET main_content = 'Saved by a colleague', write_version = write_version + 1 WHERE id = ?", [$this->id]);
            }
        };
        $events = self::getContainer()->get('doctrine.orm.default_entity_manager')->getEventManager();
        $events->addEventListener([Events::onFlush], $save);

        try {
            $this->restore($id, $this->versions($id)[0]);
        } finally {
            $events->removeEventListener([Events::onFlush], $save);
        }

        $this->browser->followRedirect();
        self::assertSelectorTextContains('#flash-messages', 'the content was saved in the meantime');
        self::assertSame('Saved by a colleague', $this->content($id));
        self::assertCount(2, $this->versions($id));
    }

    public function testASnippetRestorationNamesItsAuthor(): void
    {
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $snippet = new Snippet();
        $snippet->host = 'localhost.dev';
        $snippet->slug = 'restore-'.bin2hex(random_bytes(4));
        $snippet->content = 'first';

        $em->persist($snippet);
        $em->flush();

        $id = (int) $snippet->id;
        $this->versionner->reset('snippet', $id);
        foreach (['one', 'two'] as $content) {
            $snippet->content = $content;
            $em->flush();
        }

        $versions = $this->versions($id, 'snippet');
        $this->restore($id, $versions[0], 'snippet');

        $restored = $this->versions($id, 'snippet')[2];
        self::assertSame('admin@example.tld', $this->versionner->editorOf('snippet', $id, $restored));
        self::assertSame($versions[0], $this->versionner->metadataOf('snippet', $id, $restored)['restoredFrom'] ?? null);
        $this->browser->followRedirect();
        self::assertSelectorExists('#flash-messages form[action$="/snippet/'.$id.'/'.$versions[1].'"]');

        $this->versionner->reset('snippet', $id);
        $em->getConnection()->executeStatement('DELETE FROM version_log WHERE type = ? AND entity_id = ?', ['snippet', $id]);
        $em->getConnection()->executeStatement('DELETE FROM snippet WHERE id = ?', [$id]);
    }

    /**
     * @param list<string>                     $contents one version each
     * @param (callable(Page, int): void)|null $prepare
     */
    private function page(array $contents, ?callable $prepare = null): int
    {
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $page = new Page();
        $page->host = 'localhost.dev';
        $page->slug = 'restore-'.bin2hex(random_bytes(5));
        foreach ($contents as $index => $content) {
            $page->mainContent = $content;
            $page->editMessage = 'message of '.$content;
            if (null !== $prepare) {
                $prepare($page, $index);
            }

            if (0 === $index) {
                $em->persist($page);
                $em->flush();
                $this->pages[] = (int) $page->id;
                // Ids start over with each test class, their version files do not.
                $this->versionner->reset('page', (int) $page->id);
                $page->updatedAt = new DateTime('-1 minute');
            }

            $em->flush();
        }

        $id = (int) $page->id;
        self::assertCount(\count($contents), $this->versions($id));

        return $id;
    }

    private function restore(int $id, string $version, string $type = 'page'): void
    {
        $this->browser->request(Request::METHOD_POST, self::getContainer()->get('router')->generate('admin_version_load', ['type' => $type, 'id' => $id, 'version' => $version]), [
            '_token' => $this->csrfToken($this->browser, 'version_load_'.$type.'_'.$id),
        ]);
        self::assertResponseRedirects();
    }

    /** @param callable(Page): void $change */
    private function edit(int $id, callable $change): void
    {
        $change($this->find($id));
        self::getContainer()->get('doctrine.orm.default_entity_manager')->flush();
    }

    /** @phpstan-impure */
    private function find(int $id): Page
    {
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        self::getContainer()->get('security.token_storage')->setToken(null);
        $em->clear();
        $page = $em->find(Page::class, $id);
        self::assertInstanceOf(Page::class, $page);

        return $page;
    }

    /** @phpstan-impure */
    private function content(int $id): mixed
    {
        return self::getContainer()->get('doctrine.orm.default_entity_manager')->getConnection()
            ->fetchOne('SELECT main_content FROM page WHERE id = ?', [$id]);
    }

    /**
     * @phpstan-impure
     *
     * @return list<string> oldest first
     */
    private function versions(int $id, string $type = 'page'): array
    {
        $versions = $this->versionner->getVersions($type, $id);
        sort($versions);

        return $versions;
    }

    /** @param array<string, string> $parameters */
    private function open(string $screen, int $id, array $parameters = []): Crawler
    {
        $crawler = $this->browser->request(Request::METHOD_GET, self::getContainer()->get('router')->generate('admin_version_'.$screen, ['type' => 'page', 'id' => $id, ...$parameters, ...('compare' === $screen ? ['versionRight' => 'current'] : [])]));
        self::assertResponseIsSuccessful();

        return $crawler;
    }
}
