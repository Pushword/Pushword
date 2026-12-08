<?php

declare(strict_types=1);

namespace Pushword\Core\Entity;

use Cocur\Slugify\Slugify;
use DateTime;
use DateTimeInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Exception;
use LogicException;
use Pushword\Core\Entity\PageTrait\PageI18nTrait;
use Pushword\Core\Entity\PageTrait\PageParentTrait;
use Pushword\Core\Entity\PageTrait\PageVariantTrait;
use Pushword\Core\Entity\PageTrait\RedirectFromTrait;
use Pushword\Core\Entity\SharedTrait\CustomPropertiesInterface;
use Pushword\Core\Entity\SharedTrait\ExtensiblePropertiesTrait;
use Pushword\Core\Entity\SharedTrait\HostTrait;
use Pushword\Core\Entity\SharedTrait\IdInterface;
use Pushword\Core\Entity\SharedTrait\IdTrait;
use Pushword\Core\Entity\SharedTrait\Taggable;
use Pushword\Core\Entity\SharedTrait\TagsTrait;
use Pushword\Core\Entity\SharedTrait\TimestampableTrait;
use Pushword\Core\Entity\SharedTrait\Weightable;
use Pushword\Core\Entity\SharedTrait\WeightTrait;
use Pushword\Core\Entity\ValueObject\OpenGraphData;
use Pushword\Core\Entity\ValueObject\PageRedirection;
use Pushword\Core\Entity\ValueObject\TwitterCardData;
use Pushword\Core\Repository\PageRepository;
use Pushword\Core\Validator\Constraints\PagePropertiesSchema;
use Stringable;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Traits: IdTrait (PK), HostTrait (multi-site key), TimestampableTrait (createdAt/updatedAt),
 *   PageI18nTrait (locale, translations), PageParentTrait (parent/children tree),
 *   PageVariantTrait (variantOf/variants, SEO consolidation),
 *   TagsTrait (comma-separated tags), WeightTrait (sort order), ExtensiblePropertiesTrait (JSON key-value bag).
 *
 * Key fields: slug, h1, title (SEO), mainContent (Markdown/HTML), publishedAt, metaRobots, name (breadcrumb), template.
 * Relations: mainImage →1 Media, editedBy/createdBy →1 User, extendedPage →1 Page (field inheritance).
 * CustomProperties store OG/Twitter metadata, searchExcerpt, cache flag, and arbitrary keys.
 */
#[ORM\MappedSuperclass]
#[ORM\HasLifecycleCallbacks]
#[UniqueEntity(fields: ['host', 'slug'], message: 'pageSlugAlreadyUsed', errorPath: 'slug')]
#[PagePropertiesSchema(groups: ['Default', PagePropertiesSchema::SCHEMA_GROUP])]
#[ORM\Entity(repositoryClass: PageRepository::class)]
#[ORM\Table(name: 'page')]
#[ORM\UniqueConstraint(name: 'unique_slug_host', columns: ['slug', 'host'])]
#[ORM\Index(name: 'idx_page_host', columns: ['host'])]
// Keep ID after host to preserve the existing host-index scan order for unsorted lists.
#[ORM\Index(name: 'idx_page_corpus_state', columns: ['host', 'id', 'published_at', 'slug', 'updated_at'])]
#[ORM\Index(name: 'idx_page_updated_at_id', columns: ['updated_at', 'id'])]
#[ORM\Index(name: 'idx_page_published_at', columns: ['published_at'])]
class Page implements IdInterface, Taggable, Stringable, Weightable, CustomPropertiesInterface
{
    use IdTrait;

    use HostTrait;

    use TimestampableTrait;

    use PageI18nTrait;

    use PageParentTrait;

    use PageVariantTrait;

    use RedirectFromTrait;

    use TagsTrait;

    use WeightTrait;

    use ExtensiblePropertiesTrait;

    #[Ignore]
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    public private(set) int $writeVersion = 1;

    // --- Editor properties (inlined from PageEditorTrait) ---

    #[ORM\ManyToOne(targetEntity: User::class)]
    public ?User $editedBy = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    public ?User $createdBy = null;

    #[ORM\Column(type: Types::TEXT, options: ['default' => ''])]
    public string $editMessage = '' {
        set(?string $value) => $this->editMessage = (string) $value;
    }

    // --- Extended page (inlined from PageExtendedTrait) ---

    #[ORM\ManyToOne(targetEntity: self::class)]
    public ?Page $extendedPage = null;

