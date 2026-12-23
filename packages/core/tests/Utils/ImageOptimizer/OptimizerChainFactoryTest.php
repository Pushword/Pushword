<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Utils\ImageOptimizer;

use PHPUnit\Framework\TestCase;
use Pushword\Core\Utils\ImageOptimizer\Mozjpeg;
use Pushword\Core\Utils\ImageOptimizer\OptimizerChainFactory;
use Spatie\ImageOptimizer\Optimizers\Cwebp;
use Symfony\Component\Filesystem\Filesystem;

final class OptimizerChainFactoryTest extends TestCase
{
    /** A server without any optimizer copied each variant six times to throw the copies away. */
    public function testHoldsTheInstalledOptimizersOnly(): void
    {
        $filesystem = new Filesystem();
        $bin = sys_get_temp_dir().'/pushword-optimizers-'.uniqid();
        $filesystem->dumpFile($bin.'/cwebp', "#!/bin/sh\n");
        $filesystem->dumpFile($bin.'/cjpeg', "#!/bin/sh\n");
        $filesystem->dumpFile($bin.'/optipng', 'not executable');
        $filesystem->chmod([$bin.'/cwebp', $bin.'/cjpeg'], 0o755);

        $path = (string) getenv('PATH');
        putenv('PATH='.$bin);

        try {
            self::assertSame([Mozjpeg::class, Cwebp::class], $this->installedOptimizers());

            $filesystem->remove([$bin.'/cwebp', $bin.'/cjpeg']);
            self::assertSame([], $this->installedOptimizers());
        } finally {
            putenv('PATH='.$path);
            $filesystem->remove($bin);
        }
    }

    /** @return list<class-string> */
    private function installedOptimizers(): array
    {
        $classes = [];
        foreach (OptimizerChainFactory::create()->getOptimizers() as $optimizer) {
            self::assertIsObject($optimizer);
            $classes[] = $optimizer::class;
        }

        return $classes;
    }
}
