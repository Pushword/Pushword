<?php

declare(strict_types=1);

namespace Pushword\Conversation\Controller\Api;

use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\Persistence\ManagerRegistry;
use Pushword\Api\Controller\AbstractApiController;
use Pushword\Conversation\Entity\Message;
use Pushword\Conversation\Entity\Review;
use Pushword\Conversation\Repository\MessageRepository;
use Pushword\Core\Service\EditorialTimezone;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[IsGranted('ROLE_EDITOR')]
final class ConversationApiController extends AbstractApiController
{
    use PublishedAtPayloadTrait;

    public function __construct(
        private readonly MessageRepository $messageRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ValidatorInterface $validator,
        private readonly ManagerRegistry $doctrine,
        private readonly EditorialTimezone $editorialTimezone,
    ) {
    }

    #[Route('/api/conversation', name: 'pushword_api_conversation_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $pagination = $this->paginationParams($request);
        $qb = $this->messageRepository->createQueryBuilder('m')
            // Reviews share the message table (single-table inheritance) but
            // belong to /api/review.
            ->andWhere('m NOT INSTANCE OF '.Review::class)
            ->andWhere('m.deletedAt IS NULL');

        if (null !== $request->query->get('host')) {
            $qb->andWhere('m.host = :host')->setParameter('host', $request->query->getString('host'));
        }

        if (null !== $request->query->get('q')) {
            $qb->andWhere('m.content LIKE :q OR m.referring LIKE :q')
                ->setParameter('q', '%'.$request->query->getString('q').'%');
        }

        $total = (int) (clone $qb)->select('COUNT(m.id)')->getQuery()->getSingleScalarResult();
        $qb->orderBy('m.createdAt', 'DESC')
            ->setFirstResult($pagination['offset'])
            ->setMaxResults($pagination['perPage']);

        $items = array_map($this->toArray(...), $qb->getQuery()->getResult());

