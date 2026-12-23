<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Command;

use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Image\ImageCacheManager;
use Pushword\Core\Image\ImageCachePolicy;
use Pushword\Core\Tests\PathTrait;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

#[Group('integration')]
final class ImageOptimizerCommandTest extends KernelTestCase
{
    use PathTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensureMediaFileExists();
    }

    public function testOptimizesASingleNamedMedia(): void
    {
        self::bootKernel();

        $commandTester = $this->runOptimizeCommand(['media' => 'piedweb-logo.png']);

        self::assertStringContainsString('peak memory', $commandTester->getDisplay());
        self::assertSame(0, $commandTester->getStatusCode());
    }

    /** The names of a batch travel as one argument, and the budget is enforced once for all of them. */
    public function testOptimizesABatchAndPrunesTheCacheAfterIt(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->set(ImageCachePolicy::class, new ImageCachePolicy(true, 1, $this->getMediaCacheDir(), $container->getParameter('pw.image_filter_sets'), new LockFactory(new FlockStore())));
        $variant = $container->get(ImageCacheManager::class)->getFilterPath('piedweb-logo.png', 'md', 'webp');
        new Filesystem()->dumpFile($variant, 'over the budget');

        $commandTester = $this->runOptimizeCommand(['media' => '1.jpg, piedweb-logo.png']);

        self::assertStringContainsString('2/2', $commandTester->getDisplay());
        self::assertFileDoesNotExist($variant);
    }

    public function testUnknownMediaNameOptimizesNothing(): void
    {
        self::bootKernel();

        $commandTester = $this->runOptimizeCommand(['media' => 'image-optimizer-does-not-exist.png']);

        self::assertStringContainsString('No media to optimize', $commandTester->getDisplay());
        self::assertSame(0, $commandTester->getStatusCode());
    }

    /** @param array<string, mixed> $args */
    private function runOptimizeCommand(array $args): CommandTester
    {
        $application = new Application(self::$kernel); // @phpstan-ignore-line
        $commandTester = new CommandTester($application->find('pw:image:optimize'));
        $commandTester->execute($args);

        return $commandTester;
    }
}
