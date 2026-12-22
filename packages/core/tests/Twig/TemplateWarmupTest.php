<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Twig;

use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

#[Group('integration')]
final class TemplateWarmupTest extends KernelTestCase
{
    /** The public directory is a Twig path: without a pattern the warmer compiles every image in it. */
    public function testOnlyTemplatesAreCompiledAtWarmup(): void
    {
        self::bootKernel();
        /** @var string $publicDir */
        $publicDir = self::getContainer()->getParameter('pw.public_dir');
        $asset = $publicDir.'/template-warmup-'.uniqid().'.svg';
        new Filesystem()->dumpFile($asset, '<svg/>');

        try {
            $templates = self::getContainer()->get('twig.template_iterator');
            $names = iterator_to_array($templates, false);
        } finally {
            new Filesystem()->remove($asset);
        }

        self::assertContains('@Pushword/page/page.html.twig', $names);
        self::assertSame([], array_filter($names, static fn (string $name): bool => ! str_ends_with($name, '.twig')));
    }
}
