<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator\Tests\Generator;

use Override;
use Pushword\Core\Site\SiteRegistry;
use Pushword\StaticGenerator\Generator\AbstractGenerator;
use Pushword\StaticGenerator\Generator\CopierGenerator;
use Pushword\StaticGenerator\GeneratorBag;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CopierGeneratorTest extends KernelTestCase
{
    private string $root;

    private Filesystem $filesystem;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->filesystem = new Filesystem();
        $this->root = sys_get_temp_dir().'/pushword-copier-'.uniqid();
        foreach (['bundles/pushwordcore/front.js', 'bundles/pushwordcore/.well-known', 'bundles/pushwordadmin/monaco/app.js', 'bundles/easyadmin/app.css', 'assets/pushwordadmin/logo.svg'] as $file) {
            $this->filesystem->dumpFile($this->root.'/public/'.$file, 'current');
        }
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->root);
        parent::tearDown();
    }

    public function testTheAssetsOfTheAdminStayOutOfAStaticSite(): void
    {
        $this->filesystem->dumpFile($this->root.'/static/bundles/pushwordadmin/monaco/app.js', 'left by an earlier build');

        $this->copy(['assets', 'bundles']);

        self::assertFileExists($this->root.'/static/bundles/pushwordcore/front.js');
        self::assertFileExists($this->root.'/static/bundles/pushwordcore/.well-known');
        self::assertFileExists($this->root.'/static/assets/pushwordadmin/logo.svg');
        self::assertDirectoryDoesNotExist($this->root.'/static/bundles/pushwordadmin');
        self::assertDirectoryDoesNotExist($this->root.'/static/bundles/easyadmin');
    }

    public function testASiteKeepsTheOnesItLists(): void
    {
        $this->copy(['bundles/pushwordadmin', 'bundles']);

        self::assertFileExists($this->root.'/static/bundles/pushwordadmin/monaco/app.js');
        self::assertDirectoryDoesNotExist($this->root.'/static/bundles/easyadmin');
    }

    /** @param list<string> $assets */
    private function copy(array $assets): void
    {
        $generator = self::getContainer()->get(GeneratorBag::class)->get(CopierGenerator::class);
        self::assertInstanceOf(CopierGenerator::class, $generator);
        $generator->setStaticDirOverride($this->root.'/static');
        new ReflectionProperty(AbstractGenerator::class, 'publicDir')->setValue($generator, $this->root.'/public');
        self::getContainer()->get(SiteRegistry::class)->get('localhost.dev')->setCustomProperty('static_assets', $assets);

        $generator->generate('localhost.dev');
    }
}
