<?php

declare(strict_types=1);

namespace Pushword\PageScanner\Tests;

use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\BackgroundTask\BackgroundTaskDispatcherInterface;
use Pushword\Core\Service\BackgroundProcessManager;
use Pushword\Core\Service\ProcessOutputStorage;
use Pushword\Core\Site\SiteRegistry;
use Pushword\PageScanner\Service\PageScanCoordinator;
use RuntimeException;

use function Safe\gzencode;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

#[Group('integration')]
final class PageScanCoordinatorTest extends KernelTestCase
{
    private string $varDir = '';

    private ProcessOutputStorage $outputStorage;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->varDir = sys_get_temp_dir().'/pw-coordinator-'.uniqid();
        $this->outputStorage = new ProcessOutputStorage(new Filesystem(), $this->varDir);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->varDir);
        parent::tearDown();
    }

    public function testDispatchErrorIsSurfacedThroughOutputStorage(): void
    {
        $dispatcher = self::createStub(BackgroundTaskDispatcherInterface::class);
        $dispatcher->method('dispatch')->willThrowException(new RuntimeException('nohup failed'));

        $this->coordinator($dispatcher)->startScan(null);

        self::assertSame('error', $this->outputStorage->getStatus('page-scanner'));
        self::assertStringContainsString('nohup failed', $this->outputStorage->read('page-scanner')['content']);
    }

    public function testDispatchErrorWithHostUsesPerHostProcessType(): void
    {
        $dispatcher = self::createStub(BackgroundTaskDispatcherInterface::class);
        $dispatcher->method('dispatch')->willThrowException(new RuntimeException('nohup failed'));

        $this->coordinator($dispatcher)->startScan('localhost.dev');

        self::assertSame('error', $this->outputStorage->getStatus('page-scanner--localhost.dev'));
        self::assertStringContainsString('nohup failed', $this->outputStorage->read('page-scanner--localhost.dev')['content']);
    }

    public function testStartScanMarksProcessRunningOnSuccess(): void
    {
        $this->coordinator(self::createStub(BackgroundTaskDispatcherInterface::class))->startScan(null);

        self::assertSame('running', $this->outputStorage->getStatus('page-scanner'));
    }

    public function testStartScanForcesTextFormat(): void
    {
        $captured = [];
        $dispatcher = self::createStub(BackgroundTaskDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(
            static function (string $processType, array $commandParts) use (&$captured): void {
                $captured = $commandParts;
            }
        );

        // The admin UI streams this output as text; an inherited agent env must
        // never switch the web-spawned scan to JSON.
        $this->coordinator($dispatcher)->startScan('localhost.dev');

        self::assertContains('--format=text', $captured);
        self::assertContains('localhost.dev', $captured);
    }

    /**
     * A scan still waiting in a messenger queue has no process to find. Reading
     * that absence as "over" made a scan nobody had started look completed.
     */
    public function testReadOutputReportsAQueuedScanAsQueuedRatherThanDone(): void
    {
        $this->outputStorage->setStatus('page-scanner', 'queued');

        $state = $this->coordinator(self::createStub(BackgroundTaskDispatcherInterface::class))->readOutput('page-scanner');

        self::assertSame('queued', $state['status']);
        self::assertFalse($state['isRunning']);
    }

    public function testReadResultsFiltersIgnoredErrorsAndKeepsTheRest(): void
    {
        $errors = [42 => [
            ['code' => 'link-not-found', 'page' => ['host' => 'localhost.dev', 'slug' => 'a'], 'message' => '404 <a href="/x">/x</a>'],
            ['code' => 'image-alt-missing', 'page' => ['host' => 'localhost.dev', 'slug' => 'a'], 'message' => 'known noise'],
        ]];
        new Filesystem()->dumpFile($this->varDir.'/page-scan', serialize($errors));

        $results = $this->coordinator(
            self::createStub(BackgroundTaskDispatcherInterface::class),
            errorsToIgnore: ['*: known noise'],
        )->readResults(null);

        self::assertGreaterThan(0, $results['lastEdit']);
        self::assertCount(1, $results['errorsByPages'][42]);
        self::assertSame('404 <a href="/x">/x</a>', $results['errorsByPages'][42][0]['message']);
    }

    public function testReadCompressedResultsFiltersOnTheErrorCode(): void
    {
        $errors = [42 => [
            ['code' => 'link-not-found', 'page' => ['host' => 'localhost.dev', 'slug' => 'a'], 'message' => '404 <a href="/x">/x</a>'],
            ['code' => 'image-alt-missing', 'page' => ['host' => 'localhost.dev', 'slug' => 'a'], 'message' => 'image without alternative text'],
        ]];
        new Filesystem()->dumpFile($this->varDir.'/page-scan', gzencode(serialize($errors), 1));

        $results = $this->coordinator(
            self::createStub(BackgroundTaskDispatcherInterface::class),
            errorsToIgnore: ['image-*'],
        )->readResults(null);

        self::assertCount(1, $results['errorsByPages'][42]);
        self::assertSame('link-not-found', $results['errorsByPages'][42][0]['code']);
    }

    /**
     * A cache written before findings carried a code still has to render.
     */
    public function testAResultCachedWithoutACodeReadsWithAnEmptyOne(): void
    {
        $errors = [42 => [['page' => ['host' => 'localhost.dev', 'slug' => 'a'], 'message' => 'legacy']]];
        new Filesystem()->dumpFile($this->varDir.'/page-scan', serialize($errors));

        $results = $this->coordinator(self::createStub(BackgroundTaskDispatcherInterface::class))->readResults(null);

        self::assertSame('', $results['errorsByPages'][42][0]['code']);
    }

    /**
     * @param string[] $errorsToIgnore
     */
    private function coordinator(BackgroundTaskDispatcherInterface $dispatcher, array $errorsToIgnore = []): PageScanCoordinator
    {
        $processManager = self::createStub(BackgroundProcessManager::class);
        $processManager->method('getProcessInfo')->willReturn(['isRunning' => false, 'startTime' => null, 'pid' => null]);
        $processManager->method('getPidFilePath')->willReturn($this->varDir.'/scanner.pid');

        return new PageScanCoordinator(
            new Filesystem(),
            $this->varDir,
            'PT5M',
            $dispatcher,
            $processManager,
            $this->outputStorage,
            self::getContainer()->get(SiteRegistry::class),
            $errorsToIgnore,
        );
    }
}
