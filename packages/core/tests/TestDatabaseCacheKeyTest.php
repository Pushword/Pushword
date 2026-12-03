<?php

declare(strict_types=1);

namespace Pushword\Core\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class TestDatabaseCacheKeyTest extends TestCase
{
    public function testAnAddedAdminEntityInvalidatesTheDatabaseCache(): void
    {
        $root = sys_get_temp_dir().'/pushword-test-db-key-'.bin2hex(random_bytes(6));
        $filesystem = new Filesystem();

        try {
            $before = \computeDbCacheHash($root);
            $filesystem->dumpFile($root.'/packages/admin/src/Entity/PageTranslationReview.php', '<?php class PageTranslationReview {}');

            self::assertNotSame($before, \computeDbCacheHash($root));
        } finally {
            $filesystem->remove($root);
        }
    }
}
