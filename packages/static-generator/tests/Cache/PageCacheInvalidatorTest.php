<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator\Tests\Cache;

use ArrayObject;
use DateTime;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\ManyToManyOwningSideMapping;
use Doctrine\ORM\PersistentCollection;
use Doctrine\ORM\UnitOfWork;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Pushword\Core\Cache\PageCacheSuppressor;
use Pushword\Core\Cache\RenderEpoch;
use Pushword\Core\Entity\Page;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Core\Template\TemplateResolver;
use Pushword\StaticGenerator\Cache\Message\PageCacheRefreshMessage;
use Pushword\StaticGenerator\Cache\PageCacheFileManager;
use Pushword\StaticGenerator\Cache\PageCacheInvalidator;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Twig\Environment as Twig;
use Twig\Loader\FilesystemLoader;

#[AllowMockObjectsWithoutExpectations]
final class PageCacheInvalidatorTest extends TestCase
{
    /** @var MessageBusInterface&MockObject */
    private MockObject $bus;

    private PageCacheSuppressor $suppressor;

    /** @var PageCacheFileManager&MockObject */
    private MockObject $fileManager;

    /** @var RenderEpoch&MockObject */
    private MockObject $renderEpoch;

    protected function setUp(): void
    {
        $this->bus = $this->createMock(MessageBusInterface::class);
        $this->suppressor = new PageCacheSuppressor();
        $this->fileManager = $this->createMock(PageCacheFileManager::class);
        $this->renderEpoch = $this->createMock(RenderEpoch::class);
    }

    // --- postPersist / postUpdate ---

    public function testPostPersistDispatchesMessageForCacheSite(): void
    {
        $page = $this->makePersistedPage('localhost.dev');
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');

        $this->bus->expects($this->once())
            ->method('dispatch')
            ->with(self::isInstanceOf(PageCacheRefreshMessage::class))
            ->willReturn(new Envelope(new PageCacheRefreshMessage((int) $page->id)));
        $this->fileManager->expects($this->never())->method('delete');

        $invalidator->postPersist($page);

        $invalidator->postFlush();
    }

    public function testPostUpdateDispatchesMessageForCacheSite(): void
    {
        $page = $this->makePersistedPage('localhost.dev');
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');

        $this->bus->expects($this->once())
            ->method('dispatch')
            ->willReturn(new Envelope(new PageCacheRefreshMessage((int) $page->id)));
        $this->fileManager->expects($this->never())->method('delete');

        $invalidator->postUpdate($page);

        $invalidator->postFlush();
    }

    public function testNoDispatchWhenSiteIsNotCacheMode(): void
    {
        $page = $this->makePersistedPage('localhost.dev');
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'none');

        $this->bus->expects($this->never())->method('dispatch');
        $this->fileManager->expects($this->never())->method('delete');

        $invalidator->postPersist($page);

