<?php

declare(strict_types=1);

namespace Pushword\Flat\Importer;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Exception;
use LogicException;
use Override;
use Psr\Log\LoggerInterface;
use Pushword\Core\Entity\Media;
use Pushword\Core\Entity\Page;
use Pushword\Core\Entity\User;
use Pushword\Core\PropertySchema\PagePropertySchemaRegistry;
use Pushword\Core\Repository\MediaRepository;
use Pushword\Core\Repository\PageRepository;
use Pushword\Core\Service\EditorialTimezone;
use Pushword\Core\Service\RevisionCalculator;
use Pushword\Core\Utils\Entity;
use Pushword\Core\Validator\Constraints\PagePropertiesSchema;
use Pushword\Flat\Converter\PropertyConverterRegistry;
use Pushword\Flat\Converter\PublishedAtConverter;
use Pushword\Flat\FlatFileContentDirFinder;
use Pushword\Flat\Serializer\PageFileSerializer;
use Pushword\Flat\Service\ImportEditorResolver;
use Spatie\YamlFrontMatter\Document;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Service\Attribute\Required;
use TypeError;

/**
 * Permit to find error in image or link.
 *
 * @extends AbstractImporter<Page>
 */
final class PageImporter extends AbstractImporter
{
    /**
     * @var Page[]|null
     */
    private ?array $pages = null;

    /**
     * @var array<string, array<string, mixed>>
     */
    private array $toAddAtTheEnd = [];

    #[Required]
    public FlatFileContentDirFinder $contentDirFinder;

    #[Required]
    public PageRepository $pageRepo;

    #[Required]
    public MediaRepository $mediaRepo;

    #[Required]
    public LoggerInterface $logger;

    #[Required]
    public PropertyConverterRegistry $converterRegistry;

    #[Required]
    public PageFileSerializer $pageFileSerializer;

    #[Required]
    public ValidatorInterface $validator;

    #[Required]
    public PagePropertySchemaRegistry $schemaRegistry;

    #[Required]
    public RevisionCalculator $revisions;

    #[Required]
    public ImportEditorResolver $editorResolver;

    #[Required]
    public PublishedAtConverter $publishedAtConverter;

    #[Required]
    public EditorialTimezone $editorialTimezone;

    /** @var array<string, list<string>> slug => translated violation messages */
    private array $invalidPages = [];

    /** @var array<string, int> undeclared custom property key => pages carrying it */
    private array $undeclaredKeys = [];

    /** @var array<string, int> required property key => pages missing it */
    private array $missingRequired = [];

    private Filesystem $filesystem {
        get => $this->filesystem ??= new Filesystem();
    }

    private bool $newPage = false;

    private int $importedCount = 0;

    private int $skippedCount = 0;

    /** @var array<string, string> where key is the relative file path and value is the slug */
    private array $slugs = [];

    /** @var array<string, Page> where key is the slug */
    private array $pageList = [];

    /** @var array<string, true> translation pairs that were explicitly added (format: "refA|refB") */
    private array $addedTranslationPairs = [];

    /** @var array<string, Page> slug => Page index for O(1) lookups */
    private array $slugIndex = [];

    private function getContentDir(): string
    {
        $host = $this->apps->get()->getMainHost();

        return $this->contentDirFinder->get($host);
    }

    public function getDocumentFromFile(string $filePath): ?Document
    {
        $filename = basename($filePath);
        if (str_ends_with($filePath, 'pages.csv')
          || str_ends_with($filePath, 'medias.csv')
          || str_ends_with($filePath, 'conversation.csv')
          || str_ends_with($filePath, 'redirection.csv')
          || str_ends_with($filePath, '.pending.md')
          || 1 === preg_match('/^index(\.[a-z]{2}(-[a-zA-Z]{2,})?)?\.csv$/', $filename)
          || 1 === preg_match('/^index\.draft(\.[a-z]{2}(-[a-zA-Z]{2,})?)?\.csv$/', $filename)
        ) {
            return null;
        }

        if (! str_ends_with($filePath, '.md') && ! str_starts_with($this->getMimeTypeFromFile($filePath), 'text/')) {
            return null;
        }

        return $this->pageFileSerializer->parse($this->filesystem->readFile($filePath));
    }

