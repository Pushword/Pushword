<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Repository;

use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Tests\Perf\QueryCountingTrait;
use Pushword\Newsletter\Repository\AudienceRepository;
use Pushword\Newsletter\Tests\AbstractNewsletterTestCase;

#[Group('integration')]
final class AudienceRepositoryTest extends AbstractNewsletterTestCase
{
    use QueryCountingTrait;

    public function testASlugIsReadOnceUntilAnAudienceIsWrittenOrTheManagerCleared(): void
    {
        $repository = self::getContainer()->get(AudienceRepository::class);
        self::assertNull($repository->findOneBySlug('renamed-audience'));

        $audience = $this->createAudience();
        $slug = $audience->slug;
        $this->startCountingQueries($this->entityManager->getConnection());

        try {
            self::assertSame(1, $this->countQueries(static function () use ($repository, $slug): void {
                self::assertNotNull($repository->findOneBySlug($slug));
                self::assertNotNull($repository->findOneBySlug(' '.strtoupper($slug)));
            }));

            $audience = $repository->findOneBySlug($slug);
            self::assertNotNull($audience);
            $audience->slug = 'renamed-audience';
            $this->entityManager->flush();
            self::assertSame($audience, $repository->findOneBySlug('renamed-audience'), 'a remembered miss does not outlive a write');
            self::assertNull($repository->findOneBySlug($slug));

            $this->entityManager->clear();
            self::assertNotSame($audience, $repository->findOneBySlug('renamed-audience'), 'a detached audience is not served');
        } finally {
            $this->stopCountingQueries();
        }
    }
}
