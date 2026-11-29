<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Twig;

use PHPUnit\Framework\TestCase;
use Pushword\Core\Twig\AssetExtension;

final class AssetExtensionTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/pw-asset-ext-'.uniqid();
        mkdir($this->projectDir.'/public/bundles/acme', 0o777, true);
    }

    protected function tearDown(): void
    {
        foreach (['/public/bundles/acme/app.js', '/public/bundles/acme', '/public/bundles', '/public', ''] as $path) {
            $target = $this->projectDir.$path;
            if (is_file($target)) {
                unlink($target);
            } elseif (is_dir($target)) {
                rmdir($target);
            }
        }
    }

    public function testItStampsAPublishedAssetWithItsMtime(): void
    {
        $file = $this->projectDir.'/public/bundles/acme/app.js';
        file_put_contents($file, 'console.log(1)');
        touch($file, 1234567890);

        $extension = new AssetExtension($this->projectDir);

        // The path is returned untouched, so it stays resolvable; only the query is added.
        self::assertSame('/bundles/acme/app.js?v=1234567890', $extension->versionedAsset('/bundles/acme/app.js'));
    }

    public function testTheStampChangesWhenTheFileChanges(): void
    {
        $file = $this->projectDir.'/public/bundles/acme/app.js';
        file_put_contents($file, 'console.log(1)');
        touch($file, 1234567890);

        $extension = new AssetExtension($this->projectDir);
        $before = $extension->versionedAsset('/bundles/acme/app.js');

        // A deploy republishes the bundle: same URL, different bytes. The stamp has
        // to move, or a CDN keeps serving the previous release for days.
        file_put_contents($file, 'console.log(2)');
        touch($file, 1234567999);

        self::assertNotSame($before, $extension->versionedAsset('/bundles/acme/app.js'));
    }

    public function testAContentStampChangesEvenWhenTheFileMtimeDoesNot(): void
    {
        $file = $this->projectDir.'/public/bundles/acme/app.js';
        file_put_contents($file, 'import "./old-hash.js"');
        touch($file, 1234567890);

        $extension = new AssetExtension($this->projectDir);
        $before = $extension->versionedAsset('/bundles/acme/app.js', true);

        file_put_contents($file, 'import "./new-hash.js"');
        touch($file, 1234567890);

        self::assertNotSame($before, $extension->versionedAsset('/bundles/acme/app.js', true));
        self::assertSame('/bundles/acme/app.js?v=1234567890', $extension->versionedAsset('/bundles/acme/app.js'));
    }

    public function testAMissingAssetHasAStableVersionUntilItIsPublished(): void
    {
        $extension = new AssetExtension($this->projectDir);

        $path = '/bundles/acme/app.js';
        self::assertSame($path.'?v=missing', $extension->versionedAsset($path));

        $file = $this->projectDir.'/public'.$path;
        file_put_contents($file, 'console.log(1)');
        touch($file, 1234567890);

        self::assertSame($path.'?v=1234567890', $extension->versionedAsset($path));
    }

    public function testItAcceptsAPathWithoutALeadingSlash(): void
    {
        $file = $this->projectDir.'/public/bundles/acme/app.js';
        file_put_contents($file, 'console.log(1)');
        touch($file, 1234567890);

        $extension = new AssetExtension($this->projectDir);

        self::assertSame('bundles/acme/app.js?v=1234567890', $extension->versionedAsset('bundles/acme/app.js'));
    }
}
