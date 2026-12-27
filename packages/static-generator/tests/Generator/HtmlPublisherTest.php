<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator\Tests\Generator;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Pushword\StaticGenerator\Generator\CompressionAlgorithm;
use Pushword\StaticGenerator\Generator\HtmlPublisher;
use Symfony\Component\Filesystem\Filesystem;

final class HtmlPublisherTest extends TestCase
{
    private string $directory;

    /** @var list<string> */
    private array $publishedByPhp = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/pushword-publisher-'.bin2hex(random_bytes(8));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testPagesAreAllPublishedByOneWorkerOnceFinished(): void
    {
        $publisher = $this->publisher('normal', $this->logger(warnings: 0));
        foreach (['a', 'b', 'c'] as $name) {
            self::assertTrue($this->publish($publisher, $name));
        }

        $publisher->finish();

        $published = array_map(fn (string $name): array => explode(':', $this->read($name)), ['a', 'b', 'c']);
        self::assertSame(['<p>a</p>', '<p>b</p>', '<p>c</p>'], array_column($published, 1));
        self::assertCount(1, array_unique(array_column($published, 0)));
        self::assertSame([], $this->publishedByPhp);
    }

    public function testTheWorkerReceivesWhatThePublicationDependsOn(): void
    {
        $publisher = $this->publisher('normal', new NullLogger());
        $publisher->publish('<p>é</p>', 'minify_html5', $this->path('é'), '/previous/é.html', [CompressionAlgorithm::Brotli, CompressionAlgorithm::Gzip], 5, false, static function (): void {});
        $publisher->finish();

        self::assertSame([
            'id' => 1,
            'operation' => 'minify_html5',
            'destination' => $this->path('é'),
            'previous' => '/previous/é.html',
            'algorithms' => ['brotli', 'gzip'],
            'brotli_quality' => 5,
            'reuse_brotli' => false,
        ], json_decode($this->read('é', '.job'), true));
    }

    public function testARefusedPageIsPublishedByPhpAndTheOthersAreNot(): void
    {
        $publisher = $this->publisher('normal', $this->logger(warnings: 1));
        $this->publish($publisher, 'a');
        file_put_contents($this->path('refused').'.gz.pw-tmp', 'half written');
        $this->publish($publisher, 'refused');
        $this->publish($publisher, 'c');
        $publisher->finish();

        self::assertSame(['refused'], $this->publishedByPhp);
        self::assertFileDoesNotExist($this->path('refused').'.gz.pw-tmp');
        self::assertStringEndsWith(':<p>c</p>', $this->read('c'));
        self::assertTrue($this->publish($publisher, 'd'), 'One refused page does not condemn the worker.');
        $publisher->finish();
        self::assertStringEndsWith(':<p>d</p>', $this->read('d'));
    }

    public function testPhpPublishesWhateverADeadWorkerWasHolding(): void
    {
        $publisher = $this->publisher('normal', $this->logger(warnings: 1));
        $this->publish($publisher, 'a');
        $publisher->finish();
        $this->publish($publisher, 'fatal');
        $this->publish($publisher, 'c');
        $publisher->finish();

        self::assertSame(['fatal', 'c'], $this->publishedByPhp);
        self::assertFileDoesNotExist($this->path('fatal').'.br.pw-tmp', 'A killed worker leaves no scratch in the export.');
        self::assertFalse($this->publish($publisher, 'd'), 'The failure is not paid again for every page.');
        self::assertSame(['fatal', 'c'], $this->publishedByPhp, 'The caller publishes a page that was not taken.');

        $publisher->reset();
        self::assertTrue($this->publish($publisher, 'e'));
        $publisher->finish();
        self::assertStringEndsWith(':<p>e</p>', $this->read('e'));
    }

    public function testAPageRefusedJustBeforeTheWorkerDiesIsNotLost(): void
    {
        $publisher = $this->publisher('normal', new NullLogger());
        $this->publish($publisher, 'refused');
        $this->publish($publisher, 'fatal');
        $publisher->finish();

        self::assertSame(['refused', 'fatal'], $this->publishedByPhp);
    }

    public function testAStuckWorkerIsKilledBeforePhpPublishes(): void
    {
        $publisher = $this->publisher('timeout', new NullLogger(), 0.2);
        $this->publish($publisher, 'a');
        $publisher->finish();

        self::assertFileDoesNotExist($this->path('a'), 'It would overwrite the page once awake.');
    }

    /** Neither the end of the service nor an empty page may lose what was handed over. */
    #[TestWith(['reset'])]
    #[TestWith(['__destruct'])]
    public function testTheEndOfTheServicePublishesWhatIsPending(string $end): void
    {
        $publisher = $this->publisher('normal', $this->logger(warnings: 0));
        $this->publish($publisher, 'a', '');
        if ('reset' === $end) {
            $publisher->reset();
        } else {
            $publisher->__destruct();
        }

        self::assertStringEndsWith(':', $this->read('a'));

        $this->publish($publisher, 'b', '');
        $publisher->finish();
        self::assertNotSame($this->read('a'), $this->read('b'), 'The process ends with the service.');
    }

    #[TestWith(['timeout', 0.2])]
    #[TestWith(['unknown', 5.0])]
    public function testAnUnreliableWorkerIsReplacedByPhp(string $mode, float $timeout): void
    {
        $publisher = $this->publisher($mode, $this->logger(warnings: 1), $timeout);
        $this->publish($publisher, 'a');
        $publisher->finish();

        self::assertSame(['a'], $this->publishedByPhp);
    }

    public function testWithoutAnExecutableTheCallerPublishes(): void
    {
        foreach ([null, '', $this->directory.'/missing'] as $binary) {
            $publisher = new HtmlPublisher($binary, logger: $this->logger(warnings: 0));
            self::assertFalse($this->publish($publisher, 'a'));
            $publisher->finish();
        }

        self::assertSame([], $this->publishedByPhp);
    }

    public function testPhpWaitsRatherThanHoldingTheWholeSite(): void
    {
        $publisher = $this->publisher('normal', new NullLogger());
        $html = str_repeat('x', 20 * 1024 * 1024);
        $this->publish($publisher, 'a', $html);
        $this->publish($publisher, 'b', $html);

        self::assertFileExists($this->path('a'));
        $publisher->finish();
        self::assertSame(\strlen($html), \strlen(explode(':', $this->read('b'))[1]));
    }

    private function publisher(string $mode, LoggerInterface $logger, float $timeout = 5.0): HtmlPublisher
    {
        // Spaces, quotes and shell metacharacters must remain part of the executable path.
        $binary = $this->directory."/worker ' $ &";
        copy(__DIR__.'/fixtures/html-publisher.php', $binary);
        chmod($binary, 0700);
        file_put_contents($binary.'.mode', $mode);

        return new HtmlPublisher($binary, $timeout, $logger);
    }

    private function logger(int $warnings): LoggerInterface
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly($warnings))->method('warning');

        return $logger;
    }

    private function publish(HtmlPublisher $publisher, string $name, ?string $html = null): bool
    {
        return $publisher->publish($html ?? '<p>'.$name.'</p>', 'none', $this->path($name), null, [], 7, true, function () use ($name): void {
            $this->publishedByPhp[] = $name;
        });
    }

    private function path(string $name): string
    {
        return $this->directory.'/'.$name.'.html';
    }

    private function read(string $name, string $suffix = ''): string
    {
        return (string) file_get_contents($this->path($name).$suffix);
    }
}
