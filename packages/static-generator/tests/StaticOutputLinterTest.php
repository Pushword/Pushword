<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class StaticOutputLinterTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/pushword-static-linter-'.bin2hex(random_bytes(8));
        mkdir($this->directory.'/nested', recursive: true);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testInvalidUtf8IsReportedWithoutConfiguredHosts(): void
    {
        file_put_contents($this->directory.'/valid.html', '<p>café</p>');
        file_put_contents($this->directory.'/nested/invalid.html', "<p>caf\xA9</p>");

        self::assertSame(
            ['Invalid UTF-8 in nested/invalid.html'],
            StaticOutputLinter::lint($this->directory, []),
        );
    }

    public function testMissingDirectoryIsIgnored(): void
    {
        self::assertSame(
            [],
            StaticOutputLinter::lint($this->directory.'/missing', ['www.example.test']),
        );
    }

    public function testEmptyConfiguredHostDoesNotHideOtherHosts(): void
    {
        file_put_contents($this->directory.'/invalid.html', '<a href="/www.example.test/path">');

        self::assertSame(
            ['Host-prefixed internal link (href="/www.example.test/…) in invalid.html — static output must be host-less'],
            StaticOutputLinter::lint($this->directory, ['', 'www.example.test']),
        );
    }

    public function testHostLinkMustMatchAnEntireSegment(): void
    {
        file_put_contents(
            $this->directory.'/valid.html',
            '<a href="/www.example.test-extra"> <a href="/assets/www.example.test"> <a href="/go01test.test">',
        );
        file_put_contents($this->directory.'/nested/invalid.html', '<a href="/go+1.test/a">');

        self::assertSame(
            ['Host-prefixed internal link (href="/go+1.test/…) in nested/invalid.html — static output must be host-less'],
            StaticOutputLinter::lint($this->directory, ['www.example.test', 'go+1.test']),
        );
    }

    public function testTheFirstConfiguredNeedleWinsEvenWhenItOccursLaterInTheFile(): void
    {
        file_put_contents(
            $this->directory.'/multiple.html',
            '<a href="/second.example"> <a href="/first.example/path"> <a href="/first.example">',
        );

        self::assertSame(
            ['Host-prefixed internal link (href="/first.example"…) in multiple.html — static output must be host-less'],
            StaticOutputLinter::lint($this->directory, ['first.example', 'second.example']),
        );
    }

    public function testLiteralScanStillReportsAHostLinkWhenPcreReachesItsBacktrackLimit(): void
    {
        file_put_contents($this->directory.'/invalid.html', '<a href="/fallback.example.test/path">');
        $backtrackLimit = (string) ini_get('pcre.backtrack_limit');
        $jit = (string) ini_get('pcre.jit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '0');

        try {
            $errors = StaticOutputLinter::lint($this->directory, ['fallback.example.test']);
            $pcreError = preg_last_error();
        } finally {
            ini_set('pcre.backtrack_limit', $backtrackLimit);
            ini_set('pcre.jit', $jit);
        }

        self::assertSame(\PREG_BACKTRACK_LIMIT_ERROR, $pcreError);
        self::assertSame(
            ['Host-prefixed internal link (href="/fallback.example.test/…) in invalid.html — static output must be host-less'],
            $errors,
        );
    }
}
