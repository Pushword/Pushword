<?php

declare(strict_types=1);

namespace Pushword\Conversation\Controller\Api;

use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\Persistence\ManagerRegistry;
use Pushword\Api\Controller\AbstractApiController;
use Pushword\Conversation\Entity\Review;
use Pushword\Conversation\Repository\ReviewRepository;
use Pushword\Core\Service\EditorialTimezone;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[IsGranted('ROLE_EDITOR')]
final class ReviewApiController extends AbstractApiController
{
    use PublishedAtPayloadTrait;

    public function __construct(
        private readonly ReviewRepository $reviewRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ValidatorInterface $validator,
        private readonly ManagerRegistry $doctrine,
        private readonly EditorialTimezone $editorialTimezone,
    ) {
    }

    #[Route('/api/review', name: 'pushword_api_review_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $pagination = $this->paginationParams($request);
        $qb = $this->reviewRepository->createQueryBuilder('r')
            ->andWhere('r.deletedAt IS NULL');

        if (null !== $request->query->get('host')) {
            $qb->andWhere('r.host = :host')->setParameter('host', $request->query->getString('host'));
        }

        $total = (int) (clone $qb)->select('COUNT(r.id)')->getQuery()->getSingleScalarResult();
        $qb->orderBy('r.createdAt', 'DESC')
            ->setFirstResult($pagination['offset'])
            ->setMaxResults($pagination['perPage']);

        /** @var list<Review> $rows */
        $rows = $qb->getQuery()->getResult();
        $items = array_map($this->toArray(...), $rows);

