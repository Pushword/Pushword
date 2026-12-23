<?php

declare(strict_types=1);

namespace Pushword\Flat\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Service\BackgroundProcessManager;
use Pushword\Flat\FlatFileContentDirFinder;
use Pushword\Flat\FlatFileSync;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

#[Group('integration')]
#[Group('serial')]
final class FlatCommandTest extends KernelTestCase
{
    protected function setUp(): void
    {
        // Exported by another class before its pages were imported, this host lost its files.
        $contentDir = self::getContainer()->get(FlatFileContentDirFinder::class)->get('pushword.piedweb.com');
        new Filesystem()->mirror(__DIR__.'/../../docs/content', $contentDir);
    }

    public function testBackupOnlyRunsOnSqlite(): void
    {
        $application = new Application(self::createKernel());
        $commandTester = new CommandTester($application->find('pw:flat:sync'));
        $status = $commandTester->execute([
            'host' => 'pushword.piedweb.com',
            '--mode' => 'import',
            '--backup' => true,
            '--format' => 'text',
        ]);

        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);
        if ($connection->getDatabasePlatform() instanceof SQLitePlatform) {
            self::assertSame(Command::SUCCESS, $status);

            return;
        }

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('supports SQLite databases only', $commandTester->getDisplay());
    }

    public function testSync(): void
    {
        $kernel = self::createKernel();
        $application = new Application($kernel);

        // Clean up any PID file left by parallel tests
        /** @var BackgroundProcessManager $processManager */
        $processManager = self::getContainer()->get(BackgroundProcessManager::class);
        $pidFile = $processManager->getPidFilePath('flat-sync');
        @unlink($pidFile);

        // Test import mode
        $command = $application->find('pw:flat:sync');
        $commandTester = new CommandTester($command);
        $commandTester->execute([
            'host' => 'pushword.piedweb.com',
            '--mode' => 'import',
            '--format' => 'text',
        ]);

        $output = $commandTester->getDisplay();
        self::assertStringContainsString('Sync completed', $output);
        self::assertStringContainsString('import mode', $output);
        self::assertStringNotContainsString('export mode', $output);

        // Test export mode
        $commandTester->execute([
            'host' => 'pushword.piedweb.com',
            '--mode' => 'export',
            '--force' => true,
            '--format' => 'text',
        ]);

        $exportOutput = $commandTester->getDisplay();
        self::assertStringContainsString('Sync completed', $exportOutput);
        self::assertStringContainsString('export mode', $exportOutput);
    }

    public function testPageOptionFiltersSync(): void
    {
        $kernel = self::createKernel();
        $application = new Application($kernel);

        /** @var BackgroundProcessManager $processManager */
        $processManager = self::getContainer()->get(BackgroundProcessManager::class);
        $pidFile = $processManager->getPidFilePath('flat-sync');
        @unlink($pidFile);

        $command = $application->find('pw:flat:sync');
        $commandTester = new CommandTester($command);
        $commandTester->execute([
            'host' => 'pushword.piedweb.com',
            '--mode' => 'import',
            '--page' => ['homepage'],
            '--format' => 'text',
        ]);

        $output = $commandTester->getDisplay();
        self::assertStringContainsString('Sync completed', $output);
        self::assertSame(0, $commandTester->getStatusCode());
    }

    /** Each host starts its counts over: only those of the last one were reported. */
    public function testARunOverEveryHostReportsWhatEachOfThemImported(): void
    {
        $application = new Application(self::createKernel());
        $container = self::getContainer();
        @unlink($container->get(BackgroundProcessManager::class)->getPidFilePath('flat-sync'));
        $commandTester = new CommandTester($application->find('pw:flat:sync'));
        $import = static function (string $format = 'agent') use ($commandTester): string {
            $commandTester->execute(['--mode' => 'import', '--entity' => 'page', '--format' => $format]);

            return $commandTester->getDisplay();
        };
        $host = 'pushword.piedweb.com';
        self::assertNotSame($host, array_last($container->get(FlatFileSync::class)->getHosts()));
        $contentDir = $container->get(FlatFileContentDirFinder::class)->get($host);

        try {
            $import();
            file_put_contents($contentDir.'/zz-reported.md', "---\nh1: 'Reported'\nsubtitle: '".str_repeat('a', 121)."'\nzz_unknown: 1\n---\n\nNot the last host");
            file_put_contents($contentDir.'/zz-reported-too.md', "---\nh1: 'Reported too'\nzz_unknown: 1\n---\n\nNot the last host");
            file_put_contents($contentDir.'/zz-broken.md', "---\nh1: 'Broken\n  - : [\n---\n\nInvalid YAML");

            $report = json_decode($import(), true, 512, \JSON_THROW_ON_ERROR);
            self::assertIsArray($report);
            self::assertSame(2, $report['imported']);
            self::assertSame(1, $report['yaml_errors']);
            self::assertIsArray($report['invalid']);
            self::assertSame([$host.'/zz-reported'], array_keys($report['invalid']));
            self::assertSame(['zz_unknown' => 2], $report['undeclared']);
        } finally {
            @unlink($contentDir.'/zz-reported.md');
            @unlink($contentDir.'/zz-reported-too.md');
            @unlink($contentDir.'/zz-broken.md');
            $display = $import('text');
        }

        self::assertMatchesRegularExpression('/Pages +0 +\d+ +2 /', $display);
    }

    public function testTheReportCountsEachKindOfContent(): void
    {
        $application = new Application(self::createKernel());
        $container = self::getContainer();
        @unlink($container->get(BackgroundProcessManager::class)->getPidFilePath('flat-sync'));
        $commandTester = new CommandTester($application->find('pw:flat:sync'));
        $contentDirFinder = $container->get(FlatFileContentDirFinder::class);
        $contentDir = $contentDirFinder->get('pushword.piedweb.com');
        $files = [$contentDir.'/zz-counted.md', $contentDir.'/pw-snippets/zz-counted.md', $contentDir.'/media/zz-counted.txt'];
        // Imported, skipped and deleted; or exported and skipped.
        $report = static function (string $mode) use ($commandTester): string {
            $commandTester->execute(['host' => 'pushword.piedweb.com', '--mode' => $mode, '--format' => 'text']);
            $columns = 'import' === $mode ? 3 : 2;
            preg_match_all('/^ +((?:Media|Pages|Snippets)(?: +\d+){'.$columns.'}) *$/m', $commandTester->getDisplay(), $rows);

            return (string) preg_replace('/ +/', ' ', implode(' | ', $rows[1]));
        };

        try {
            $report('import');
            new Filesystem()->dumpFile($files[0], "---\nh1: 'Counted'\n---\n\nA page");
            new Filesystem()->dumpFile($files[1], "---\nname: Counted\n---\n\nA snippet");
            new Filesystem()->dumpFile($files[2], uniqid('A media ', true));
            self::assertMatchesRegularExpression('/^Media 1 [1-9]\d* 0 \| Pages 1 [1-9]\d* 0 \| Snippets 1 [1-9]\d* 0$/', $report('import'));

            unlink($files[0]);
            unlink($files[1]);
            self::assertMatchesRegularExpression('/^Media 0 \d+ \| Pages 1 [1-9]\d* \| Snippets 1 [1-9]\d*$/', $report('export'));
            self::assertStringNotContainsString('Imported', $commandTester->getDisplay(), 'nor what the previous run imported');
        } finally {
            new Filesystem()->remove($files);
            $csvPath = $contentDirFinder->getBaseDir().'/media.csv';
            file_put_contents($csvPath, preg_replace('/^.*zz-counted.*\n/m', '', (string) file_get_contents($csvPath)));
            $removed = $report('import');
        }

        self::assertMatchesRegularExpression('/^Media 0 [1-9]\d* 1 \| Pages 0 [1-9]\d* 1 \| Snippets 0 [1-9]\d* 1$/', $removed);
    }

    public function testSyncAgentOutputIsJson(): void
    {
        $kernel = self::createKernel();
        $application = new Application($kernel);

        /** @var BackgroundProcessManager $processManager */
        $processManager = self::getContainer()->get(BackgroundProcessManager::class);
        @unlink($processManager->getPidFilePath('flat-sync'));

        $command = $application->find('pw:flat:sync');
        $commandTester = new CommandTester($command);
        $commandTester->execute([
            'host' => 'pushword.piedweb.com',
            '--mode' => 'import',
            '--format' => 'agent',
        ]);

        $output = trim($commandTester->getDisplay());
        self::assertStringNotContainsString('Sync completed', $output);
        self::assertStringNotContainsString('PID:', $output);

        $decoded = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('pw:flat:sync', $decoded['tool']);
        self::assertArrayHasKey('imported', $decoded);
        self::assertArrayHasKey('exported', $decoded);
        self::assertArrayHasKey('duration_ms', $decoded);
    }
}