    // --- Main image (inlined from PageMainImageTrait) ---

    #[ORM\ManyToOne(targetEntity: Media::class, cascade: ['persist'], inversedBy: 'mainImagePages')]
    public ?Media $mainImage = null;

    public function __clone(): void
    {
        $this->id = null;
        $this->translations = new ArrayCollection();
        $this->childrenPages = new ArrayCollection();
        $this->variants = new ArrayCollection();
        $this->holdPublicationAt = null;
    }

    /** Not persisted: render-scoped, restarts with every fresh entity. */
    private int $galleryIdCounter = 0;

    /**
     * Backs `page.uniqueGalleryId` in the gallery template: each gallery on a page
     * takes the next id. Deterministic — unlike the template's historic `random()`
     * fallback — so an unchanged page re-renders to identical bytes, which lets
     * static builds skip rewrites and content-hash caches actually hit.
     */
    public function uniqueGalleryId(): int
    {
        return ++$this->galleryIdCounter;
    }

    public function getMainImage(): ?Media
    {
        return $this->mainImage ?? $this->extendedPage?->getMainImage();
    }

    public function setMainImage(?Media $media): self
    {
        if ($media instanceof Media && null === $media->getWidth()) {
            throw new Exception('mainImage must be an Image. Media imported is not an image');
        }

        $this->mainImage = $media;

        // Picking a real image clears any pending "not found" marker recorded by flat import.
        if ($media instanceof Media && $this->hasCustomProperty('mainImageNotFound')) {
            $this->removeCustomProperty('mainImageNotFound');
        }

        return $this;
    }

    // --- Core page properties ---

    #[ORM\Column(type: Types::STRING, length: 150)]
    #[Assert\Regex(pattern: '#(?:^|/)\.{1,2}(?:/|$)#', message: 'pageSlugPathSegment', match: false)]
    public string $slug = '' {
        get => '' === $this->slug ? (string) $this->id : $this->slug;
        set(?string $value) {
            $this->slug = null === $value ? '' : static::normalizeSlug($value);
        }
    }

    #[ORM\Column(type: Types::STRING, length: 255)]
    public string $h1 = '' {
        set(?string $value) => $this->h1 = (string) $value;
    }

    /**
     * RawContent would have been a more appropriate name.
     *
     * Writing it stores LF line endings (a browser posts the admin form with CRLF),
     * drops the empty anchors the editor leaves behind and invalidates the
     * redirection parsed from the previous content. Doctrine writes the backing
     * store directly, so loading a row does none of this.
     */
    #[ORM\Column(type: Types::TEXT)]
    public string $mainContent = '' {
        set(?string $value) {
            $this->mainContent = self::normalizeMainContent($value);

            $this->redirectionCache = null;
            $this->redirectionChecked = false;
        }
    }