    /**
     * @return non-empty-string
     */
    public function getSlug(string $filePath, Document $document): string
    {
        $slug = $document->matter('slug');
        $filePathSlug = $this->filePathToSlug($filePath);

        if (is_int($slug) || is_float($slug)) {
            $slug = (string) $slug;
        }

        if (! is_string($slug) || '' === $slug) {
            return $filePathSlug;
        }

        if ($slug !== $filePathSlug) {
            // todo : throw and exception ?
            $this->logger->warning('Slug mismatch for file `{filePath}` and slug `{slug}`', [
                'filePath' => $filePath,
                'slug' => $slug,
            ]);
        }

        return $slug;
    }

    /** @param bool $force let the file win even when the page was edited after it */
    #[Override]
    public function import(string $filePath, DateTimeInterface $lastEditDateTime, bool $force = false): bool
    {
        $document = $this->getDocumentFromFile($filePath);
        if (! $document instanceof Document) {
            return false;
        }

        $slug = $this->getSlug($filePath, $document);

        $relativeFilePath = str_replace($this->getContentDir().'/', '', $filePath);
        $this->slugs[$relativeFilePath] = $slug;

        $data = $document->matter();
        $data = \is_array($data) ? $data : throw new Exception(\sprintf('Failed to parse front matter in "%s": expected array, got %s', $filePath, get_debug_type($data)));
        /** @var array<string, mixed> $data */
        $previousImportedCount = $this->importedCount;
        $this->pageList[$slug] = $this->editPage($slug, $data, $document->body(), $lastEditDateTime, $relativeFilePath, $force);

        // Return true if this file was actually imported (not skipped)
        return $this->importedCount > $previousImportedCount;
    }

    /**
     * @return non-empty-string
     */
    public function filePathToSlug(string $filePath): string
    {
        $slug = preg_replace('/\.md$/i', '', str_replace($this->getContentDir().'/', '', $filePath)) ?? throw new Exception(\sprintf('Failed to extract slug from file path "%s"', $filePath));

        if ('index' === $slug) {
            $slug = 'homepage';
        } elseif ('index' === basename($slug)) {
            $slug = substr($slug, 0, -\strlen('index'));
        }

        $slug = Page::normalizeSlug($slug);
        assert('' !== $slug);

        return $slug;
    }

    private function getPageFromSlug(string $slug): Page
    {
        $page = $this->getPage($slug);
        $this->newPage = false;

        if (! $page instanceof Page) {
            $initDateTimeProperties = false;
            $page = new Page($initDateTimeProperties);
            $this->newPage = true;
        }

        return $page;
    }

