<?php

declare(strict_types=1);

namespace Pushword\Admin\Tests\Service;

use DateTime;
use PHPUnit\Framework\TestCase;
use Pushword\Admin\Service\TranslationReview;
use Pushword\Core\Entity\Page;

final class TranslationReviewFingerprintTest extends TestCase
{
    public function testChangesToAuthoredTextInvalidateTheReview(): void
    {
        $source = new Page();
        $fingerprints = [TranslationReview::fingerprint($source)];

        $source->h1 = 'New heading';
        $fingerprints[] = TranslationReview::fingerprint($source);

        $source->title = 'New search title';
        $fingerprints[] = TranslationReview::fingerprint($source);

        $source->name = 'New navigation label';
        $fingerprints[] = TranslationReview::fingerprint($source);

        $source->mainContent = 'New body';
        $fingerprints[] = TranslationReview::fingerprint($source);

        $source->setSearchExcerpt('New search description');
        $fingerprints[] = TranslationReview::fingerprint($source);

        self::assertCount(6, array_unique($fingerprints));
    }

    public function testMetadataEditsKeepTheExistingReviewValid(): void
    {
        $source = new Page();
        $fingerprint = TranslationReview::fingerprint($source);

        $source->weight = 8;
        $source->publishedAt = new DateTime();
        $source->updatedAt = new DateTime();

        self::assertSame($fingerprint, TranslationReview::fingerprint($source));
    }
}