    /**
     * Named so a caller can re-run the normalization over stored content — see
     * {@see \Pushword\Core\Command\CleanPageCommand}. Assigning the property to
     * itself would do the same, but reads (and gets refactored away) as a no-op.
     */
    public static function normalizeMainContent(?string $content): string
    {
        $content = trim((string) $content);
        $content = str_replace(["\r\n", "\r"], "\n", $content);

        return preg_replace('@<a[^>]+"></a>@U', '', $content) ?? throw new Exception();
    }

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true, options: ['default' => new CurrentTimestamp()])]
    public ?DateTimeInterface $publishedAt = null;

    /**
     * When set, the (already published) page keeps serving its previously generated
     * static file: edits are saved to the database but stay out of production until
     * the hold is released (set back to null). Distinct from the per-page cache
     * opt-out, which renders dynamically and exposes edits immediately.
     */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    public ?DateTimeInterface $holdPublicationAt = null;

    // --- Search/SEO properties (inlined from PageSearchTrait) ---

    /** HTML Title - SEO */
    #[ORM\Column(type: Types::TEXT)]
    public string $title = '' {
        set(?string $value) => $this->title = (string) $value;
    }

    /** May index? */
    #[ORM\Column(type: Types::STRING, length: 50, options: ['default' => ''])]
    public string $metaRobots = '' {
        set(?string $value) => $this->metaRobots = (string) $value;
    }

    /** Override the canonical URL (variant/duplicate SEO consolidation). */
    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    public ?string $customCanonical = null;

    /** Links improver / Breadcrumb */
    #[ORM\Column(type: Types::TEXT)]
    public string $name = '' {
        set(?string $value) => $this->name = (string) $value;
    }

    /** Template - promoted to real column from customProperties */
    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    public ?string $template = null;

    // --- Redirection (computed, not persisted) ---

    private ?PageRedirection $redirectionCache = null;

    private bool $redirectionChecked = false;

    // --- Constructor ---

    public function __construct(bool $initDateTimeProperties = true)
    {
        if ($initDateTimeProperties) {
            $this->initTimestampableProperties();
            $this->publishedAt = new DateTime();
        }
    }

    public function __toString(): string
    {
        return trim($this->host.'/'.$this->slug.' ');
    }

    public function isHoldPublication(): bool
    {
        return $this->holdPublicationAt instanceof DateTimeInterface;
    }

    public function setHoldPublication(bool $hold): self
    {
        $this->holdPublicationAt = $hold ? ($this->holdPublicationAt ?? new DateTime()) : null;

        return $this;
    }

    public function getRealSlug(): string
    {
        return 'homepage' === $this->slug ? '' : $this->slug;
    }

    public static function normalizeSlug(string $slug): string
    {
        $slugify = new Slugify(['regexp' => '/[^A-Za-z0-9_\/\.]+/']);
        $slug = $slugify->slugify($slug);

        return trim($slug, '/');
    }

    public function isPublished(): bool
    {
        return $this->publishedAt instanceof DateTimeInterface && $this->publishedAt <= new DateTime('now');
    }

    /**
     * Whether a robot may list this page: the notion `pages_list()` filters on by
     * default, the search index keys off, and the link graph counts.
     *
     * Its counterpart, for when the rule has to be applied by the query rather than
     * to a loaded page, is {@see PageRepository::getIndexablePagesQuery()} — which
     * adds on top the variant rule the sitemap and the feed need.
     */
    public function isIndexable(): bool
    {
        return $this->isPublished()
            && ! $this->hasRedirection()
            && ! $this->hasNoindex();
    }

    /**
     * The error page is noindex whatever its `metaRobots` says: it is what a missing
     * URL renders, so a robot listing it would list "not found" as content.
     *
     * Its SQL twin is {@see PageRepository::andIndexable()} — the two have to stay
     * in step.
     */
    public function hasNoindex(): bool
    {
        return $this->isErrorPage() || $this->metaRobotsHasNoindex();
    }

    /**
     * The page a missing URL renders (`p('404')` in error.html.twig), or its
     * translation under the locale prefix (`fr/404`), which the static export
     * serves for missing URLs under /fr/. A `404` page elsewhere in the tree
     * (`seo/404`) is an ordinary page.
     */
    public function isErrorPage(): bool
    {
        return '404' === $this->slug || strtolower($this->locale).'/404' === $this->slug;
    }

    /**
     * The `content` of `<meta name="robots">`: `metaRobots` as written, plus the
     * `noindex` the error page carries when its editor did not write one.
     */
    public function getMetaRobotsContent(): string
    {
        if (! $this->isErrorPage() || $this->metaRobotsHasNoindex()) {
            return $this->metaRobots;
        }

        return '' === $this->metaRobots ? 'noindex' : 'noindex, '.$this->metaRobots;
    }

    /**
     * Substring and case-insensitive, because `metaRobots` is a free-text list of
     * directives: `noindex` travels with the others (`noindex, noarchive`), and the
     * value is written by hand in a flat file or over the API, where nothing
     * normalizes its case. Only the admin form spells it lowercase and alone.
     *
     * `none` is the robots shorthand for `noindex, nofollow`: search engines honour
     * it, so a page carrying it is de-indexed whatever we think here. Missing it went
     * unnoticed precisely because nothing failed — the page just stayed in the
     * sitemap, the feed and the link graph after being dropped from the index. No
     * other directive (`nosnippet`, `notranslate`, `noimageindex`, …) contains it.
     *
     * Its SQL twin is the pair of `LOWER(...) NOT LIKE` in
     * {@see PageRepository::andIndexable()}.
     */
    private function metaRobotsHasNoindex(): bool
    {
        return false !== stripos($this->metaRobots, 'noindex')
            || false !== stripos($this->metaRobots, 'none');
    }

    // --- Template ---

    public function getTemplate(): ?string
    {
        return $this->template ?? $this->extendedPage?->getTemplate();
    }

    public function getCustomProperty(string $name): mixed
    {
        return $this->customProperties[$name] ?? $this->extendedPage?->getCustomProperty($name);
    }

    // --- Page cache opt-out (used by pushword/static-generator in cache:static mode) ---

    public function isCache(): bool
    {
        return false !== $this->getCustomProperty('cache');
    }

    public function setCache(bool $enabled): self
    {
        $this->setCustomProperty('cache', $enabled);

        return $this;
    }

    // --- Search excerpt (fixed typo: searchExcrept -> searchExcerpt) ---

    public function getSearchExcerpt(): ?string
    {
        return $this->hasCustomProperty('searchExcerpt')
            ? (string) $this->getCustomPropertyScalar('searchExcerpt')
            : null;
    }

    public function setSearchExcerpt(?string $searchExcerpt): self
    {
        $this->setCustomProperty('searchExcerpt', $searchExcerpt);

        return $this;
    }

    // --- Open Graph (explicit getters, stored in customProperties) ---

    public function getOgTitle(): ?string
    {
        return $this->hasCustomProperty('ogTitle') ? (string) $this->getCustomPropertyScalar('ogTitle') : null;
    }

    public function setOgTitle(?string $ogTitle): self
    {
        $this->setCustomProperty('ogTitle', $ogTitle);

        return $this;
    }

    public function getOgDescription(): ?string
    {
        return $this->hasCustomProperty('ogDescription') ? (string) $this->getCustomPropertyScalar('ogDescription') : null;
    }

    public function setOgDescription(?string $ogDescription): self
    {
        $this->setCustomProperty('ogDescription', $ogDescription);

        return $this;
    }

    public function getOgImage(): ?string
    {
        return $this->hasCustomProperty('ogImage') ? (string) $this->getCustomPropertyScalar('ogImage') : null;
    }

    public function setOgImage(?string $ogImage): self
    {
        $this->setCustomProperty('ogImage', $ogImage);

        return $this;
    }

    // --- Twitter Card (explicit getters, stored in customProperties) ---

    public function getTwitterCard(): ?string
    {
        return $this->hasCustomProperty('twitterCard') ? (string) $this->getCustomPropertyScalar('twitterCard') : null;
    }

    public function setTwitterCard(?string $twitterCard): self
    {
        $this->setCustomProperty('twitterCard', $twitterCard);

        return $this;
    }

    public function getTwitterSite(): ?string
    {
        return $this->hasCustomProperty('twitterSite') ? (string) $this->getCustomPropertyScalar('twitterSite') : null;
    }

    public function setTwitterSite(?string $twitterSite): self
    {
        $this->setCustomProperty('twitterSite', $twitterSite);

        return $this;
    }

    public function getTwitterCreator(): ?string
    {
        return $this->hasCustomProperty('twitterCreator') ? (string) $this->getCustomPropertyScalar('twitterCreator') : null;
    }

    public function setTwitterCreator(?string $twitterCreator): self
    {
        $this->setCustomProperty('twitterCreator', $twitterCreator);

        return $this;
    }

    public function getOpenGraphData(): OpenGraphData
    {
        return new OpenGraphData(
            title: $this->getOgTitle(),
            description: $this->getOgDescription(),
            image: $this->getOgImage(),
        );
    }

    public function getTwitterCardData(): TwitterCardData
    {
        return new TwitterCardData(
            card: $this->getTwitterCard(),
            site: $this->getTwitterSite(),
            creator: $this->getTwitterCreator(),
        );
    }

    // --- Redirection (uses PageRedirection value object) ---

    public function getRedirection(): ?PageRedirection
    {
        if (! $this->redirectionChecked) {
            $this->redirectionCache = PageRedirection::fromContent($this->mainContent);
            $this->redirectionChecked = true;
        }

        return $this->redirectionCache;
    }

    public function hasRedirection(): bool
    {
        return $this->getRedirection() instanceof PageRedirection;
    }

    public function getRedirectionUrl(): string
    {
        $redirection = $this->getRedirection();

        return $redirection->url ?? throw new LogicException('Check hasRedirection() before calling getRedirectionUrl()');
    }

    public function getRedirectionCode(): int
    {
        $redirection = $this->getRedirection();

        return $redirection->code ?? throw new LogicException('Check hasRedirection() before calling getRedirectionCode()');
    }

    // --- Managed property keys (OG/Twitter fields are managed by dedicated form fields) ---

    /** @return string[] */
    public function getManagedPropertyKeys(): array
    {
        return [
            ...array_keys($this->runtimeManagedKeys),
            'ogTitle', 'ogDescription', 'ogImage',
            'twitterCard', 'twitterSite', 'twitterCreator',
            'searchExcerpt',
        ];
    }
}
