<?php

declare(strict_types=1);

namespace Pushword\Flat\Tests\Service;

use Override;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Pushword\Core\BackgroundTask\BackgroundTaskDispatcherInterface;
use Pushword\Core\Entity\Media;
use Pushword\Core\Entity\Page;
use Pushword\Flat\Messenger\ConsumePendingExportMessage;
use Pushword\Flat\Service\DeferredExportProcessor;
use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

#[Group('integration')]
final class DeferredExportProcessorTest extends KernelTestCase
{
    private string $tempDir;

    private BackgroundTaskDispatcherInterface $backgroundTaskDispatcher;

    private MessageBusInterface $messageBus;

    #[Override]
    protected function setUp(): void
    {
        $kernel = self::bootKernel();
        $this->backgroundTaskDispatcher = $kernel->getContainer()->get(BackgroundTaskDispatcherInterface::class);
        $this->messageBus = new MessageBus();

        $this->tempDir = sys_get_temp_dir().'/deferred-export-test-'.uniqid();
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $fs = new Filesystem();
        if (is_dir($this->tempDir)) {
            $fs->remove($this->tempDir);
        }

        parent::tearDown();
    }

    private function createProcessor(
        bool $autoExportEnabled = true,
        bool $withMessenger = true,
    ): DeferredExportProcessor {
        return new DeferredExportProcessor(
            $this->tempDir,
            $this->backgroundTaskDispatcher,
            $withMessenger ? $this->messageBus : null,
            $autoExportEnabled,
        );
    }

    private function createPage(int $id, ?string $host = null): Page
    {
        $page = new Page();
        $reflection = new ReflectionClass($page);
        $idProperty = $reflection->getProperty('id');
        $idProperty->setValue($page, $id);

        $page->host = $host;

        return $page;
    }

    private function createMedia(int $id): Media
    {
        $media = new Media();
        $reflection = new ReflectionClass($media);
        $idProperty = $reflection->getProperty('id');
        $idProperty->setValue($media, $id);

        return $media;
    }

    public function testQueueAddsEntityToQueue(): void
    {
        $processor = $this->createProcessor();
        $page = $this->createPage(1, 'example.com');

        $processor->queue($page, 'update');

        $queue = $processor->getQueue();

        self::assertCount(1, $queue);
        self::assertArrayHasKey('page_1', $queue);
        self::assertSame('page', $queue['page_1']['type']);
        self::assertSame(1, $queue['page_1']['id']);
        self::assertSame('example.com', $queue['page_1']['host']);
        self::assertSame('update', $queue['page_1']['action']);
    }

    public function testQueueDeduplicatesByEntityKey(): void
    {
        $processor = $this->createProcessor();
        $page = $this->createPage(1, 'example.com');

        $processor->queue($page, 'create');
        $processor->queue($page, 'update');

        $queue = $processor->getQueue();

        self::assertCount(1, $queue);
        self::assertSame('update', $queue['page_1']['action']);
    }

    public function testQueueHandlesMediaEntities(): void
    {
        $processor = $this->createProcessor();
        $media = $this->createMedia(5);

        $processor->queue($media, 'create');

        $queue = $processor->getQueue();

        self::assertCount(1, $queue);
        self::assertArrayHasKey('media_5', $queue);
        self::assertSame('media', $queue['media_5']['type']);
        self::assertSame(5, $queue['media_5']['id']);
        self::assertNull($queue['media_5']['host']);
    }

    public function testQueueDoesNothingWhenAutoExportDisabled(): void
    {
        $processor = $this->createProcessor(autoExportEnabled: false);
        $page = $this->createPage(1, 'example.com');

        $processor->queue($page, 'update');

        self::assertSame([], $processor->getQueue());
    }

    public function testProcessQueueWritesPendingFlag(): void
    {
        $processor = $this->createProcessor();
        $page = $this->createPage(1, 'example.com');

        $processor->queue($page, 'update');
        $processor->processQueue();

        self::assertSame([], $processor->getQueue());

        $flag = $processor->readPendingFlag();
        self::assertNotNull($flag);
        self::assertContains('page', $flag['entityTypes']);
        self::assertContains('example.com', $flag['hosts']);
    }

    public function testProcessQueueDoesNothingWhenEmpty(): void
    {
        $processor = $this->createProcessor();
        $processor->processQueue();

        self::assertSame([], $processor->getQueue());
        self::assertNull($processor->readPendingFlag());
    }

    public function testPendingFlagMergesWithExisting(): void
    {
        $processor = $this->createProcessor();

        // First save: page on host-a
        $processor->queue($this->createPage(1, 'host-a.com'), 'update');
        $processor->processQueue();

        // Second save: media on host-b (simulated by creating new processor with same varDir)
        $processor2 = new DeferredExportProcessor($this->tempDir, $this->backgroundTaskDispatcher, $this->messageBus);
        $processor2->queue($this->createMedia(2), 'create');
        $processor2->queue($this->createPage(3, 'host-b.com'), 'update');
        $processor2->processQueue();

        $flag = $processor->readPendingFlag();
        self::assertNotNull($flag);
        self::assertContains('page', $flag['entityTypes']);
        self::assertContains('media', $flag['entityTypes']);
        self::assertContains('host-a.com', $flag['hosts']);
        self::assertContains('host-b.com', $flag['hosts']);
    }