    private function relativeMarkdownLinkToSlugLink(): void
    {
        foreach ($this->slugs as $slug) {
            $page = $this->pageList[$slug] ?? throw new Exception($slug);

            $content = $page->mainContent;
            // $content = preg_replace('/\[(.+)\]\(([^\/].*)\.md\)/', '[$1](/$2)', $content);
            preg_match_all('/\[(.+)\]\(([^\/].*\.md)(#?(.*))\)/', $content, $matches);
            foreach ($matches[0] as $k => $match) {
                if (! isset($this->slugs[$matches[2][$k]])) {
                    continue;
                }

                $content = str_replace($match, '['.$matches[1][$k].'](/'.$this->slugs[$matches[2][$k]].($matches[3][$k] ?? '').')', $content);
            }

            $page->mainContent = $content;
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function editPage(
        string $slug,
        array $data,
        string $content,
        DateTime|DateTimeImmutable|DateTimeInterface $lastEditDateTime,
        string $relativeFilePath,
        bool $force,
    ): Page {
        unset($data['id']);

        $page = $this->getPageFromSlug($slug);

        if (! $force && ! $this->newPage && $page->updatedAt > $lastEditDateTime) {
            ++$this->skippedCount;

            return $page; // no update needed
        }

        // Equal timestamps are not proof the file is untouched: filemtime() resolves
        // to the second and the import stamps updatedAt with it, so an edit landing in
        // that same second ties instead of looking newer. Handing the tie to the
        // database made that edit invisible for good — nothing re-reads the file until
        // its mtime moves again. Hydrate and let the content decide.
        $revisionBeforeImport = $this->newPage ? null : $this->revisions->compute($page);
        $missingMainImage = $page->customProperties['mainImageNotFound'] ?? null;
        if (! $this->newPage) {
            $data = $this->withMissingPropertyResets($page, $data);
        }

        // No authenticated user exists in CLI context: the editor comes from the file
        // (see below) or, for a page being created, from the site's default editor.
        // Either way editMessage records the flat origin to keep the edit traceable.
        $page->editMessage = 'Imported via pw:flat:sync from '.$relativeFilePath;

        $page->customProperties = [];

        $publishedAtExplicitlySet = false;

        foreach ($data as $key => $value) {
            $key = $this->normalizePropertyName($key);
            $camelKey = self::underscoreToCamelCase($key);

            if (\in_array($camelKey, ['revision', 'writeVersion'], true)) {
                continue; // export-only stamps; re-importing the first would loop on every sync
            }

            if (\array_key_exists($camelKey, $this->getObjectRequiredProperties())) {
                $this->toAddAtTheEnd[$slug] = array_merge($this->toAddAtTheEnd[$slug] ?? [], [$camelKey => $value]);

                continue;
            }

            if (\in_array($camelKey, ['editedBy', 'createdBy'], true)) {
                // Exported as the user's email. An email no user answers to keeps whoever
                // the page already had, rather than becoming a custom property shadowing
                // the relation in every later export.
                $user = $this->editorResolver->resolve($value);
                if ($user instanceof User) {
                    $page->{$camelKey} = $user;
                }

                continue;
            }

            if ('mainImageNotFound' === $camelKey) {
                // Marker persisted by a previous failed import: retry resolving it as a mainImage.
                $this->toAddAtTheEnd[$slug] = array_merge($this->toAddAtTheEnd[$slug] ?? [], ['mainImage' => $value]);

                continue;
            }

            if ('locale' === $camelKey) {
                $page->locale = \is_scalar($value) ? (string) $value : '';

                continue;
            }

            if ('publishedAt' === $camelKey) {
                $value = $this->publishedAtConverter->fromFlatValue($value);
                $publishedAtExplicitlySet = true;
                if ($value?->getTimestamp() === $page->publishedAt?->getTimestamp()) {
                    // Same instant: keep the managed instance. Doctrine's changeset compares
                    // objects by identity, so a fresh equal DateTime would dirty the page and
                    // preUpdate would bump updatedAt — churning every revision on a no-op sync.
                    continue;
                }
            } elseif (\in_array($camelKey, ['createdAt', 'updatedAt', 'holdPublicationAt'], true) && \is_scalar($value)) {
                $value = $this->editorialTimezone->parse((string) $value);
                $current = $page->{$camelKey};
                if ($current instanceof DateTimeInterface && $current->getTimestamp() === $value->getTimestamp()) {
                    continue;
                }
            }

            $setter = 'set'.ucfirst($camelKey);
            if (method_exists($page, $setter)) {
                $page->{$setter}($value); // @phpstan-ignore-line

                continue;
            }

            if (Entity::isPubliclyWritableProperty($page, $camelKey)) {
                try {
                    $page->{$camelKey} = $value; // @phpstan-ignore property.dynamicName

                    continue;
                } catch (TypeError) {
                    // Incompatible value for a typed property (eg a string for
                    // editedBy: ?User): keep the historic customProperties fallback.
                }
            }

            $converted = $this->converterRegistry->fromFlatValue($key, $value);
            if (null !== $converted) {
                $page->setCustomProperty($key, $converted);
            }
        }

        if (null !== $missingMainImage && ($this->toAddAtTheEnd[$slug]['mainImage'] ?? null) === $missingMainImage) {
            // Cleared by the deferred lookup once the media exists. Dropped until then, it
            // had the page written twice, with two versions, by every import.
            $page->setCustomProperty('mainImageNotFound', $missingMainImage);
        }

        $page->host = $this->apps->get()->getMainHost();
        $page->slug = $slug;
        if ('' === $page->locale || '0' === $page->locale) {
            $page->locale = $this->apps->get()->locale;
        }

        $page->mainContent = $content;

        if ($this->newPage) {
            $this->attributeToDefaultEditor($page);
            $this->initDateTimeProperties($page, $lastEditDateTime, $publishedAtExplicitlySet);
            $this->em->persist($page);
        } elseif ($revisionBeforeImport === $this->revisions->compute($page)) {
            ++$this->skippedCount;

            return $page; // the file holds what the database already holds
        } else {
            $page->updatedAt = $lastEditDateTime;
            $page->skipAutoTimestamp = true;
        }

        $this->logger->info('Importing page `'.$slug.'` ('.($this->newPage ? 'new' : $page->id).')');
        ++$this->importedCount;

        $this->reportSchemaCompliance($slug, $page);

        return $page;
    }

    /**
     * Import and report, never block: one bad frontmatter must not fail a
     * deploy. Validates the pw_schema group alone (cheap, no DB lookups) and
     * tallies the registry's compliance findings across pages.
     */
    private function reportSchemaCompliance(string $slug, Page $page): void
    {
        $violations = $this->validator->validate($page, null, [PagePropertiesSchema::SCHEMA_GROUP]);
        foreach ($violations as $violation) {
            $this->invalidPages[$slug][] = (string) $violation->getMessage();
        }

        $compliance = $this->schemaRegistry->complianceFor($page);
        foreach ($compliance['undeclared'] as $key) {
            $this->undeclaredKeys[$key] = ($this->undeclaredKeys[$key] ?? 0) + 1;
        }

        foreach ($compliance['missingRequired'] as $name) {
            $this->missingRequired[$name] = ($this->missingRequired[$name] ?? 0) + 1;
        }
    }

    /**
     * @return array{invalid: array<string, list<string>>, undeclared: array<string, int>, missing_required: array<string, int>}
     */
    public function getSchemaReport(): array
    {
        return [
            'invalid' => $this->invalidPages,
            'undeclared' => $this->undeclaredKeys,
            'missing_required' => $this->missingRequired,
        ];
    }

    /**
     * A file that named its editor keeps it; one that named nobody is attributed to the
     * site's editor of record, so a page born from a file is not left for the first admin
     * save to claim. Only at creation: on a later sync the editor of an edit made outside
     * the admin is genuinely unknown, and editMessage already records where it came from.
     */
    private function attributeToDefaultEditor(Page $page): void
    {
        $defaultEditor = $this->editorResolver->getDefaultEditor();

        if (! $defaultEditor instanceof User) {
            return;
        }

        $page->createdBy ??= $defaultEditor;
        $page->editedBy ??= $defaultEditor;
    }

    private function initDateTimeProperties(Page $page, DateTimeInterface $lastEditDateTime, bool $publishedAtExplicitlySet = false): void
    {
        if (! $publishedAtExplicitlySet && ! $page->publishedAt instanceof DateTimeInterface) {
            $page->publishedAt = $lastEditDateTime;
        }

        if (! $page->getCreatedAtNullable() instanceof DateTimeInterface) {
            $page->createdAt = $lastEditDateTime;
        }

        if (! $page->getUpdatedAtNullable() instanceof DateTimeInterface) {
            $page->updatedAt = $lastEditDateTime;
        }
    }

    private function normalizePropertyName(string $propertyName): string
    {
        if ('parent' === $propertyName) {
            return 'parentPage';
        }

        return $propertyName;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function withMissingPropertyResets(Page $page, array $data): array
    {
        $temporaryKeys = [];
        foreach (array_keys($data) as $key) {
            $canonicalKey = self::underscoreToCamelCase($this->normalizePropertyName($key));
            if ($canonicalKey === $key || \array_key_exists($canonicalKey, $data)) {
                continue;
            }

            $data[$canonicalKey] = $data[$key];
            $temporaryKeys[] = $canonicalKey;
        }

        if (! \array_key_exists('editMessage', $data)) {
            $data['editMessage'] = $page->editMessage;
            $temporaryKeys[] = 'editMessage';
        }

        // These two properties keep their established explicit syntax: `draft`
        // unpublishes a page, while `translations: []` removes every translation.
        foreach (['publishedAt', 'translations'] as $property) {
            if (\array_key_exists($property, $data)) {
                continue;
            }

            $data[$property] = null;
            $temporaryKeys[] = $property;
        }

        $data = $this->pageFileSerializer->withMissingPropertyResets($page, $data);

        foreach ($temporaryKeys as $temporaryKey) {
            unset($data[$temporaryKey]);
        }

        return $data;
    }

    private function toAddAtTheEnd(): void
    {
        foreach ($this->toAddAtTheEnd as $slug => $data) {
            /** @phpstan-ignore cast.useless */
            $slug = (string) $slug; // PHP coerces numeric-string array keys to int at runtime
            $page = $this->getPage($slug);
            if (! $page instanceof Page) {
                $this->logger->warning('Page `{slug}` not found when processing deferred properties', ['slug' => $slug]);

                continue;
            }

            foreach ($data as $property => $value) {
                $object = $this->getObjectRequiredProperty($property);

                if (Page::class === $object) {
                    if (null === $value || '' === $value) {
                        $page->{$property} = null; // @phpstan-ignore property.dynamicName

                        continue;
                    }

                    if (! \is_string($value)) {
                        throw new LogicException(\sprintf('Property "%s" in page "%s" must be a slug string, got %s (%s)', $property, $slug, get_debug_type($value), var_export($value, true)));
                    }

                    $page->{$property} = $this->getPage($value); // @phpstan-ignore property.dynamicName

                    continue;
                }

                if (Media::class === $object) {
                    if (null === $value || '' === $value) {
                        $page->setMainImage(null);

                        continue;
                    }

                    if (! \is_string($value)) {
                        throw new LogicException(\sprintf('Expected string value for media property "%s", got %s', $property, get_debug_type($value)));
                    }

                    $mediaName = preg_replace('@^/?media/(default)?/@', '', $value) ?? throw new Exception(\sprintf('Failed to extract media name from "%s" for property "%s"', $value, $property));
                    $media = $this->mediaRepo->findOneByFileName($mediaName);
                    if (! $media instanceof Media) {
                        // Record the unresolved reference so it round-trips and gets retried on each import.
                        $page->setCustomProperty('mainImageNotFound', $value);
                        $this->logger->warning('Media `{value}` ({mediaName}) not found in `{slug)}`, recorded as mainImageNotFound for retry', [
                            'value' => $value,
                            'mediaName' => $mediaName,
                            'slug' => $slug,
                        ]);

                        continue;
                    }

                    $page->setMainImage($media);

                    continue;
                }

                $this->{$object}($page, $property, $value); // @phpstan-ignore-line
            }
        }
    }

    /**
     * @param string[] $pageSlugs
     */
    private function addPages(Page $page, string $property, array $pageSlugs): void
    {
        if ('translations' === $property) {
            $this->syncTranslations($page, $pageSlugs);

            return;
        }

        $setter = 'set'.ucfirst($property);
        $page->{$setter}([]); // @phpstan-ignore-line
        foreach ($pageSlugs as $p) {
            $adder = 'add'.ucfirst($property);
            $page->{$adder}($this->getPage($p)); // @phpstan-ignore-line
        }
    }

    /**
     * Sync translations for a page, handling additions and removals.
     *
     * Addition takes precedence: if page A adds B, the link is created even if B.md doesn't list A.
     * Removal only happens if no other page added the translation during this import cycle.
     *
     * Supports cross-host references using the format "host/slug" (e.g. "other.dev/my-article").
     * The part before the first "/" is checked against registered hosts to distinguish from nested slugs.
     *
     * @param string[] $newTranslationRefs
     */
    private function syncTranslations(Page $page, array $newTranslationRefs): void
    {
        $currentTranslations = $page->translations->toArray();
        $currentRefs = array_map($this->buildTranslationRef(...), $currentTranslations);
        $pageSlug = $page->slug;

        $toAdd = array_diff($newTranslationRefs, $currentRefs);
        $toRemove = array_diff($currentRefs, $newTranslationRefs);

        // First, add new translations and mark them (including transitive pairs)
        foreach ($toAdd as $ref) {
            $translationPage = $this->resolveTranslationRef($ref);
            if (! $translationPage instanceof Page) {
                $this->logger->warning('Translation `{ref}` not found for page `{slug}`', ['ref' => $ref, 'slug' => $pageSlug]);

                continue;
            }

            $page->addTranslation($translationPage);
            $this->markTranslationAsAdded($pageSlug, $ref);
        }

        // Mark all transitive pairs created by recursive addTranslation
        if ([] !== $toAdd) {
            $allRefs = array_map($this->buildTranslationRef(...), $page->translations->toArray());
            foreach ($allRefs as $refA) {
                foreach ($allRefs as $refB) {
                    if ($refA !== $refB) {
                        $this->markTranslationAsAdded($refA, $refB);
                    }
                }
            }
        }

        // Then, remove translations only if they weren't added by another page
        foreach ($toRemove as $ref) {
            // Don't remove a translation that was explicitly added earlier in this import
            if ($this->wasTranslationAdded($pageSlug, $ref)) {
                continue;
            }

            $translationPage = $this->resolveTranslationRef($ref);
            if ($translationPage instanceof Page) {
                $page->removeTranslation($translationPage);
            }
        }
    }

    /**
     * Resolve a translation reference that may be a simple slug or a cross-host "host/slug" reference.
     */
    private function resolveTranslationRef(string $ref): ?Page
    {
        $slashPos = strpos($ref, '/');
        if (false !== $slashPos) {
            $possibleHost = substr($ref, 0, $slashPos);
            if ($this->apps->isKnownHost($possibleHost)) {
                $slug = substr($ref, $slashPos + 1);

                return $this->pageRepo->findOneBy(['slug' => $slug, 'host' => $possibleHost]);
            }
        }

        return $this->getPage($ref);
    }

    /**
     * Build a translation reference string for a page.
     * Returns "host/slug" for cross-host pages, or just "slug" for same-host pages.
     */
    private function buildTranslationRef(Page $page): string
    {
        $currentHost = $this->apps->get()->getMainHost();
        if ($page->host !== $currentHost) {
            return $page->host.'/'.$page->slug;
        }

        return $page->slug;
    }

    /**
     * Mark a translation pair as explicitly added during this import cycle.
     */
    private function markTranslationAsAdded(string $refA, string $refB): void
    {
        // Store both directions to catch the pair regardless of order
        $this->addedTranslationPairs[$refA.'|'.$refB] = true;
        $this->addedTranslationPairs[$refB.'|'.$refA] = true;
    }

    /**
     * Check if a translation pair was explicitly added during this import cycle.
     */
    private function wasTranslationAdded(string $refA, string $refB): bool
    {
        return isset($this->addedTranslationPairs[$refA.'|'.$refB]);
    }

    #[Override]
    public function finishImport(): void
    {
        $this->relativeMarkdownLinkToSlugLink();

        $this->em->flush();

        // Merge newly imported pages into slug index instead of reloading from DB
        foreach ($this->pageList as $slug => $page) {
            $this->slugIndex[$slug] = $page;
        }

        $this->toAddAtTheEnd();

        $this->em->flush();
    }

    /**
     * Todo, get them automatically.
     *
     * @return array{extendedPage: class-string<Page>, parentPage: class-string<Page>, variantOf: class-string<Page>, translations: string, mainImage: class-string<Media>}
     */
    private function getObjectRequiredProperties(): array
    {
        return [
            'extendedPage' => Page::class,
            'parentPage' => Page::class,
            'variantOf' => Page::class,
            'translations' => 'addPages',
            'mainImage' => Media::class,
        ];
    }

    private function getObjectRequiredProperty(string $key): string
    {
        $properties = $this->getObjectRequiredProperties();

        return $properties[$key];
    }

    private function getPage(mixed $criteria): ?Page
    {
        if (\is_array($criteria)) {
            /** @var array<string, mixed> $criteria */
            return $this->em->getRepository(Page::class)->findOneBy($criteria);
        }

        if (! \is_string($criteria)) {
            throw new Exception(\sprintf('Expected slug (string) for getPage(), got %s (%s)', get_debug_type($criteria), var_export($criteria, true)));
        }

        // Check freshly imported pages first (not yet flushed to DB)
        if (isset($this->pageList[$criteria])) {
            return $this->pageList[$criteria];
        }

        // Then check slug index (O(1) lookup from DB-loaded pages)
        $this->getPages(); // ensure slugIndex is populated

        return $this->slugIndex[$criteria] ?? null;
    }

    /**
     * @return Page[]
     */
    private function getPages(): array
    {
        if (null !== $this->pages) {
            return $this->pages;
        }

        $this->pages = $this->pageRepo->findByHost($this->apps->get()->getMainHost());

        $this->slugIndex = [];
        foreach ($this->pages as $page) {
            $this->slugIndex[$page->slug] = $page;
        }

        return $this->pages;
    }

    /**
     * Get the loaded pages (from DB or merged slug index).
     * Returns null if pages haven't been loaded yet.
     *
     * @return Page[]|null
     */
    public function getLoadedPages(): ?array
    {
        return [] !== $this->slugIndex ? array_values($this->slugIndex) : null;
    }

    /**
     * Get slugs of pages imported from .md files.
     *
     * @return string[]
     */
    public function getImportedSlugs(): array
    {
        return array_keys($this->pageList);
    }

    /**
     * Check if any pages were imported.
     */
    public function hasImportedPages(): bool
    {
        return [] !== $this->pageList;
    }

    /**
     * Reset import state for a new import cycle.
     */
    public function resetImport(): void
    {
        $this->pages = null;
        $this->slugIndex = [];
        $this->toAddAtTheEnd = [];
        $this->slugs = [];
        $this->pageList = [];
        $this->addedTranslationPairs = [];
        $this->importedCount = 0;
        $this->skippedCount = 0;
        $this->invalidPages = [];
        $this->undeclaredKeys = [];
        $this->missingRequired = [];
    }

    public function getImportedCount(): int
    {
        return $this->importedCount;
    }

    public function getSkippedCount(): int
    {
        return $this->skippedCount;
    }
}
