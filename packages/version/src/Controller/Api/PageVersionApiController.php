<?php

declare(strict_types=1);

namespace Pushword\Version\Controller\Api;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\Persistence\ManagerRegistry;
use Pushword\Api\Controller\AbstractApiController;
use Pushword\Core\Collaboration\LivePresence;
use Pushword\Core\Entity\Page;
use Pushword\Core\Service\RevisionCalculator;
use Pushword\Version\Repository\VersionLogRepository;
use Pushword\Version\Versionner;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_EDITOR')]
final class PageVersionApiController extends AbstractApiController
{
    public function __construct(
        private readonly Versionner $versionner,
        private readonly VersionLogRepository $logs,
        private readonly RevisionCalculator $revisions,
        private readonly LivePresence $presence,
        private readonly ManagerRegistry $doctrine,
    ) {
    }

    #[Route('/api/pages/{id}/versions', name: 'pushword_api_page_versions', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function list(Page $page, Request $request): JsonResponse
    {
        $id = (int) $page->id;
        $versions = $this->versionner->getVersions('page', $id);
        rsort($versions);

        $pagination = $this->paginationParams($request);
        $current = $this->versionner->currentVersion('page', $page);
        $actions = $this->logs->actionsOf('page', $id);
        $items = [];
        foreach (\array_slice($versions, $pagination['offset'], $pagination['perPage']) as $version) {
            $metadata = $this->versionner->metadataOf('page', $id, $version);
            $source = $metadata['restoredFrom'] ?? null;
            $items[] = [
                'version' => $version,
                'savedAt' => $this->savedAt($version),
                'editor' => $metadata['editedBy']['username'] ?? null,
                'action' => $actions[$version] ?? null,
                'editMessage' => $metadata['editMessage'] ?? '',
                'current' => $version === $current,
                'restoredFrom' => null === $source ? null : ['version' => $source, 'savedAt' => $this->savedAt($source)],
            ];
        }

        return $this->respond(
            $this->paginated($items, \count($versions), $pagination['page'], $pagination['perPage']),
            headers: ['ETag' => $this->revisions->compute($page)],
        );
    }

    #[Route('/api/pages/{id}/versions/{version}/restore', name: 'pushword_api_page_version_restore', requirements: ['id' => '\d+', 'version' => '[0-9a-f]+(?:_[0-9a-f]+)?'], methods: ['POST'])]
    public function restore(Page $page, string $version, Request $request): JsonResponse
    {
        if (! $this->versionner->hasVersion('page', (int) $page->id, $version)) {
            return $this->notFound('Version not found');
        }

        return $this->presence->guardPageWrite($request, $page, fn (): JsonResponse => $this->doRestore($page, $version, $request));
    }

    private function doRestore(Page $page, string $version, Request $request): JsonResponse
    {
        $conflict = $this->checkIfMatch($request, $this->revisions->compute($page), fn (): array => $this->state($page));
        if ($conflict instanceof JsonResponse) {
            return $conflict;
        }

        $id = $page->id;

        try {
            $this->versionner->loadVersion('page', (string) $id, $version, $this->getApiUser()->getUserIdentifier());
        } catch (OptimisticLockException) {
            $current = $this->doctrine->resetManager()->find($page::class, $id);

            return $current instanceof Page
                ? $this->revisionConflict($request, $this->revisions->compute($current), $this->state($current))
                : $this->notFound('Page not found');
        } catch (UniqueConstraintViolationException) {
            return $this->respond(['error' => 'Slug already exists'], Response::HTTP_CONFLICT);
        }

        return $this->respond($this->state($page), headers: ['ETag' => $this->revisions->compute($page)]);
    }

    /** @return array{revision: string, version: ?string, updatedAt: ?string} */
    private function state(Page $page): array
    {
        return [
            'revision' => $this->revisions->compute($page),
            'version' => $this->versionner->currentVersion('page', $page),
            'updatedAt' => $page->updatedAt?->format(DateTimeInterface::ATOM),
        ];
    }

    private function savedAt(string $version): ?string
    {
        $timestamp = $this->versionner->timestampOf($version);

        return null === $timestamp ? null : new DateTimeImmutable()->setTimestamp($timestamp)->format(DateTimeInterface::ATOM);
    }

    /** @return array<string, mixed> */
    public static function describe(): array
    {
        $id = ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']];

        return [
            'paths' => [
                '/api/pages/{id}/versions' => [
                    'parameters' => [$id],
                    'get' => [
                        'summary' => 'List the saved versions of a page, newest first',
                        'parameters' => [
                            ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer', 'default' => 1]],
                            ['name' => 'per_page', 'in' => 'query', 'schema' => ['type' => 'integer', 'default' => 25, 'maximum' => 100]],
                        ],
                        'responses' => ['200' => ['description' => 'Paginated versions. The ETag is the revision a restoration expects.']],
                    ],
                ],
                '/api/pages/{id}/versions/{version}/restore' => [
                    'parameters' => [$id, ['name' => 'version', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
                    'post' => [
                        'summary' => 'Go back to a version, publication included. Writes a new version on top of the history',
                        'parameters' => [['name' => 'If-Match', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string']]],
                        'responses' => [
                            '200' => ['description' => 'The new revision and version'],
                            '404' => ['description' => 'Unknown page or version'],
                            '409' => ['description' => 'Revision mismatch, or the slug of this version is taken'],
                            '423' => ['description' => 'The page is being co-edited'],
                            '428' => ['description' => 'Missing If-Match header'],
                        ],
                    ],
                ],
            ],
        ];
    }
}
