<?php

declare(strict_types=1);

namespace Pushword\Search\Tests;

use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Pushword\Core\Cache\PageCacheSuppressor;
use Pushword\Core\Entity\Page;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Search\EventSubscriber\PageIndexInvalidator;
use Pushword\Search\Message\ReindexPageMessage;
use Pushword\Search\Message\RemovePageMessage;
use ReflectionProperty;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

#[Group('integration')]
final class PageIndexInvalidatorTest extends KernelTestCase
{
    /** @var list<object> every message handed to the bus */
    private array $sent = [];

    /** Doctrine calls the listener inside the transaction: rendering there held the save back. */
    public function testNothingIsIndexedBeforeTheEndOfTheRequest(): void
    {
        $invalidator = $this->invalidator();
        $invalidator->postPersist($this->page(1));
        self::assertSame([], $this->sent);

        $invalidator->dispatchPending();
        $invalidator->dispatchPending();
        self::assertEquals([new ReindexPageMessage(1)], $this->sent);
    }

    public function testEachPageIsIndexedOnceAsItsLastWriteLeftIt(): void
    {
        $invalidator = $this->invalidator();
        $invalidator->postPersist($this->page(1));
        $invalidator->postUpdate($this->page(1));
        $invalidator->postUpdate($this->page(2));
        $invalidator->postUpdate($this->page(1));
        $invalidator->preRemove($this->page(2));
        $invalidator->dispatchPending();

        self::assertEquals([new ReindexPageMessage(1), new RemovePageMessage(2, 'localhost.dev')], $this->sent);
    }

    /** An unwritable index used to roll the save back. */
    public function testAFailingIndexKeepsThePagesQueuedBehind(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')
            ->with(self::stringContains('could not be indexed'), ['id' => 1, 'error' => 'database is locked']);
        $invalidator = $this->invalidator(failOn: 1, logger: $logger);
        $invalidator->postUpdate($this->page(1));
        $invalidator->postUpdate($this->page(2));
        $invalidator->dispatchPending();

        self::assertEquals([new ReindexPageMessage(1), new ReindexPageMessage(2)], $this->sent);
    }

    public function testBulkOperationsUnknownHostsAndADisabledIndexAreIgnored(): void
    {
        $suppressor = new PageCacheSuppressor();
        $invalidator = $this->invalidator($suppressor);
        $suppressor->suppress(fn () => $invalidator->postUpdate($this->page(1)));
        $invalidator->postUpdate($this->page(2, 'unknown.test'));
        $invalidator->dispatchPending();

        $disabled = $this->invalidator(incremental: false);
        $disabled->postUpdate($this->page(3));
        $disabled->preRemove($this->page(3));
        $disabled->dispatchPending();

        self::assertSame([], $this->sent);
    }

    public function testAResetForgetsWhatTheRequestDidNotFinish(): void
    {
        $invalidator = $this->invalidator();
        $invalidator->postUpdate($this->page(1));
        $invalidator->reset();
        $invalidator->dispatchPending();

        self::assertSame([], $this->sent);
    }

    private function invalidator(?PageCacheSuppressor $suppressor = null, bool $incremental = true, ?int $failOn = null, ?LoggerInterface $logger = null): PageIndexInvalidator
    {
        self::bootKernel();
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message) use ($failOn): Envelope {
            $this->sent[] = $message;
            if ($message instanceof ReindexPageMessage && $failOn === $message->pageId) {
                throw new RuntimeException('database is locked');
            }

            return new Envelope($message);
        });

        return new PageIndexInvalidator($bus, self::getContainer()->get(SiteRegistry::class), $suppressor ?? new PageCacheSuppressor(), $incremental, $logger);
    }

    private function page(int $id, string $host = 'localhost.dev'): Page
    {
        $page = new Page();
        new ReflectionProperty(Page::class, 'id')->setValue($page, $id);
        $page->host = $host;

        return $page;
    }
}
