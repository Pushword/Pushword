<?php

declare(strict_types=1);

namespace Pushword\Snippet\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Pushword\Core\Entity\SharedTrait\CustomPropertiesInterface;
use Pushword\Core\Entity\SharedTrait\ExtensiblePropertiesTrait;
use Pushword\Core\Entity\SharedTrait\HostTrait;
use Pushword\Core\Entity\SharedTrait\IdInterface;
use Pushword\Core\Entity\SharedTrait\IdTrait;
use Pushword\Core\Entity\SharedTrait\Taggable;
use Pushword\Core\Entity\SharedTrait\TagsTrait;
use Pushword\Core\Entity\SharedTrait\TimestampableTrait;
use Pushword\Snippet\Repository\SnippetRepository;
use Stringable;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Editor-owned reusable content fragment, referenced by `slug` from page content
 * via the `snippet('slug')` Twig function. Per-host (one row per locale/site),
 * stored as Markdown, rendered through the same filter pipeline as a Page.
 *
 * Traits: IdTrait (PK), HostTrait (per-locale host), TimestampableTrait,
 *   TagsTrait (organisation), ExtensiblePropertiesTrait (custom key-value bag).
 */
#[ORM\HasLifecycleCallbacks]
#[ORM\Entity(repositoryClass: SnippetRepository::class)]
#[ORM\Table(name: 'snippet')]
#[ORM\UniqueConstraint(name: 'unique_snippet_slug_host', columns: ['slug', 'host'])]
#[ORM\Index(name: 'idx_snippet_slug', columns: ['slug'])]
class Snippet implements IdInterface, Taggable, Stringable, CustomPropertiesInterface
{
    use ExtensiblePropertiesTrait;
    use HostTrait;
    use IdTrait;
    use TagsTrait;
    use TimestampableTrait;

    #[Ignore]
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    public private(set) int $writeVersion = 1;

    #[Assert\Regex(pattern: '/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', message: 'snippet.slug.invalid')]
    #[ORM\Column(type: Types::STRING, length: 255)]
    public string $slug = '' {
        set(string $value) => $this->slug = self::normalizeSlug($value);
    }

    /** Falls back to the slug, so a snippet always has something to show. */
    #[ORM\Column(type: Types::STRING, length: 255)]
    public string $name = '' {
        get => '' !== $this->name ? $this->name : $this->slug;
        set(?string $value) => $this->name = (string) $value;
    }

    #[ORM\Column(type: Types::TEXT)]
    public string $content = '' {
        set(?string $value) => $this->content = (string) $value;
    }

    public function __construct()
    {
        $this->initTimestampableProperties();
    }

    public function __toString(): string
    {
        return $this->name;
    }

    public function revision(): string
    {
        return sprintf('"%d-%d"', $this->id, $this->writeVersion);
    }

    public static function normalizeSlug(string $slug): string
    {
        return trim(strtolower($slug));
    }
}