        return $this->respond($this->paginated($items, $total, $pagination['page'], $pagination['perPage']));
    }

    #[Route('/api/conversation', name: 'pushword_api_conversation_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $data = $this->decodeJson($request);

        $message = new Message();
        $violations = $this->apply($message, $data);
        $violations->addAll($this->validator->validate($message));
        if (\count($violations) > 0) {
            return $this->validationErrors($violations);
        }

        $this->entityManager->persist($message);
        $this->entityManager->flush();

        return $this->messageResponse($message, Response::HTTP_CREATED);
    }

    #[Route('/api/conversation/{id}', name: 'pushword_api_conversation_item', requirements: ['id' => '\d+'], methods: ['GET', 'PATCH', 'DELETE'])]
    public function item(int $id, Request $request): JsonResponse
    {
        $message = $this->messageRepository->find($id);
        // A tombstoned message is gone as far as the API contract goes, and a
        // review is only reachable through /api/review.
        if (! $message instanceof Message || $message instanceof Review || $message->deletedAt instanceof DateTimeInterface) {
            return $this->notFound('Message not found');
        }

        if ($request->isMethodSafe()) {
            return $this->messageResponse($message);
        }

        $conflict = $this->checkIfMatch($request, $message->revision(), fn (): array => $this->toArray($message));
        if ($conflict instanceof JsonResponse) {
            return $conflict;
        }

        try {
            return $request->isMethod(Request::METHOD_DELETE) ? $this->doDelete($message) : $this->doUpdate($message, $request);
        } catch (OptimisticLockException) {
            $current = $this->doctrine->resetManager()->find(Message::class, $id);
            if (! $current instanceof Message || $current instanceof Review || $current->deletedAt instanceof DateTimeInterface) {
                return $this->notFound('Message not found');
            }

            return $this->revisionConflict($request, $current->revision(), $this->toArray($current));
        }
    }

    private function doUpdate(Message $message, Request $request): JsonResponse
    {
        $violations = $this->apply($message, $this->decodeJson($request));
        $violations->addAll($this->validator->validate($message));
        if (\count($violations) > 0) {
            return $this->validationErrors($violations);
        }

        $this->entityManager->flush();

        return $this->messageResponse($message);
    }

    private function doDelete(Message $message): JsonResponse
    {
        // Tombstone, not removal: the row carries the deletion to databases
        // synced through the flat CSV (see Message::$deletedAt).
        $message->softDelete();
        $this->entityManager->flush();

        return $this->noContent();
    }

    private function messageResponse(Message $message, int $status = Response::HTTP_OK): JsonResponse
    {
        return $this->respond($this->toArray($message), $status, ['ETag' => $message->revision()]);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return ConstraintViolationList the payload values that could not be read
     */
    private function apply(Message $message, array $data): ConstraintViolationList
    {
        if (\array_key_exists('content', $data) && \is_string($data['content'])) {
            $message->setContent($data['content']);
        }

        if (\array_key_exists('authorName', $data) && \is_string($data['authorName'])) {
            $message->authorName = $data['authorName'];
        }

        if (\array_key_exists('authorEmail', $data) && \is_string($data['authorEmail'])) {
            $message->authorEmail = $data['authorEmail'];
        }

        if (\array_key_exists('referring', $data) && \is_string($data['referring'])) {
            $message->referring = $data['referring'];
        }

        if (\array_key_exists('locale', $data) && \is_string($data['locale'])) {
            $message->locale = $data['locale'];
        }

        if (\array_key_exists('host', $data) && \is_string($data['host'])) {
            $message->host = $data['host'];
        }

        if (\array_key_exists('tags', $data) && \is_array($data['tags'])) {
            /** @var list<string> $tags */
            $tags = array_values(array_filter($data['tags'], is_string(...)));
            $message->setTags($tags);
        }

        return $this->applyPublishedAt($message, $data);
    }

    /**
     * @return array<string, mixed>
     */
    private function toArray(Message $message): array
    {
        return [
            'id' => $message->id,
            'revision' => $message->revision(),
            'host' => $message->host,
            'locale' => $message->locale,
            'authorName' => $message->authorName,
            'authorEmail' => $message->authorEmail,
            'content' => $message->getContent(),
            'referring' => $message->referring,
            'tags' => $message->getTagList(),
            'publishedAt' => $message->publishedAt?->format(DateTimeInterface::ATOM),
            'createdAt' => $message->createdAt?->format(DateTimeInterface::ATOM),
            'updatedAt' => $message->updatedAt?->format(DateTimeInterface::ATOM),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function describe(): array
    {
        $writeParameters = [['name' => 'If-Match', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string']]];
        $writeConflicts = [
            '409' => ['description' => 'Revision mismatch, includes the current message'],
            '428' => ['description' => 'Missing If-Match header'],
        ];
        $schema = [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'revision' => ['type' => 'string', 'readOnly' => true],
                'host' => ['type' => 'string'],
                'locale' => ['type' => 'string', 'nullable' => true],
                'authorName' => ['type' => 'string', 'nullable' => true],
                'authorEmail' => ['type' => 'string', 'nullable' => true],
                'content' => ['type' => 'string'],
                'referring' => ['type' => 'string'],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                'publishedAt' => [
                    'type' => 'string',
                    'format' => 'date-time',
                    'nullable' => true,
                    'description' => 'On write, omitted or null leaves it unchanged, and a value that is not a readable date is a 422.',
                ],
                'createdAt' => ['type' => 'string', 'format' => 'date-time'],
                'updatedAt' => ['type' => 'string', 'format' => 'date-time'],
            ],
        ];

        return [
            'paths' => [
                '/api/conversation' => [
                    'get' => ['summary' => 'List messages', 'responses' => ['200' => ['description' => 'OK']]],
                    'post' => ['summary' => 'Create a message', 'responses' => ['201' => ['description' => 'Created'], '422' => ['description' => 'Validation failed']]],
                ],
                '/api/conversation/{id}' => [
                    'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                    'get' => ['summary' => 'Get a message', 'responses' => ['200' => ['description' => 'OK'], '404' => ['description' => 'Not found']]],
                    'patch' => ['summary' => 'Update a message', 'parameters' => $writeParameters, 'responses' => ['200' => ['description' => 'OK'], '422' => ['description' => 'Validation failed']] + $writeConflicts],
                    'delete' => ['summary' => 'Delete a message', 'parameters' => $writeParameters, 'responses' => ['204' => ['description' => 'Deleted']] + $writeConflicts],
                ],
            ],
            'components' => ['schemas' => ['Message' => $schema]],
        ];
    }
}