        return $this->respond($this->paginated($items, $total, $pagination['page'], $pagination['perPage']));
    }

    #[Route('/api/review', name: 'pushword_api_review_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $data = $this->decodeJson($request);
        $review = new Review();
        $violations = $this->apply($review, $data);
        $violations->addAll($this->validator->validate($review));
        if (\count($violations) > 0) {
            return $this->validationErrors($violations);
        }

        $this->entityManager->persist($review);
        $this->entityManager->flush();

        return $this->reviewResponse($review, Response::HTTP_CREATED);
    }

    #[Route('/api/review/{id}', name: 'pushword_api_review_item', requirements: ['id' => '\d+'], methods: ['GET', 'PATCH', 'DELETE'])]
    public function item(int $id, Request $request): JsonResponse
    {
        $review = $this->reviewRepository->find($id);
        // A tombstoned review is gone as far as the API contract goes.
        if (! $review instanceof Review || $review->deletedAt instanceof DateTimeInterface) {
            return $this->notFound('Review not found');
        }

        if ($request->isMethodSafe()) {
            return $this->reviewResponse($review);
        }

        $conflict = $this->checkIfMatch($request, $review->revision(), fn (): array => $this->toArray($review));
        if ($conflict instanceof JsonResponse) {
            return $conflict;
        }

        try {
            return $request->isMethod(Request::METHOD_DELETE) ? $this->doDelete($review) : $this->doUpdate($review, $request);
        } catch (OptimisticLockException) {
            $current = $this->doctrine->resetManager()->find(Review::class, $id);
            if (! $current instanceof Review || $current->deletedAt instanceof DateTimeInterface) {
                return $this->notFound('Review not found');
            }

            return $this->revisionConflict($request, $current->revision(), $this->toArray($current));
        }
    }

    private function doUpdate(Review $review, Request $request): JsonResponse
    {
        $violations = $this->apply($review, $this->decodeJson($request));
        $violations->addAll($this->validator->validate($review));
        if (\count($violations) > 0) {
            return $this->validationErrors($violations);
        }

        $this->entityManager->flush();

        return $this->reviewResponse($review);
    }

    private function doDelete(Review $review): JsonResponse
    {
        // Tombstone, not removal: the row carries the deletion to databases
        // synced through the flat CSV (see Message::$deletedAt).
        $review->softDelete();
        $this->entityManager->flush();

        return $this->noContent();
    }

    private function reviewResponse(Review $review, int $status = Response::HTTP_OK): JsonResponse
    {
        return $this->respond($this->toArray($review), $status, ['ETag' => $review->revision()]);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return ConstraintViolationList the payload values that could not be read
     */
    private function apply(Review $review, array $data): ConstraintViolationList
    {
        if (\array_key_exists('content', $data) && \is_string($data['content'])) {
            $review->setContent($data['content']);
        }

        if (\array_key_exists('title', $data) && \is_string($data['title'])) {
            $review->setTitle($data['title']);
        }

        if (\array_key_exists('rating', $data) && \is_int($data['rating'])) {
            $review->setRating($data['rating']);
        }

        // Omitted keeps the stored value; null or an empty string removes it.
        if (\array_key_exists('reply', $data) && (null === $data['reply'] || \is_string($data['reply']))) {
            $review->setReply($data['reply']);
        }

        if (\array_key_exists('replyAuthor', $data) && (null === $data['replyAuthor'] || \is_string($data['replyAuthor']))) {
            $review->setReplyAuthor($data['replyAuthor']);
        }

        if (\array_key_exists('authorName', $data) && \is_string($data['authorName'])) {
            $review->authorName = $data['authorName'];
        }

        if (\array_key_exists('authorEmail', $data) && \is_string($data['authorEmail'])) {
            $review->authorEmail = $data['authorEmail'];
        }

        if (\array_key_exists('locale', $data) && \is_string($data['locale'])) {
            $review->locale = $data['locale'];
        }

        if (\array_key_exists('host', $data) && \is_string($data['host'])) {
            $review->host = $data['host'];
        }

        if (\array_key_exists('referring', $data) && \is_string($data['referring'])) {
            $review->referring = $data['referring'];
        }

        if (\array_key_exists('translations', $data) && \is_array($data['translations'])) {
            $this->applyTranslations($review, $data['translations']);
        }

        return $this->applyPublishedAt($review, $data);
    }

    /**
     * Locale-keyed merge: only the locales carried by the payload are written,
     * `null` removes one, and the locales left out keep what they had. An entry
     * replaces that locale's pair, as Review::setTranslation() does.
     *
     * @param array<mixed> $translations
     */
    private function applyTranslations(Review $review, array $translations): void
    {
        foreach ($translations as $locale => $translation) {
            // A JSON key PHP turned into an int is not a locale.
            if (! \is_string($locale)) {
                continue;
            }

            if (null === $translation) {
                $review->removeTranslation($locale);

                continue;
            }

            if (! \is_array($translation)) {
                continue;
            }

            $title = $translation['title'] ?? null;
            $content = $translation['content'] ?? null;

            $review->setTranslation(
                $locale,
                \is_string($title) ? $title : null,
                \is_string($content) ? $content : null,
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function toArray(Review $review): array
    {
        return [
            'id' => $review->id,
            'revision' => $review->revision(),
            'host' => $review->host,
            'locale' => $review->locale,
            'authorName' => $review->authorName,
            'authorEmail' => $review->authorEmail,
            'title' => $review->getTitle(),
            'content' => $review->getContent(),
            'rating' => $review->getRating(),
            'reply' => $review->getReply(),
            'replyAuthor' => $review->getReplyAuthor(),
            'referring' => $review->referring,
            'translations' => $review->getTranslations(),
            'publishedAt' => $review->publishedAt?->format(DateTimeInterface::ATOM),
            'createdAt' => $review->createdAt?->format(DateTimeInterface::ATOM),
            'updatedAt' => $review->updatedAt?->format(DateTimeInterface::ATOM),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function describe(): array
    {
        $writeParameters = [['name' => 'If-Match', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string']]];
        $writeConflicts = [
            '409' => ['description' => 'Revision mismatch, includes the current review'],
            '428' => ['description' => 'Missing If-Match header'],
        ];
        $schema = [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'revision' => ['type' => 'string', 'readOnly' => true],
                'host' => ['type' => 'string'],
                'title' => ['type' => 'string'],
                'content' => ['type' => 'string'],
                'rating' => ['type' => 'integer', 'nullable' => true],
                'reply' => [
                    'type' => 'string',
                    'nullable' => true,
                    'description' => 'Owner reply, an empty string when there is none. On write, omitting the key keeps the stored reply as is, while null or an empty string removes it.',
                ],
                'replyAuthor' => [
                    'type' => 'string',
                    'nullable' => true,
                    'description' => "Name signing the reply; when empty, the front shows the host's default reply author. On write, omitting the key keeps it, while null or an empty string removes it.",
                ],
                'translations' => [
                    'type' => 'object',
                    'description' => 'Locale-keyed map. On write, a null entry removes that locale and omitted locales are left untouched.',
                    'additionalProperties' => [
                        'type' => 'object',
                        'nullable' => true,
                        'properties' => [
                            'title' => ['type' => 'string'],
                            'content' => ['type' => 'string'],
                        ],
                    ],
                ],
                'publishedAt' => [
                    'type' => 'string',
                    'format' => 'date-time',
                    'nullable' => true,
                    'description' => 'On write, omitted or null leaves it unchanged, and a value that is not a readable date is a 422.',
                ],
                'createdAt' => ['type' => 'string', 'format' => 'date-time'],
            ],
        ];

        return [
            'paths' => [
                '/api/review' => [
                    'get' => ['summary' => 'List reviews', 'responses' => ['200' => ['description' => 'OK']]],
                    'post' => ['summary' => 'Create a review', 'responses' => ['201' => ['description' => 'Created'], '422' => ['description' => 'Validation failed']]],
                ],
                '/api/review/{id}' => [
                    'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                    'get' => ['summary' => 'Get a review', 'responses' => ['200' => ['description' => 'OK']]],
                    'patch' => ['summary' => 'Update a review', 'parameters' => $writeParameters, 'responses' => ['200' => ['description' => 'OK'], '422' => ['description' => 'Validation failed']] + $writeConflicts],
                    'delete' => ['summary' => 'Delete a review', 'parameters' => $writeParameters, 'responses' => ['204' => ['description' => 'Deleted']] + $writeConflicts],
                ],
            ],
            'components' => ['schemas' => ['Review' => $schema]],
        ];
    }
}
