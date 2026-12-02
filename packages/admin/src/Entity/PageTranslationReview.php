<?php

declare(strict_types=1);

namespace Pushword\Admin\Entity;

use Doctrine\ORM\Mapping as ORM;
use Pushword\Core\Entity\Page;

#[ORM\Entity]
#[ORM\Table(name: 'page_translation_review')]
class PageTranslationReview
{
    public function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public readonly Page $source,
        #[ORM\Id]
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public readonly Page $translation,
        #[ORM\Column(length: 32)]
        public string $sourceFingerprint,
    ) {
    }
}
