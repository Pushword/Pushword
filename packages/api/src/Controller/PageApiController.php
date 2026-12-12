<?php

declare(strict_types=1);

namespace Pushword\Api\Controller;

use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\Persistence\ManagerRegistry;
use Pushword\Api\Security\PageTokenAccess;
use Pushword\Api\Service\BodyPatcher;
use Pushword\Api\Service\BodyPatchException;
use Pushword\Api\Service\InvalidFrontmatterException;
use Pushword\Api\Service\PageFrontmatterMapper;
use Pushword\Api\Service\PageWriter;
use Pushword\Api\Service\VersionedRemoval;
use Pushword\Core\Collaboration\DraftExchange;
use Pushword\Core\Collaboration\LivePresence;
use Pushword\Core\Entity\ApiAccessToken;
use Pushword\Core\Entity\Page;
use Pushword\Core\Entity\ValueObject\PageRedirection;
use Pushword\Core\PropertySchema\PagePropertySchemaRegistry;
use Pushword\Core\Repository\PageRepository;
use Pushword\Core\Service\EditorialTimezone;
use Pushword\Core\Service\Markdown\MarkdownParser;
use Pushword\Core\Service\RevisionCalculator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_EDITOR')]
final class PageApiController extends AbstractApiController
{
    public function __construct(
        private readonly PageRepository $pageRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ManagerRegistry $doctrine,
        private readonly PageFrontmatterMapper $mapper,
        private readonly PageWriter $pageWriter,
        private readonly RevisionCalculator $revisions,
        private readonly MarkdownParser $markdownParser,
        private readonly BodyPatcher $bodyPatcher,
        private readonly PagePropertySchemaRegistry $schemaRegistry,
        private readonly EditorialTimezone $editorialTimezone,
        private readonly LivePresence $presence,
        private readonly DraftExchange $drafts,
        private readonly PageTokenAccess $tokenAccess,
        private readonly VersionedRemoval $removal,
        private readonly string $deleteStrategy = 'hard',
    ) {
    }

    #[Route('/api/pages/{id}/draft', name: 'pushword_api_page_draft', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function syncDraft(Page $page, Request $request): JsonResponse
    {
        $document = 'page:'.$page->id;

        return $this->presence->syncApi($document, $this->getApiUser(), fn (): JsonResponse => $this->drafts->page(
            $request,
            $page,
            buffer: $this->presence->hasBrowser($document),
        ));
    }

    #[Route('/api/page/search', name: 'pushword_api_page_search', methods: ['GET'])]
    public function search(Request $request): JsonResponse
    {
        $pagination = $this->paginationParams($request);

        $qb = $this->pageRepository->createQueryBuilder('p');
        $this->tokenAccess->restrictSearch($qb);

        if (null !== $request->query->get('host')) {
            $qb->andWhere('p.host = :host')->setParameter('host', $request->query->getString('host'));
        }

        if (null !== $request->query->get('locale')) {
            $qb->andWhere('p.locale = :locale')->setParameter('locale', $request->query->getString('locale'));
        }

        if (null !== $request->query->get('parentPage')) {
            $qb->leftJoin('p.parentPage', 'parent')
                ->andWhere('parent.slug = :parentSlug')
                ->setParameter('parentSlug', $request->query->getString('parentPage'));
        }

        if (null !== $request->query->get('held')) {
            $qb->andWhere($request->query->getBoolean('held')
                ? 'p.holdPublicationAt IS NOT NULL'
                : 'p.holdPublicationAt IS NULL');
        }

        if (null !== $request->query->get('q')) {
            $qb->andWhere('p.h1 LIKE :q OR p.slug LIKE :q OR p.title LIKE :q OR p.mainContent LIKE :q')
                ->setParameter('q', '%'.$request->query->getString('q').'%');
        }

        $tags = $request->query->all('tag');
        foreach ($tags as $i => $tag) {
            if (! \is_string($tag)) {
                continue;
            }

            $qb->andWhere('JSON_TEXT(p.tags) LIKE :tag'.$i)->setParameter('tag'.$i, '%'.$tag.'%');
        }

        $totalQb = clone $qb;
        $total = (int) $totalQb->select('COUNT(p.id)')->getQuery()->getSingleScalarResult();

        $qb->orderBy('p.updatedAt', 'DESC')
            ->setFirstResult($pagination['offset'])
            ->setMaxResults($pagination['perPage']);

        /** @var list<Page> $items */
        $items = $qb->getQuery()->getResult();
        $payload = array_map($this->mapper->summary(...), $items);

        return $this->respond($this->paginated($payload, $total, $pagination['page'], $pagination['perPage']));
    }