        $invalidator->postFlush();
        $invalidator->postUpdate($page);
        $invalidator->postFlush();
    }

    public function testNoDispatchWhenSiteUnknown(): void
    {
        $page = $this->makePersistedPage('unknown.host');
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');

        $this->bus->expects($this->never())->method('dispatch');
        $this->fileManager->expects($this->never())->method('delete');

        $invalidator->postPersist($page);

        $invalidator->postFlush();
    }

    public function testNoDispatchWhenSuppressed(): void
    {
        $page = $this->makePersistedPage('localhost.dev');
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');

        $this->bus->expects($this->never())->method('dispatch');
        $this->fileManager->expects($this->never())->method('delete');

        $this->suppressor->suppress(static function () use ($invalidator, $page): void {
            $invalidator->postPersist($page);
            $invalidator->postFlush();
            $invalidator->postUpdate($page);
            $invalidator->postFlush();
        });
    }

    public function testNoDispatchWhenPageIsHeld(): void
    {
        $page = $this->makePersistedPage('localhost.dev');
        $page->setHoldPublication(true);

        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');

        // A held page keeps its current static file: neither refreshed nor deleted.
        $this->bus->expects($this->never())->method('dispatch');
        $this->fileManager->expects($this->never())->method('delete');

        $invalidator->postUpdate($page);

        $invalidator->postFlush();
    }

    public function testNoDispatchWhenPageIdIsNull(): void
    {
        $page = new Page();
        $page->host = 'localhost.dev';

        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');

        $this->bus->expects($this->never())->method('dispatch');
        $this->fileManager->expects($this->never())->method('delete');

        $invalidator->postPersist($page);

        $invalidator->postFlush();
    }

    // --- preRemove ---

    public function testPreRemoveDeletesFileForCacheSite(): void
    {
        $page = $this->makePersistedPage('localhost.dev');
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');

        $this->fileManager->expects($this->once())->method('delete')->with(self::callback(static fn (Page $removed): bool => 'localhost.dev' === $removed->host && '' === $removed->slug));
        $this->bus->expects($this->never())->method('dispatch');

        $invalidator->preRemove($page);

        $invalidator->postFlush();
    }

    public function testPreRemoveSkipsWhenNotCacheMode(): void
    {
        $page = $this->makePersistedPage('localhost.dev');
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'none');

        $this->fileManager->expects($this->never())->method('delete');
        $this->bus->expects($this->never())->method('dispatch');

        $invalidator->preRemove($page);

        $invalidator->postFlush();
    }

    public function testSuppressedRemoveSkipsFileDeleteButBumps(): void
    {
        // `--force` flat imports delete every page before re-importing it: the
        // static output must survive that reset, but listings still go stale.
        $page = $this->makePersistedPage('localhost.dev', published: true);
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');

        $this->fileManager->expects($this->never())->method('delete');
        $this->bus->expects($this->never())->method('dispatch');
        $this->renderEpoch->expects($this->once())->method('bump')->with('localhost.dev');

        $this->suppressor->suppress(static fn () => $invalidator->preRemove($page));
    }

    // --- listing-relevance → epoch bump (Phase 2) ---

    public function testPersistingAPublishedPageBumpsTheEpoch(): void
    {
        $page = $this->makePersistedPage('localhost.dev', published: true);
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');

        $this->bus->method('dispatch')->willReturn(new Envelope(new PageCacheRefreshMessage(42)));
        $this->renderEpoch->expects($this->once())->method('bump')->with('localhost.dev');

        $invalidator->postPersist($page);

        $invalidator->postFlush();
    }

    public function testPersistingADraftDoesNotBump(): void
    {
        $page = $this->makePersistedPage('localhost.dev');
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');

        $this->bus->method('dispatch')->willReturn(new Envelope(new PageCacheRefreshMessage(42)));
        $this->renderEpoch->expects($this->never())->method('bump');

        $invalidator->postPersist($page);

        $invalidator->postFlush();
    }

    public function testMetadataChangeOnPublishedPageBumps(): void
    {
        $page = $this->makePersistedPage('localhost.dev', published: true);
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');

        $this->bus->method('dispatch')->willReturn(new Envelope(new PageCacheRefreshMessage(42)));
        $this->renderEpoch->expects($this->once())->method('bump')->with('localhost.dev');

        $invalidator->preUpdate($page, $this->makePreUpdateArgs($page, ['title' => ['Old', 'New']]));
        $invalidator->postUpdate($page);
        $invalidator->postFlush();
    }

    public function testBumpHappensEvenWhenTheHostIsNotCacheMode(): void
    {
        // Full-static (GA-class) hosts consume the epoch via cron incremental:
        // the bump must not be gated on cache mode, only the refresh message is.
        $page = $this->makePersistedPage('localhost.dev', published: true);
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'none');

        $this->bus->expects($this->never())->method('dispatch');
        $this->renderEpoch->expects($this->once())->method('bump')->with('localhost.dev');

        $invalidator->preUpdate($page, $this->makePreUpdateArgs($page, ['slug' => ['old-slug', 'new-slug']]));
        $invalidator->postUpdate($page);
        $invalidator->postFlush();
    }

    public function testProseOnlyContentEditDoesNotBump(): void
    {
        $page = $this->makePersistedPage('localhost.dev', published: true);
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');

        $this->bus->method('dispatch')->willReturn(new Envelope(new PageCacheRefreshMessage(42)));
        $this->renderEpoch->expects($this->never())->method('bump');

        $changeSet = ['mainContent' => ['Some text with a [link](/about).', 'Rewritten text, same [link](/about).']];
        $invalidator->preUpdate($page, $this->makePreUpdateArgs($page, $changeSet));
        $invalidator->postUpdate($page);
        $invalidator->postFlush();
    }

    public function testContentEditChangingTheLinkSetBumps(): void
    {
        $page = $this->makePersistedPage('localhost.dev', published: true);
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');

        $this->bus->method('dispatch')->willReturn(new Envelope(new PageCacheRefreshMessage(42)));
        $this->renderEpoch->expects($this->once())->method('bump')->with('localhost.dev');

        $changeSet = ['mainContent' => ['No links here.', 'Now with a [link](/about).']];
        $invalidator->preUpdate($page, $this->makePreUpdateArgs($page, $changeSet));
        $invalidator->postUpdate($page);
        $invalidator->postFlush();
    }

    public function testDraftMetadataChangeDoesNotBump(): void
    {
        $page = $this->makePersistedPage('localhost.dev');
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');

        $this->bus->method('dispatch')->willReturn(new Envelope(new PageCacheRefreshMessage(42)));
        $this->renderEpoch->expects($this->never())->method('bump');

        $invalidator->preUpdate($page, $this->makePreUpdateArgs($page, ['title' => ['Old', 'New']]));
        $invalidator->postUpdate($page);
        $invalidator->postFlush();
    }

    public function testUnpublishingBumps(): void
    {
        // publishedAt → null: the page must drop out of every listing. The page
        // reads as unpublished already, the changeset carries the transition.
        $page = $this->makePersistedPage('localhost.dev');
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');

        $this->bus->method('dispatch')->willReturn(new Envelope(new PageCacheRefreshMessage(42)));
        $this->renderEpoch->expects($this->once())->method('bump')->with('localhost.dev');

        $invalidator->preUpdate($page, $this->makePreUpdateArgs($page, ['publishedAt' => [new DateTime('-1 day'), null]]));
        $invalidator->postUpdate($page);
        $invalidator->postFlush();
    }

    /**
     * @param array<string, array{mixed, mixed}> $changeSet
     */
    #[TestWith([['metaRobots' => ['', 'noindex']]])]
    #[TestWith([['variantOf' => [null, null]]])]
    #[TestWith([['slug' => ['old-slug', 'new-slug']]])]
    #[TestWith([['host' => ['old.host', 'localhost.dev']]])]
    #[TestWith([['locale' => ['en', 'fr']]])]
    #[TestWith([['publishedAt' => [null, null]]])]
    #[TestWith([['mainContent' => ['Prose.', 'Location: https://example.tld/']]])]
    #[TestWith([['mainContent' => ['Location: https://example.tld/', 'Prose.']]])]
    public function testAnHreflangChangeBumpsTheHostsOfTheTranslations(array $changeSet): void
    {
        $page = $this->makeTranslatedPage();
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'none');
        $bumped = $this->recordBumps();

        $invalidator->preUpdate($page, $this->makePreUpdateArgs($page, $changeSet));
        $invalidator->postUpdate($page);

        self::assertSame(['localhost.dev', 'fr.host'], $bumped->getArrayCopy());
    }

    /**
     * @param array<string, array{mixed, mixed}> $changeSet
     */
    #[TestWith([['title' => ['Old', 'New']]])]
    #[TestWith([['mainContent' => ['Prose.', 'With a [link](/about).']]])]
    #[TestWith([['mainContent' => ['Location: https://example.tld/', 'Location: https://example.tld/ 302'], 'title' => ['Old', 'New']]])]
    public function testAnyOtherListingChangeStaysOnTheHostOfThePage(array $changeSet): void
    {
        $page = $this->makeTranslatedPage();
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'none');
        $bumped = $this->recordBumps();

        $invalidator->preUpdate($page, $this->makePreUpdateArgs($page, $changeSet));
        $invalidator->postUpdate($page);

        self::assertSame(['localhost.dev'], $bumped->getArrayCopy());
    }

    public function testAFieldNoOtherPageRendersDoesNotBump(): void
    {
        $page = $this->makeTranslatedPage();
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'none');
        $bumped = $this->recordBumps();

        $invalidator->preUpdate($page, $this->makePreUpdateArgs($page, ['customCanonical' => [null, 'https://example.tld/']]));
        $invalidator->postUpdate($page);

        self::assertSame([], $bumped->getArrayCopy());
    }

    public function testAddingOrRemovingAPublishedTranslationBumpsTheHostsOfTheOthers(): void
    {
        $page = $this->makeTranslatedPage();
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'none');
        $bumped = $this->recordBumps();

        $invalidator->postPersist($page);
        self::assertSame(['localhost.dev', 'fr.host'], $bumped->getArrayCopy());

        $invalidator->preRemove($page);
        self::assertSame(['localhost.dev', 'fr.host', 'localhost.dev', 'fr.host'], $bumped->getArrayCopy());
    }

    // --- translations linked or unlinked: only the relation changes ---

    /**
     * @param list<bool> $before Whether each translation the page had is published
     * @param list<bool> $after  The same, for those it has now
     */
    #[TestWith([[], [true]], 'linked')]
    #[TestWith([[true], []], 'unlinked')]
    #[TestWith([[false], []], 'unlinked while unpublished')]
    #[TestWith([[], [false, true]], 'one of those linked is published')]
    public function testChangingTheTranslationsRefreshesThePageAndBumpsItsHost(array $before, array $after): void
    {
        $page = $this->makePersistedPage('localhost.dev', published: true);
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');
        $bumped = $this->recordBumps();
        $this->fileManager->expects($this->once())->method('invalidate')->with($page, null);
        $this->bus->expects($this->once())->method('dispatch')
            ->willReturnCallback(static function (object $message) use ($bumped): Envelope {
                self::assertCount(1, $bumped, 'A synchronous handler must stamp the page with the new epoch.');

                return new Envelope($message);
            });

        $invalidator->onFlush($this->makeOnFlushArgs($page, $before, $after));
        self::assertCount(0, $bumped, 'A failed flush must leave the epoch untouched.');

        $invalidator->postFlush();
        $invalidator->postFlush();

        self::assertSame(['localhost.dev'], $bumped->getArrayCopy());
    }

    /**
     * @param list<bool> $before
     * @param list<bool> $after
     */
    #[TestWith([true, [], [false]], 'a draft is linked')]
    #[TestWith([true, [], []], 'nothing changed in the end')]
    #[TestWith([false, [], [true]], 'the page is a draft')]
    #[TestWith([true, [], [true], 'childrenPages'], 'another relation')]
    #[TestWith([true, [], [true], 'translations', false], 'the page is new')]
    public function testALinkNoPageRendersIsIgnored(bool $published, array $before, array $after, string $field = 'translations', bool $stored = true): void
    {
        $page = $this->makePersistedPage('localhost.dev', $published);
        if (! $stored) {
            new ReflectionProperty(Page::class, 'id')->setValue($page, null);
        }

        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');
        $this->bus->expects($this->never())->method('dispatch');
        $this->renderEpoch->expects($this->never())->method('bump');

        $invalidator->onFlush($this->makeOnFlushArgs($page, $before, $after, $field));
        $invalidator->postFlush();
    }

    /** A flush schedules one collection per page concerned. */
    public function testEveryPageOfTheFlushIsRefreshedAndTheirSharedHostBumpedOnce(): void
    {
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');
        $bumped = $this->recordBumps();
        $this->fileManager->expects($this->exactly(2))->method('invalidate');
        $this->bus->method('dispatch')->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));

        $invalidator->onFlush($this->makeOnFlushArgsFor(
            // Skipped, without stopping at it.
            [$this->makePersistedPage('localhost.dev', published: false), [], [true]],
            [$this->makePersistedPage('localhost.dev', published: true), [], [true]],
            [$this->makePersistedPage('localhost.dev', published: true), [], [true]],
        ));
        $invalidator->postFlush();

        self::assertSame(['localhost.dev'], $bumped->getArrayCopy());
    }

    public function testResetForgetsTheTranslationsOfAFailedFlush(): void
    {
        $page = $this->makePersistedPage('localhost.dev', published: true);
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'none');
        $this->renderEpoch->expects($this->never())->method('bump');

        $invalidator->onFlush($this->makeOnFlushArgs($page, [], [true]));
        $invalidator->reset();
        $invalidator->postFlush();
    }

    public function testSuppressedPersistBumpsWithoutDispatching(): void
    {
        // A bulk flat import mutes the per-page messages, but the epoch must
        // still move: the deploy chain's `pw:static --incremental` reads it to
        // know listings need a resweep.
        $page = $this->makePersistedPage('localhost.dev', published: true);
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');

        $this->bus->expects($this->never())->method('dispatch');
        $this->renderEpoch->expects($this->once())->method('bump')->with('localhost.dev');

        $this->suppressor->suppress(static fn () => $invalidator->postPersist($page));
    }

    public function testSuppressedUpdateBumpsWithoutDispatching(): void
    {
        $page = $this->makePersistedPage('localhost.dev', published: true);
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');

        $this->bus->expects($this->never())->method('dispatch');
        $this->renderEpoch->expects($this->once())->method('bump')->with('localhost.dev');

        $preUpdateArgs = $this->makePreUpdateArgs($page, ['title' => ['Old', 'New']]);
        $this->suppressor->suppress(static function () use ($invalidator, $page, $preUpdateArgs): void {
            $invalidator->preUpdate($page, $preUpdateArgs);
            $invalidator->postUpdate($page);
            $invalidator->postFlush();
        });
    }

    public function testRemovingAPublishedPageBumps(): void
    {
        $page = $this->makePersistedPage('localhost.dev', published: true);
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');

        $this->fileManager->expects($this->once())->method('delete')->with(self::callback(static fn (Page $removed): bool => 'localhost.dev' === $removed->host && '' === $removed->slug));
        $this->renderEpoch->expects($this->once())->method('bump')->with('localhost.dev');

        $invalidator->preRemove($page);

        $invalidator->postFlush();
    }

    public function testRemovingADraftDeletesWithoutBump(): void
    {
        $page = $this->makePersistedPage('localhost.dev');
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');

        $this->fileManager->expects($this->once())->method('delete')->with(self::callback(static fn (Page $removed): bool => 'localhost.dev' === $removed->host && '' === $removed->slug));
        $this->renderEpoch->expects($this->never())->method('bump');

        $invalidator->preRemove($page);

        $invalidator->postFlush();
    }

    public function testResetDrainsPendingRelevance(): void
    {
        $page = $this->makePersistedPage('localhost.dev', published: true);
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');

        $this->bus->method('dispatch')->willReturn(new Envelope(new PageCacheRefreshMessage(42)));
        $this->renderEpoch->expects($this->never())->method('bump');

        $invalidator->preUpdate($page, $this->makePreUpdateArgs($page, ['title' => ['Old', 'New']]));
        $invalidator->reset();
        $invalidator->postUpdate($page);
        $invalidator->postFlush();
    }

    public function testInvalidationWaitsForFlushAndPrecedesDispatch(): void
    {
        $page = $this->makePersistedPage('localhost.dev');
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');
        $invalidated = false;
        $this->fileManager->expects($this->once())->method('invalidate')->with($page, null)
            ->willReturnCallback(static function () use (&$invalidated): void {
                $invalidated = true;
            });
        $this->bus->expects($this->once())->method('dispatch')
            ->willReturnCallback(static function (object $message) use (&$invalidated): Envelope {
                self::assertTrue($invalidated, 'A synchronous handler must run after invalidation.');

                return new Envelope($message);
            });

        $invalidator->postUpdate($page);
        self::assertFalse($invalidated, 'A failed flush must leave the cache untouched.');
        $invalidator->postFlush();
    }

    public function testResetDiscardsAnUnflushedRefresh(): void
    {
        $page = $this->makePersistedPage('localhost.dev');
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');
        $this->fileManager->expects($this->never())->method('invalidate');
        $this->bus->expects($this->never())->method('dispatch');

        $invalidator->postUpdate($page);
        $invalidator->reset();
        $invalidator->postFlush();
    }

    public function testSlugChangesInvalidateTheOldPathToo(): void
    {
        $page = $this->makePersistedPage('localhost.dev');
        $page->slug = 'new-path';

        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');
        $this->fileManager->expects($this->once())->method('invalidate')->with(
            $page,
            self::callback(static fn (Page $previous): bool => 'old-path' === $previous->slug && $previous->host === $page->host),
        );
        $this->bus->method('dispatch')->willReturn(new Envelope(new PageCacheRefreshMessage(42)));

        $invalidator->preUpdate($page, $this->makePreUpdateArgs($page, ['slug' => ['old-path', 'new-path']]));
        $invalidator->postUpdate($page);
        $invalidator->postFlush();
    }

    public function testMovingAwayFromACacheSiteStillInvalidatesThePreviousPath(): void
    {
        $page = $this->makePersistedPage('dynamic.host');
        $invalidator = $this->makeInvalidator(host: 'localhost.dev', cacheMode: 'static');
        $this->fileManager->expects($this->once())->method('invalidate')->with(
            $page,
            self::callback(static fn (Page $previous): bool => 'localhost.dev' === $previous->host),
        );
        $this->bus->expects($this->never())->method('dispatch');

        $invalidator->preUpdate($page, $this->makePreUpdateArgs($page, ['host' => ['localhost.dev', 'dynamic.host']]));
        $invalidator->postUpdate($page);
        $invalidator->postFlush();
    }

    // --- helpers ---

    /**
     * @param array<string, array{mixed, mixed}> $changeSet
     */
    private function makePreUpdateArgs(Page $page, array $changeSet): PreUpdateEventArgs
    {
        return new PreUpdateEventArgs($page, self::createStub(EntityManagerInterface::class), $changeSet);
    }

    /**
     * A flush in which only the translations of the page change.
     *
     * @param list<bool> $before
     * @param list<bool> $after
     */
    private function makeOnFlushArgs(Page $page, array $before, array $after, string $field = 'translations'): OnFlushEventArgs
    {
        return $this->makeOnFlushArgsFor([$page, $before, $after, $field]);
    }

    /** @param array{0: Page, 1: list<bool>, 2: list<bool>, 3?: string} ...$changes */
    private function makeOnFlushArgsFor(array ...$changes): OnFlushEventArgs
    {
        $translation = fn (bool $published): Page => $this->makePersistedPage('fr.host', $published);
        $em = self::createStub(EntityManagerInterface::class);
        $collections = [];

        foreach ($changes as $change) {
            [$page, $before, $after] = $change;

            /** @var PersistentCollection<int, Page> $translations */
            $translations = new PersistentCollection($em, new ClassMetadata(Page::class), new ArrayCollection(array_map($translation, $before)));
            $translations->setOwner($page, new ManyToManyOwningSideMapping($change[3] ?? 'translations', Page::class, Page::class));
            $translations->takeSnapshot();
            $translations->unwrap()->clear();
            foreach ($after as $published) {
                $translations->unwrap()->add($translation($published));
            }

            $collections[] = $translations;
        }

        $unitOfWork = self::createStub(UnitOfWork::class);
        $unitOfWork->method('getScheduledCollectionUpdates')->willReturn($collections);
        $em->method('getUnitOfWork')->willReturn($unitOfWork);

        return new OnFlushEventArgs($em);
    }

    private function makeInvalidator(string $host, string $cacheMode): PageCacheInvalidator
    {
        $registry = $this->makeRegistry($host, $cacheMode);

        return new PageCacheInvalidator($this->bus, $registry, $this->suppressor, $this->fileManager, $this->renderEpoch);
    }

    private function makeRegistry(string $host, string $cacheMode): SiteRegistry
    {
        $params = new ParameterBag(['kernel.project_dir' => sys_get_temp_dir()]);
        $templateResolver = new TemplateResolver(new Twig(new FilesystemLoader()), new ArrayAdapter());

        return new SiteRegistry(
            [$host => [
                'hosts' => [$host],
                'base_url' => 'https://'.$host,
                'name' => 'Test',
                'locale' => 'en',
                'locales' => 'en',
                'template' => '@Pushword',
                'entity_can_override_filters' => false,
                'cache' => $cacheMode,
            ]],
            $templateResolver,
            $params,
        );
    }

    /** Two translations on another host, one on the page's own: each host moves once. */
    private function makeTranslatedPage(): Page
    {
        $page = $this->makePersistedPage('localhost.dev', published: true);
        foreach (['fr.host', 'fr.host', 'localhost.dev'] as $host) {
            $page->addTranslation($this->makePersistedPage($host, published: true));
        }

        return $page;
    }

    /** @return ArrayObject<int, string|null> */
    private function recordBumps(): ArrayObject
    {
        /** @var ArrayObject<int, string|null> $bumped */
        $bumped = new ArrayObject();
        $this->renderEpoch->method('bump')->willReturnCallback(static function (?string $host) use ($bumped): void {
            $bumped->append($host);
        });

        return $bumped;
    }

    private function makePersistedPage(string $host, bool $published = false): Page
    {
        $page = new Page();
        $page->host = $host;
        // new Page() defaults publishedAt to now — a draft needs it nulled.
        $page->publishedAt = $published ? new DateTime('-1 day') : null;

        // id has asymmetric visibility (private(set)) — set via Reflection to simulate a persisted entity.
        $ref = new ReflectionProperty(Page::class, 'id');
        $ref->setValue($page, 42);

        return $page;
    }
}
