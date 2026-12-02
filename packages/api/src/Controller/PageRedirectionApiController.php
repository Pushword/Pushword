<?php

declare(strict_types=1);

namespace Pushword\Api\Controller;

use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\Persistence\ManagerRegistry;
use Pushword\Api\Service\VersionedRemoval;
use Pushword\Core\Entity\Page;
use Pushword\Core\Entity\ValueObject\PageRedirection;
use Pushword\Core\Repository\PageRepository;
use Pushword\Core\Service\RevisionCalculator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_EDITOR')]
final class PageRedirectionApiController extends AbstractApiController
{
    public function __construct(
        private readonly PageRepository $pageRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly RevisionCalculator $revisions,
        private readonly VersionedRemoval $removal,
        private readonly ManagerRegistry $doctrine,
    ) {
    }

    #[Route('/api/redirection', name: 'pushword_api_redirection_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $pagination = $this->paginationParams($request);

        $qb = $this->pageRepository->createQueryBuilder('p')
            ->where('p.mainContent LIKE :prefix')
            ->setParameter('prefix', 'Location:%');

        if (null !== $request->query->get('host')) {
            $qb->andWhere('p.host = :host')->setParameter('host', $request->query->getString('host'));
        }

        $total = (int) (clone $qb)->select('COUNT(p.id)')->getQuery()->getSingleScalarResult();

        $qb->orderBy('p.updatedAt', 'DESC')
            ->setFirstResult($pagination['offset'])
            ->setMaxResults($pagination['perPage']);

        /** @var list<Page> $items */
        $items = $qb->getQuery()->getResult();
        $payload = array_values(array_filter(
            array_map($this->toArray(...), $items),
            static fn (?array $row): bool => null !== $row,
        ));

