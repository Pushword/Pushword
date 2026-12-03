<?php

declare(strict_types=1);

namespace Pushword\Search\Tests;

use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Search\Command\IndexCommand;
use Pushword\Search\Service\Indexer;
use Pushword\Search\Service\IndexManager;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

#[Group('integration')]
final class IndexCommandTest extends KernelTestCase
{
    public function testIndexingAllHostsReleasesThePreviousHostsResources(): void
    {
        $kernel = self::bootKernel();
        $container = self::getContainer();
        $hosts = $container->get(SiteRegistry::class)->getHosts();
        self::assertGreaterThan(1, \count($hosts));

        $manager = $container->get(IndexManager::class);
        $firstIndex = $manager->getLoupe($hosts[0]);

        $tester = new CommandTester(new Application($kernel)->find('pw:search:index'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();

        foreach ($hosts as $host) {
            self::assertStringContainsString($host.': indexed ', $tester->getDisplay());
            self::assertTrue($manager->exists($host));
        }
        self::assertNotSame($firstIndex, $manager->getLoupe($hosts[0]));
        self::assertGreaterThan(0, $manager->getLoupe($hosts[0])->countDocuments());
    }

    public function testIndexingOneHostKeepsItsIndex(): void
    {
        $kernel = self::bootKernel();
        $container = self::getContainer();
        $host = 'localhost.dev';
        $manager = $container->get(IndexManager::class);
        $previousIndex = $manager->getLoupe($host);

        $tester = new CommandTester(new Application($kernel)->find('pw:search:index'));
        $tester->execute(['host' => $host]);
        $tester->assertCommandIsSuccessful();

        self::assertSame($previousIndex, $manager->getLoupe($host));
    }

    public function testDirectConstructionCanStillIndexAllHosts(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $sites = $container->get(SiteRegistry::class);
        $command = new IndexCommand($container->get(Indexer::class), $sites);
        $output = new BufferedOutput();

        self::assertSame(Command::SUCCESS, $command($output));
        self::assertStringContainsString('localhost.dev: indexed ', $output->fetch());
    }
}