    public function testClearPendingFlag(): void
    {
        $processor = $this->createProcessor();
        $processor->queue($this->createPage(1, 'example.com'), 'update');
        $processor->processQueue();

        self::assertNotNull($processor->readPendingFlag());

        $processor->clearPendingFlag();

        self::assertNull($processor->readPendingFlag());
    }

    public function testQueueMultipleEntityTypes(): void
    {
        $processor = $this->createProcessor();

        $processor->queue($this->createPage(1, 'example.com'), 'update');
        $processor->queue($this->createMedia(2), 'create');

        $queue = $processor->getQueue();

        self::assertCount(2, $queue);
        self::assertArrayHasKey('page_1', $queue);
        self::assertArrayHasKey('media_2', $queue);
    }

    public function testIsEnabledReturnsTrueWhenEnabled(): void
    {
        $processor = $this->createProcessor(autoExportEnabled: true);

        self::assertTrue($processor->isEnabled());
    }

    public function testIsEnabledReturnsFalseWhenDisabled(): void
    {
        $processor = $this->createProcessor(autoExportEnabled: false);

        self::assertFalse($processor->isEnabled());
    }

    public function testQueueHandlesNewEntityWithoutId(): void
    {
        $processor = $this->createProcessor();
        $page = new Page();
        $page->host = 'example.com';

        $processor->queue($page, 'create');

        $queue = $processor->getQueue();

        self::assertCount(1, $queue);
        self::assertArrayHasKey('page_new', $queue);
        self::assertNull($queue['page_new']['id']);
    }

    public function testQueueMultipleHosts(): void
    {
        $processor = $this->createProcessor();

        $processor->queue($this->createPage(1, 'host-a.com'), 'update');
        $processor->queue($this->createPage(2, 'host-b.com'), 'update');

        $queue = $processor->getQueue();

        self::assertCount(2, $queue);
        self::assertSame('host-a.com', $queue['page_1']['host']);
        self::assertSame('host-b.com', $queue['page_2']['host']);
    }

    public function testProcessQueueFallsBackToBackgroundTaskDispatcherWithoutMessenger(): void
    {
        $dispatcher = $this->createMock(BackgroundTaskDispatcherInterface::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->with(
                'flat-deferred-export',
                ['pw:flat:sync', '--consume-pending'],
                'pw:flat:sync --consume-pending',
            );

        $processor = new DeferredExportProcessor(
            $this->tempDir,
            $dispatcher,
        );

        $processor->queue($this->createPage(1, 'example.com'), 'update');
        $processor->processQueue();

        $flag = $processor->readPendingFlag();
        self::assertNotNull($flag);
        self::assertContains('page', $flag['entityTypes']);
    }

    public function testProcessQueueUsesMessengerWhenAvailable(): void
    {
        $dispatcher = $this->createMock(BackgroundTaskDispatcherInterface::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $messageBus = $this->createMock(MessageBusInterface::class);
        $messageBus->expects(self::once())
            ->method('dispatch')
            ->with(new ConsumePendingExportMessage(), [new DelayStamp(120_000)])
            ->willReturn(new Envelope(new ConsumePendingExportMessage()));

        $processor = new DeferredExportProcessor(
            $this->tempDir,
            $dispatcher,
            $messageBus,
        );

        $processor->queue($this->createPage(1, 'example.com'), 'update');
        $processor->processQueue();

        $flag = $processor->readPendingFlag();
        self::assertNotNull($flag);
    }

    public function testProcessQueueWritesFlagWithCorrectEntityTypesAndHosts(): void
    {
        $processor = $this->createProcessor();

        $processor->queue($this->createPage(1, 'example.com'), 'update');
        $processor->queue($this->createMedia(2), 'create');
        $processor->queue($this->createPage(3, 'other.com'), 'update');
        $processor->processQueue();

        $flag = $processor->readPendingFlag();
        self::assertNotNull($flag);
        self::assertEqualsCanonicalizing(['page', 'media'], $flag['entityTypes']);
        self::assertEqualsCanonicalizing(['example.com', 'other.com'], $flag['hosts']);
    }

    /** With no debounce, a message handled at once would postpone itself for ever. */
    #[TestWith([0, 60])]
    #[TestWith([120, 120])]
    public function testAPostponedExportIsTriedAgainLater(int $debounceDelay, int $expectedDelay): void
    {
        $messageBus = $this->createMock(MessageBusInterface::class);
        $messageBus->expects(self::once())
            ->method('dispatch')
            ->with(new ConsumePendingExportMessage(), [new DelayStamp($expectedDelay * 1000)])
            ->willReturn(new Envelope(new ConsumePendingExportMessage()));

        $processor = new DeferredExportProcessor($this->tempDir, $this->backgroundTaskDispatcher, $messageBus, debounceDelay: $debounceDelay);
        $processor->postpone(['page'], ['example.com']);

        $pending = $processor->readPendingFlag();
        self::assertNotNull($pending);
        self::assertSame(['page'], $pending['entityTypes']);
        self::assertSame(['example.com'], $pending['hosts']);
        self::assertEqualsWithDelta(time() + $expectedDelay, $pending['dispatchAt'], 2);
    }

    /** A process starts at once: it would find the lock again, and start another. */
    public function testWithoutMessengerAPostponedExportStartsNoProcess(): void
    {
        $dispatcher = $this->createMock(BackgroundTaskDispatcherInterface::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $processor = new DeferredExportProcessor($this->tempDir, $dispatcher);
        $processor->postpone(['page'], ['example.com']);

        self::assertSame(['example.com'], $processor->readPendingFlag()['hosts'] ?? null);
    }
}