        return $this->respond($this->paginated($payload, $total, $pagination['page'], $pagination['perPage']));
    }

    #[Route('/api/redirection/{host}', name: 'pushword_api_redirection_create', methods: ['POST'])]
    public function create(string $host, Request $request): JsonResponse
    {
        $data = $this->decodeJson($request);
        $slug = \is_string($data['slug'] ?? null) ? $data['slug'] : null;
        $target = \is_string($data['redirectTo'] ?? null) ? $data['redirectTo'] : null;
        $code = \is_int($data['code'] ?? null) ? $data['code'] : 301;

        if (null === $slug || '' === $slug || null === $target || '' === $target) {
            return $this->badRequest('Missing slug or redirectTo');
        }

        if (null !== $this->pageRepository->findOneBy(['host' => $host, 'slug' => Page::normalizeSlug($slug)])) {
            return $this->respond(['error' => 'Slug already exists'], Response::HTTP_CONFLICT);
        }

        $page = new Page();
        $page->host = $host;
        $page->slug = $slug;
        $page->mainContent = new PageRedirection($target, $code)->toContent();
        $page->editedBy = $this->getApiUser();
        $page->createdBy = $this->getApiUser();

        $this->entityManager->persist($page);
        $this->entityManager->flush();

        return $this->redirectionResponse($page, Response::HTTP_CREATED);
    }

    #[Route('/api/redirection/{host}/{slug}', name: 'pushword_api_redirection_item', requirements: ['slug' => Requirement::CATCH_ALL], methods: ['GET', 'PUT', 'DELETE'])]
    public function item(string $host, string $slug, Request $request): JsonResponse
    {
        $page = $this->pageRepository->findOneBy(['host' => $host, 'slug' => Page::normalizeSlug($slug)]);
        if (null === $page || ! PageRedirection::fromContent($page->mainContent) instanceof PageRedirection) {
            return $this->notFound('Redirection not found');
        }

        if ($request->isMethodSafe()) {
            return $this->redirectionResponse($page);
        }

        $conflict = $this->checkIfMatch(
            $request,
            $this->revisions->compute($page),
            fn (): array => $this->toArray($page) ?? [],
        );
        if ($conflict instanceof JsonResponse) {
            return $conflict;
        }

        try {
            return $request->isMethod(Request::METHOD_DELETE) ? $this->doDelete($page) : $this->doUpdate($page, $request);
        } catch (OptimisticLockException) {
            $current = $this->doctrine->resetManager()->find($page::class, $page->id);
            if (! $current instanceof Page || null === ($payload = $this->toArray($current))) {
                return $this->notFound('Redirection not found');
            }

            return $this->revisionConflict($request, $this->revisions->compute($current), $payload);
        }
    }

    private function doUpdate(Page $page, Request $request): JsonResponse
    {
        $data = $this->decodeJson($request);
        $target = \is_string($data['redirectTo'] ?? null) ? $data['redirectTo'] : null;
        $code = \is_int($data['code'] ?? null) ? $data['code'] : 301;
        if (null === $target || '' === $target) {
            return $this->badRequest('Missing redirectTo');
        }

        $page->mainContent = new PageRedirection($target, $code)->toContent();
        $page->editedBy = $this->getApiUser();

        $this->entityManager->flush();

        return $this->redirectionResponse($page);
    }

    private function doDelete(Page $page): JsonResponse
    {
        $this->removal->remove($page, $page->writeVersion);

        return $this->noContent();
    }

    private function redirectionResponse(Page $page, int $status = Response::HTTP_OK): JsonResponse
    {
        return $this->respond($this->toArray($page), $status, ['ETag' => $this->revisions->compute($page)]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function toArray(Page $page): ?array
    {
        $redirection = PageRedirection::fromContent($page->mainContent);
        if (! $redirection instanceof PageRedirection) {
            return null;
        }

        return [
            'host' => $page->host,
            'slug' => $page->slug,
            'redirectTo' => $redirection->url,
            'code' => $redirection->code,
            'revision' => $this->revisions->compute($page),
            'updatedAt' => $page->updatedAt?->format(DateTimeInterface::ATOM),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function describe(): array
    {
        $writeParameters = [['name' => 'If-Match', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string']]];
        $writeConflicts = [
            '409' => ['description' => 'Revision mismatch, includes the current redirection'],
            '428' => ['description' => 'Missing If-Match header'],
        ];
        $schema = [
            'type' => 'object',
            'properties' => [
                'host' => ['type' => 'string'],
                'slug' => ['type' => 'string'],
                'redirectTo' => ['type' => 'string'],
                'code' => ['type' => 'integer', 'example' => 301],
                'revision' => ['type' => 'string'],
                'updatedAt' => ['type' => 'string', 'format' => 'date-time'],
            ],
        ];

        return [
            'paths' => [
                '/api/redirection' => [
                    'get' => ['summary' => 'List redirections', 'responses' => ['200' => ['description' => 'OK']]],
                ],
                '/api/redirection/{host}' => [
                    'post' => [
                        'summary' => 'Create a redirection',
                        'parameters' => [['name' => 'host', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
                        'requestBody' => ['content' => ['application/json' => ['schema' => [
                            'type' => 'object',
                            'properties' => [
                                'slug' => ['type' => 'string'],
                                'redirectTo' => ['type' => 'string'],
                                'code' => ['type' => 'integer'],
                            ],
                            'required' => ['slug', 'redirectTo'],
                        ]]]],
                        'responses' => ['201' => ['description' => 'Created'], '409' => ['description' => 'Slug already exists']],
                    ],
                ],
                '/api/redirection/{host}/{slug}' => [
                    'parameters' => [
                        ['name' => 'host', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                        ['name' => 'slug', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                    ],
                    'get' => ['summary' => 'Get redirection', 'responses' => ['200' => ['description' => 'OK'], '404' => ['description' => 'Not found']]],
                    'put' => [
                        'summary' => 'Update redirection',
                        'parameters' => $writeParameters,
                        'responses' => ['200' => ['description' => 'OK']] + $writeConflicts,
                    ],
                    'delete' => [
                        'summary' => 'Delete redirection',
                        'parameters' => $writeParameters,
                        'responses' => ['204' => ['description' => 'Deleted']] + $writeConflicts,
                    ],
                ],
            ],
            'components' => ['schemas' => ['Redirection' => $schema]],
        ];
    }
}