    #[Route('/api/page/preview', name: 'pushword_api_page_preview', methods: ['POST'])]
    public function preview(Request $request): JsonResponse
    {
        $data = $this->decodeJson($request);
        $host = \is_string($data['host'] ?? null) ? $data['host'] : '';
        $slug = \is_string($data['slug'] ?? null) ? $data['slug'] : 'preview';
        $frontmatter = $this->extractFrontmatter($data);
        $body = \is_string($data['body'] ?? null) ? $data['body'] : '';

        $page = $this->mapper->buildTransient($host, $slug, $frontmatter, $body);

        return $this->respond([
            'host' => $page->host,
            'slug' => $page->slug,
            'html' => $this->markdownParser->transform($page->mainContent),
            'frontmatter' => $this->mapper->toArray($page)['frontmatter'],
        ]);
    }

    #[Route('/api/page/{host}', name: 'pushword_api_page_create', methods: ['POST'])]
    public function create(string $host, Request $request): JsonResponse
    {
        $data = $this->decodeJson($request);
        $frontmatter = $this->extractFrontmatter($data);
        $body = \is_string($data['body'] ?? null) ? $data['body'] : null;

        $this->tokenAccess->assertWrite(null, $frontmatter, $body);
        if ($this->tokenAccess->scoped() instanceof ApiAccessToken) {
            $frontmatter += ['publishedAt' => 'draft'];
        }

        $slug = \is_string($frontmatter['slug'] ?? null) ? $frontmatter['slug'] : null;
        if (null === $slug || '' === $slug) {
            return $this->badRequest('Missing slug in frontmatter');
        }

        if (null !== $this->pageRepository->findOneBy(['host' => $host, 'slug' => Page::normalizeSlug($slug)])) {
            return $this->respond(['error' => 'Page already exists'], Response::HTTP_CONFLICT);
        }

        $page = new Page();
        $page->slug = $slug;
        // Set before applying: same-host references (parentPage, variantOf,
        // translations) are resolved against $page->host.
        $page->host = $host;

        try {
            $violations = $this->pageWriter->create($page, $frontmatter, $body, $this->getApiUser());
        } catch (InvalidFrontmatterException $invalidFrontmatterException) {
            return $this->invalidFrontmatter($invalidFrontmatterException);
        }

        if (\count($violations) > 0) {
            return $this->validationErrors($violations);
        }

        // Echo the slug: it is not in the create URL and may have been normalized.
        return $this->writeResponse(
            $request,
            ['slug' => $page->slug] + $this->buildMinimalPayload($page),
            fn (): array => $this->buildPagePayload($page) + $this->scheduledNotice($page),
            $this->revisions->compute($page),
            Response::HTTP_CREATED,
        );
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function extractFrontmatter(array $data): array
    {
        if (! \is_array($data['frontmatter'] ?? null)) {
            return [];
        }

        /** @var array<string, mixed> $frontmatter */
        $frontmatter = $data['frontmatter'];

        return $frontmatter;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<array<string, mixed>>
     */
    private function extractEdits(array $data): array
    {
        if (! \is_array($data['edits'] ?? null)) {
            return [];
        }

        $edits = [];
        foreach ($data['edits'] as $edit) {
            if (\is_array($edit)) {
                /** @var array<string, mixed> $edit */
                $edits[] = $edit;
            }
        }

        return $edits;
    }

    #[Route('/api/page/{host}/{slug}', name: 'pushword_api_page_item', requirements: ['slug' => Requirement::CATCH_ALL], methods: ['GET', 'PUT', 'PATCH', 'DELETE'])]
    public function item(string $host, string $slug, Request $request): JsonResponse
    {
        $page = $this->findPage($host, $slug);
        if (! $page instanceof Page) {
            return $this->notFound('Page not found');
        }

        return match ($request->getMethod()) {
            'GET', 'HEAD' => $this->doGet($page, $request),
            'PUT' => $this->presence->guardPageWrite($request, $page, fn (): JsonResponse => $this->doUpdate($page, $request)),
            'PATCH' => $this->doPatch($page, $request),
            'DELETE' => $this->doDelete($page, $request),
            default => $this->respond(['error' => 'Method not allowed'], Response::HTTP_METHOD_NOT_ALLOWED),
        };
    }

    private function doGet(Page $page, Request $request): JsonResponse
    {
        $this->tokenAccess->assertRead($page);
        if ('editing' === $request->query->get('return')) {
            return $this->respond([
                'id' => $page->id,
                'collaborative' => $this->presence->isActive('page:'.$page->id),
            ], headers: ['Cache-Control' => 'private, no-store']);
        }

        return $this->respond($this->buildPagePayload($page), Response::HTTP_OK, ['ETag' => $this->revisions->compute($page)]);
    }

    private function doUpdate(Page $page, Request $request): JsonResponse
    {
        $conflict = $this->checkIfMatch($request, $this->revisions->compute($page), fn (): array => $this->buildPagePayload($page));
        if ($conflict instanceof JsonResponse) {
            return $conflict;
        }

        $data = $this->decodeJson($request);
        $frontmatter = $this->extractFrontmatter($data);
        $body = \is_string($data['body'] ?? null) ? $data['body'] : null;

        return $this->applyAndRespond($page, $frontmatter, $body, $request);
    }

    private function doPatch(Page $page, Request $request): JsonResponse
    {
        $data = $this->decodeJson($request);
        $frontmatter = $this->extractFrontmatter($data);
        $edits = $this->extractEdits($data);

        $precondition = fn (): ?JsonResponse => $this->checkIfMatch($request, $this->revisions->compute($page), fn (): array => $this->buildPagePayload($page));

        try {
            if ([] === $frontmatter && [] !== $edits) {
                if ($this->presence->hasBrowser('page:'.$page->id)) {
                    return $this->respond(['error' => 'collaboration_active', 'id' => $page->id], Response::HTTP_LOCKED);
                }

                $failure = $this->drafts->patchPage(
                    $page,
                    fn (): array|JsonResponse => $precondition() ?? $this->bodyPatcher->prepare($page->mainContent, $edits),
                    function (string $body) use ($page): ?JsonResponse {
                        $this->tokenAccess->assertWrite($page, [], $body);
                        $violations = $this->pageWriter->prepareUpdate($page, [], $body, $this->getApiUser());

                        return 0 === \count($violations) ? null : $this->validationErrors($violations);
                    },
                );

                return $failure ?? $this->pageUpdated($page, $request);
            }

            return $this->presence->guardPageWrite($request, $page, function () use ($page, $request, $precondition, $frontmatter, $edits): JsonResponse {
                $failure = $precondition();
                if ($failure instanceof JsonResponse) {
                    return $failure;
                }

                if ([] === $frontmatter) {
                    return $this->badRequest('Provide at least one of: edits, frontmatter');
                }

                $body = [] === $edits ? null : $this->bodyPatcher->apply($page->mainContent, $edits);

                return $this->applyAndRespond($page, $frontmatter, $body, $request);
            });
        } catch (BodyPatchException $bodyPatchException) {
            return $this->respond([
                'error' => 'patch_failed',
                'edit' => [
                    'index' => $bodyPatchException->index,
                    'reason' => $bodyPatchException->reason,
                    'matches' => $bodyPatchException->matches,
                ],
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (OptimisticLockException) {
            return $this->pageWriteConflict($page, $request);
        }
    }

    /**
     * Shared tail of PUT and PATCH: merge frontmatter + body, validate, persist
     * and return the token-efficient write response.
     *
     * @param array<string, mixed> $frontmatter
     */
    private function applyAndRespond(Page $page, array $frontmatter, ?string $body, Request $request): JsonResponse
    {
        $this->tokenAccess->assertWrite($page, $frontmatter, $body);

        try {
            $violations = $this->pageWriter->update($page, $frontmatter, $body, $this->getApiUser());
        } catch (InvalidFrontmatterException $invalidFrontmatterException) {
            return $this->invalidFrontmatter($invalidFrontmatterException);
        } catch (OptimisticLockException) {
            return $this->pageWriteConflict($page, $request);
        }

        if (\count($violations) > 0) {
            return $this->validationErrors($violations);
        }

        return $this->pageUpdated($page, $request);
    }

    private function pageWriteConflict(Page $page, Request $request): JsonResponse
    {
        $current = $this->doctrine->resetManager()->find($page::class, $page->id);
        if (! $current instanceof Page) {
            return $this->notFound('Page not found');
        }

        return $this->revisionConflict($request, $this->revisions->compute($current), $this->buildPagePayload($current));
    }

    private function pageUpdated(Page $page, Request $request): JsonResponse
    {
        return $this->writeResponse(
            $request,
            $this->buildMinimalPayload($page),
            fn (): array => $this->buildPagePayload($page) + $this->scheduledNotice($page),
            $this->revisions->compute($page),
        );
    }

    /**
     * Deleting a page never leaves an orphan URL behind: the caller must say where the
     * slug goes next (`redirectTo`, in the JSON body or as a query parameter).
     *
     * When the target is an internal page able to own the old path, the row really goes
     * away and the destination gains a `redirectFrom` entry. Otherwise — external target,
     * unknown target, or soft strategy — the slug survives as a redirect-only page.
     */
    private function doDelete(Page $page, Request $request): JsonResponse
    {
        $conflict = $this->checkIfMatch($request, $this->revisions->compute($page), fn (): array => $this->buildPagePayload($page));
        if ($conflict instanceof JsonResponse) {
            return $conflict;
        }

        $data = $this->decodeJson($request);
        $target = trim(\is_string($data['redirectTo'] ?? null) ? $data['redirectTo'] : $request->query->getString('redirectTo'));
        $code = \is_int($data['code'] ?? null) ? $data['code'] : $request->query->getInt('code', 301);

        if ('' === $target) {
            return $this->badRequest('Missing redirectTo: deleting a page requires a redirection target');
        }

        if (! str_starts_with($target, '/') && false === filter_var($target, \FILTER_VALIDATE_URL)) {
            return $this->badRequest('redirectTo must be an absolute URL or an internal path starting with /');
        }

        if ($code < 300 || $code > 399) {
            return $this->badRequest('code must be an HTTP redirection status (300-399)');
        }

        $internalSlug = str_starts_with($target, '/') ? Page::normalizeSlug($target) : null;
        if ($internalSlug === $page->slug) {
            return $this->badRequest('redirectTo targets the page being deleted');
        }

        $destination = null !== $internalSlug ? $this->findPage($page->host, $internalSlug) : null;

        // A dangling or chained target cannot own the old path (cf. RedirectFromResolver).
        try {
            if ('hard' === $this->deleteStrategy && $destination instanceof Page && ! $destination->hasRedirection()) {
                $destination->addRedirectFrom($page->slug, $code);
                $this->removal->remove($page, $page->writeVersion);
            } else {
                $page->mainContent = new PageRedirection($target, $code)->toContent();
                $page->editedBy = $this->getApiUser();

                if ('hard' !== $this->deleteStrategy) {
                    $page->publishedAt = null;
                }

                $this->entityManager->flush();
            }
        } catch (OptimisticLockException) {
            return $this->pageWriteConflict($page, $request);
        }

        return $this->noContent();
    }

    private function findPage(string $host, string $slug): ?Page
    {
        return $this->pageRepository->findOneBy([
            'host' => $host,
            'slug' => Page::normalizeSlug($slug),
        ]);
    }

    /**
     * Minimal write-response body: only what the client cannot already derive.
     * The host and slug are part of the request URL, so they are omitted — just
     * the new revision (for the next If-Match) and the server-set timestamp.
     *
     * @return array<string, mixed>
     */
    private function buildMinimalPayload(Page $page): array
    {
        return [
            'revision' => $this->revisions->compute($page),
            'updatedAt' => $page->updatedAt?->format(DateTimeInterface::ATOM),
        ] + $this->scheduledNotice($page) + $this->schemaWarnings($page);
    }

    /**
     * A write that dates the page in the future leaves it offline until then: say so,
     * on the editors' clock, so it cannot pass for a publication.
     *
     * @return array{}|array{scheduled: true, publishedAt: string}
     */
    private function scheduledNotice(Page $page): array
    {
        if (! $page->publishedAt instanceof DateTimeInterface || $page->isPublished()) {
            return [];
        }

        return [
            'scheduled' => true,
            'publishedAt' => $this->editorialTimezone->format($page->publishedAt, DateTimeInterface::ATOM),
        ];
    }

    /**
     * Same informational findings the flat import reports, per write: keys the
     * host's schema does not know and declared-required keys the page lacks.
     * Never blocks — the key is simply absent when there is nothing to say.
     *
     * @return array{}|array{warnings: array<string, list<string>>}
     */
    private function schemaWarnings(Page $page): array
    {
        $warnings = array_filter($this->schemaRegistry->complianceFor($page));

        return [] === $warnings ? [] : ['warnings' => $warnings];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPagePayload(Page $page): array
    {
        $shape = $this->mapper->toArray($page);

        return [
            'host' => $page->host,
            'slug' => $page->slug,
            'revision' => $this->revisions->compute($page),
            'frontmatter' => $this->tokenAccess->filterFrontmatter($shape['frontmatter']),
            'body' => $shape['body'],
            'updatedBy' => $page->editedBy?->email,
            'updatedAt' => $page->updatedAt?->format(DateTimeInterface::ATOM),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function describe(): array
    {
        $pageSchema = [
            'type' => 'object',
            'properties' => [
                'host' => ['type' => 'string'],
                'slug' => ['type' => 'string'],
                'revision' => ['type' => 'string', 'description' => 'Opaque ETag value'],
                'frontmatter' => [
                    'type' => 'object',
                    'description' => 'Page metadata mirroring the flat-file YAML frontmatter',
                    'additionalProperties' => true,
                ],
                'body' => ['type' => 'string', 'description' => 'Page mainContent (Markdown)'],
                'updatedBy' => ['type' => 'string', 'nullable' => true],
                'updatedAt' => ['type' => 'string', 'format' => 'date-time'],
                'scheduled' => [
                    'type' => 'boolean',
                    'description' => 'Only on write responses, only when publishedAt is in the future: the page stays offline until then. publishedAt then comes along in the editorial timezone.',
                ],
                'warnings' => [
                    'type' => 'object',
                    'description' => 'Only on write responses, only when non-empty: undeclared (custom property keys the host schema does not know) and missingRequired (declared-required keys the page lacks). Informational — the write succeeded. See x-pushword-page-properties for the schema.',
                    'properties' => [
                        'undeclared' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'missingRequired' => ['type' => 'array', 'items' => ['type' => 'string']],
                    ],
                ],
            ],
        ];

        $writeBody = [
            'application/json' => ['schema' => [
                'type' => 'object',
                'properties' => [
                    'frontmatter' => ['type' => 'object', 'additionalProperties' => true],
                    'body' => ['type' => 'string'],
                ],
            ]],
        ];

        $patchBody = [
            'application/json' => ['schema' => ['$ref' => '#/components/schemas/PagePatch']],
        ];

        // Opt out of the token-efficient minimal write response.
        $returnParam = [
            'name' => 'return',
            'in' => 'query',
            'schema' => ['type' => 'string', 'enum' => ['minimal', 'full'], 'default' => 'minimal'],
            'description' => 'Write responses return {revision, updatedAt} by default (create also echoes the normalized slug, a future publishedAt adds scheduled: true and publishedAt); use `full` for the complete Page payload.',
        ];
        $respectCollaboration = [
            'name' => LivePresence::RESPECT_COLLABORATION,
            'in' => 'header',
            'schema' => ['type' => 'string', 'enum' => ['0', '1'], 'default' => '1'],
            'description' => 'By default, classic saves are refused during a shared editing session. Set 0 only to allow a classic save that may end the session.',
        ];
        $editingSchema = [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'collaborative' => ['type' => 'boolean'],
            ],
            'required' => ['id', 'collaborative'],
        ];

        return [
            'paths' => [
                '/api/page/search' => [
                    'get' => [
                        'summary' => 'Search pages',
                        'parameters' => [
                            ['name' => 'host', 'in' => 'query', 'schema' => ['type' => 'string']],
                            ['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string']],
                            ['name' => 'locale', 'in' => 'query', 'schema' => ['type' => 'string']],
                            ['name' => 'parentPage', 'in' => 'query', 'schema' => ['type' => 'string']],
                            ['name' => 'held', 'in' => 'query', 'schema' => ['type' => 'boolean'], 'description' => 'true: only pages with publication held; false: only released pages'],
                            ['name' => 'tag', 'in' => 'query', 'schema' => ['type' => 'array', 'items' => ['type' => 'string']]],
                            ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']],
                            ['name' => 'per_page', 'in' => 'query', 'schema' => ['type' => 'integer']],
                        ],
                        'responses' => ['200' => ['description' => 'Paginated search results']],
                    ],
                ],
                '/api/page/preview' => [
                    'post' => [
                        'summary' => 'Render Markdown body without persisting',
                        'requestBody' => ['content' => $writeBody],
                        'responses' => ['200' => ['description' => 'Rendered HTML + frontmatter echo']],
                    ],
                ],
                '/api/page/{host}' => [
                    'parameters' => [['name' => 'host', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
                    'post' => [
                        'summary' => 'Create a page',
                        'parameters' => [$returnParam],
                        'requestBody' => ['content' => $writeBody],
                        'responses' => [
                            '201' => ['description' => 'Created (minimal write response by default, full Page with ?return=full)'],
                            '409' => ['description' => 'Slug already exists'],
                            '422' => ['description' => 'Validation error'],
                        ],
                    ],
                ],
                '/api/page/{host}/{slug}' => [
                    'parameters' => [
                        ['name' => 'host', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                        ['name' => 'slug', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                    ],
                    'get' => [
                        'summary' => 'Get a page',
                        'parameters' => [
                            ['name' => 'return', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['editing']], 'description' => 'Return just the page ID and current collaborative presence.'],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Page or live editing status', 'content' => ['application/json' => [
                                'schema' => ['anyOf' => [['$ref' => '#/components/schemas/Page'], $editingSchema]],
                            ]]],
                            '404' => ['description' => 'Not found'],
                        ],
                    ],
                    'put' => [
                        'summary' => 'Replace a page body/frontmatter (optimistic concurrency)',
                        'parameters' => [
                            ['name' => 'If-Match', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string']],
                            $returnParam,
                            $respectCollaboration,
                        ],
                        'requestBody' => ['content' => $writeBody],
                        'responses' => [
                            '200' => ['description' => 'Updated (minimal write response by default, full Page with ?return=full)'],
                            '409' => ['description' => 'Revision mismatch, includes fresh page'],
                            '422' => ['description' => 'Validation error'],
                            '423' => ['description' => 'Collaborative editing is active. Apply Markdown changes via POST /api/pages/{id}/draft.'],
                            '428' => ['description' => 'Missing If-Match header'],
                        ],
                    ],
                    'patch' => [
                        'summary' => 'Edit Markdown, including during co-editing, or merge frontmatter',
                        'description' => 'Send only edits to apply anchored find/replace through the shared draft. A request with frontmatter is refused during active co-editing.',
                        'parameters' => [
                            ['name' => 'If-Match', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string']],
                            $returnParam,
                            $respectCollaboration,
                        ],
                        'requestBody' => ['content' => $patchBody],
                        'responses' => [
                            '200' => ['description' => 'Patched (minimal write response by default, full Page with ?return=full)'],
                            '400' => ['description' => 'Neither edits nor frontmatter provided'],
                            '409' => ['description' => 'Revision mismatch, includes fresh page'],
                            '413' => ['description' => 'Updated shared draft exceeds the size limit'],
                            '422' => ['description' => 'patch_failed (find not_found/ambiguous) or validation error'],
                            '423' => ['description' => 'Collaborative editing is active. Send Markdown edits without frontmatter.'],
                            '428' => ['description' => 'Missing If-Match header'],
                            '503' => ['description' => 'The shared draft is temporarily unavailable'],
                        ],
                    ],
                    'delete' => [
                        'summary' => 'Delete a page (soft/hard via config) — a redirection target is required',
                        'parameters' => [['name' => 'If-Match', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string']]],
                        'requestBody' => [
                            'required' => true,
                            'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/PageDelete']]],
                        ],
                        'responses' => [
                            '204' => ['description' => 'Deleted, the slug now redirects to redirectTo'],
                            '400' => ['description' => 'Missing or invalid redirectTo/code'],
                            '409' => ['description' => 'Revision mismatch, includes fresh page'],
                            '428' => ['description' => 'Missing If-Match header'],
                        ],
                    ],
                ],
            ],
            'components' => [
                'schemas' => [
                    'Page' => $pageSchema,
                    'PageEdit' => [
                        'type' => 'object',
                        'description' => 'A single anchored find/replace edit applied to the Markdown body.',
                        'required' => ['find', 'replace'],
                        'properties' => [
                            'find' => ['type' => 'string', 'description' => 'Exact text to locate; must match once unless replaceAll is true'],
                            'replace' => ['type' => 'string'],
                            'replaceAll' => ['type' => 'boolean', 'default' => false],
                        ],
                    ],
                    'PageDelete' => [
                        'type' => 'object',
                        'description' => 'Where the deleted URL goes next. Both fields are also accepted as query parameters.',
                        'required' => ['redirectTo'],
                        'properties' => [
                            'redirectTo' => ['type' => 'string', 'description' => 'Internal path (/new-slug) or absolute URL'],
                            'code' => ['type' => 'integer', 'default' => 301, 'description' => 'HTTP redirection status (300-399)'],
                        ],
                    ],
                    'PagePatch' => [
                        'type' => 'object',
                        'description' => 'Partial update: at least one of edits or frontmatter is required.',
                        'properties' => [
                            'edits' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/PageEdit']],
                            'frontmatter' => ['type' => 'object', 'additionalProperties' => true],
                        ],
                    ],
                ],
            ],
        ];
    }
}
