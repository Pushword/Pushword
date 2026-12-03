<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Twig;

use Exception;
use PHPUnit\Framework\TestCase;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Core\Template\TemplateResolver;
use Pushword\Core\Twig\SVGExtension;

use function Safe\filemtime;

use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapterEvent;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class SVGValidationCacheTest extends TestCase
{
    public function testValidationCacheIsSharedAcrossInstancesAndPaths(): void
    {
        $dir = sys_get_temp_dir().'/pw-svg-shared-'.getmypid();
        @mkdir($dir, 0o777, true);
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" id="shared"></svg>';
        file_put_contents($dir.'/one.svg', $svg);
        file_put_contents($dir.'/two.svg', $svg);

        try {
            $apps = $this->createRegistry();
            $cache = new TraceableAdapter(new ArrayAdapter());
            $first = new SVGExtension($apps, $cache)->getSvg('one', ['class' => 'first'], $dir);
            $second = new SVGExtension($apps, $cache)->getSvg('two', ['class' => 'second'], $dir);

            self::assertStringContainsString('class="first"', $first);
            self::assertStringContainsString('class="second"', $second);
            self::assertSame($first, str_replace('class="second"', 'class="first"', $second));
            $calls = $cache->getCalls();
            self::assertCount(2, $calls);
            $firstCall = $calls[0];
            $secondCall = $calls[1];
            self::assertInstanceOf(TraceableAdapterEvent::class, $firstCall);
            self::assertInstanceOf(TraceableAdapterEvent::class, $secondCall);
            self::assertSame(1, $firstCall->misses);
            self::assertSame(1, $secondCall->hits);
        } finally {
            @unlink($dir.'/one.svg');
            @unlink($dir.'/two.svg');
            @rmdir($dir);
        }
    }

    public function testValidationCacheCannotAcceptChangedFileContents(): void
    {
        $dir = sys_get_temp_dir().'/pw-svg-replaced-'.getmypid();
        @mkdir($dir, 0o777, true);
        $file = $dir.'/logo.svg';
        $svg = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"></svg>';
        file_put_contents($file, $svg);
        $mtime = filemtime($file);

        try {
            $apps = $this->createRegistry();
            $cache = new ArrayAdapter();
            self::assertStringContainsString('<svg', new SVGExtension($apps, $cache)->getSvg('logo', [], $dir));
            file_put_contents($file, str_repeat('x', \strlen($svg)));
            touch($file, $mtime);

            $this->expectException(Exception::class);
            $this->expectExceptionMessageIsOrContains('`logo` seems not be a valid svg file.');
            new SVGExtension($apps, $cache)->getSvg('logo', [], $dir);
        } finally {
            @unlink($file);
            @rmdir($dir);
        }
    }

    public function testValidationCacheExpiresAfterOneDay(): void
    {
        $dir = sys_get_temp_dir().'/pw-svg-expiry-'.getmypid();
        @mkdir($dir, 0o777, true);
        file_put_contents($dir.'/logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');

        try {
            $apps = $this->createRegistry();
            $clock = new MockClock('2026-01-01');
            $cache = new TraceableAdapter(new ArrayAdapter(clock: $clock));
            new SVGExtension($apps, $cache)->getSvg('logo', [], $dir);
            $clock->sleep(86399);
            new SVGExtension($apps, $cache)->getSvg('logo', [], $dir);
            $clock->sleep(1);
            new SVGExtension($apps, $cache)->getSvg('logo', [], $dir);

            $calls = $cache->getCalls();
            self::assertCount(3, $calls);
            $beforeExpiry = $calls[1];
            $afterExpiry = $calls[2];
            self::assertInstanceOf(TraceableAdapterEvent::class, $beforeExpiry);
            self::assertInstanceOf(TraceableAdapterEvent::class, $afterExpiry);
            self::assertSame(1, $beforeExpiry->hits);
            self::assertSame(1, $afterExpiry->misses);
        } finally {
            @unlink($dir.'/logo.svg');
            @rmdir($dir);
        }
    }

    private function createRegistry(): SiteRegistry
    {
        return new SiteRegistry(
            [],
            new TemplateResolver(new Environment(new ArrayLoader()), new ArrayAdapter()),
            new ParameterBag(),
        );
    }
}
