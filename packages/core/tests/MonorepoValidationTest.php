<?php

declare(strict_types=1);

namespace Pushword\Core\Tests;

use Composer\Semver\Semver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class MonorepoValidationTest extends TestCase
{
    public function testRevisionHistoryBundlesExcludeCoreWithoutRevisionRetention(): void
    {
        foreach (['newsletter', 'repurpose', 'version'] as $bundle) {
            $manifest = \dirname(__DIR__, 2).'/'.$bundle.'/composer.json';
            /** @var array{require: array{'pushword/core': string}} $package */
            $package = json_decode((string) file_get_contents($manifest), true, flags: \JSON_THROW_ON_ERROR);
            self::assertFalse(Semver::satisfies('1.0.164', $package['require']['pushword/core']), $bundle);
        }
    }

    /** @return iterable<string, array{string, int}> */
    public static function dependencyConstraints(): iterable
    {
        yield 'matching package dependencies' => ['*', 0];
        yield 'conflicting package dependencies' => ['^1.0', 1];
    }

    #[DataProvider('dependencyConstraints')]
    public function testValidatesPackagesWithoutMixingInIsolatedTools(string $phpstanConstraint, int $expectedExitCode): void
    {
        $root = \dirname(__DIR__, 3);
        $testRoot = sys_get_temp_dir().'/pushword-monorepo-'.bin2hex(random_bytes(6));
        $filesystem = new Filesystem();

        try {
            $filesystem->mkdir($testRoot.'/packages/twigstan/tools');
            $filesystem->copy($root.'/monorepo-builder.php', $testRoot.'/monorepo-builder.php');
            $filesystem->copy($root.'/packages/twigstan/composer.json', $testRoot.'/packages/twigstan/composer.json');
            $filesystem->copy($root.'/packages/twigstan/tools/composer.json', $testRoot.'/packages/twigstan/tools/composer.json');
            $filesystem->dumpFile($testRoot.'/composer.json', '{"name":"test/root","require":{"pushword/core":"*","phpstan/phpstan":"*"}}');
            $filesystem->dumpFile(
                $testRoot.'/packages/site/composer.json',
                json_encode(['name' => 'test/site', 'require' => ['phpstan/phpstan' => $phpstanConstraint]], \JSON_THROW_ON_ERROR),
            );

            $process = new Process([$root.'/vendor/bin/monorepo-builder', 'validate'], $testRoot);
            $process->run();

            self::assertSame($expectedExitCode, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
            if (0 !== $expectedExitCode) {
                self::assertStringContainsString('phpstan/phpstan', $process->getOutput());
            }
        } finally {
            $filesystem->remove($testRoot);
        }
    }
}
