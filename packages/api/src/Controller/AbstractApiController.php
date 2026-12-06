<?php

declare(strict_types=1);

namespace Pushword\Api\Controller;

use Pushword\Api\Service\InvalidFrontmatterException;
use Pushword\Core\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\ConstraintViolationListInterface;

abstract class AbstractApiController extends AbstractController implements ApiControllerInterface
{
    protected function getApiUser(): User
    {
        $user = $this->getUser();
        if (! $user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    protected function decodeJson(Request $request): array
    {
        $raw = $request->getContent();
        if ('' === $raw) {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (! \is_array($decoded)) {
            return [];
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param array<string, mixed>|null          $body
     * @param array<string, string|list<string>> $headers
     */
    protected function respond(?array $body, int $status = Response::HTTP_OK, array $headers = []): JsonResponse
    {
        return new JsonResponse($body, $status, $headers);
    }

    protected function notFound(string $message = 'Not found'): JsonResponse
    {
        return $this->respond(['error' => $message], Response::HTTP_NOT_FOUND);
    }

    protected function badRequest(string $message): JsonResponse
    {
        return $this->respond(['error' => $message], Response::HTTP_BAD_REQUEST);
    }

    protected function noContent(): JsonResponse
    {
        return $this->respond(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * A rejected converter-backed value (e.g. an unknown mainImageFormat label)
     * or a typo'd date becomes a 422 instead of reaching the entity and
     * crashing at render time.
     */
    protected function invalidFrontmatter(InvalidFrontmatterException $invalidFrontmatterException): JsonResponse
    {
        return $this->respond([
            'error' => 'invalid_frontmatter',
            'key' => $invalidFrontmatterException->key,
            'message' => $invalidFrontmatterException->getMessage(),
        ], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    protected function validationErrors(ConstraintViolationListInterface $violations): JsonResponse
    {
        $body = [
            'error' => 'validation',
            'violations' => [],
        ];

        foreach ($violations as $violation) {
            $body['violations'][] = [
                'path' => $violation->getPropertyPath(),
                'message' => (string) $violation->getMessage(),
            ];
        }

        return $this->respond($body, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * Validate an `If-Match` header against the resource's current revision.
     *
     * Returns null when the header matches (caller proceeds with the write);
     * returns the appropriate 428/409 JSON response otherwise.
     *
     * @param callable(): array<string, mixed> $freshPayload
     */
    protected function checkIfMatch(Request $request, string $currentRevision, callable $freshPayload): ?JsonResponse
    {
        $expected = $request->headers->get('If-Match');
        if (null === $expected || '' === $expected) {
            return $this->respond(['error' => 'Missing If-Match header'], Response::HTTP_PRECONDITION_REQUIRED);
        }

        if ($expected !== $currentRevision) {
            return $this->revisionConflict($request, $currentRevision, $freshPayload());
        }

        return null;
    }

    /** @param array<string, mixed> $current */
    protected function revisionConflict(Request $request, string $revision, array $current): JsonResponse
    {
        return $this->respond([
            'error' => 'revision_mismatch',
            'your_revision' => $request->headers->get('If-Match'),
            'current_revision' => $revision,
            'current' => $current,
        ], Response::HTTP_CONFLICT);
    }

    /**
     * Token-efficient write response: a minimal body by default (the client just
     * sent the content, it only needs the new revision), or the full payload when
     * the client opts in with `?return=full`. Always exposes the ETag header.
     *
     * @param array<string, mixed>             $minimal
     * @param callable(): array<string, mixed> $fullPayload
     */
    protected function writeResponse(Request $request, array $minimal, callable $fullPayload, string $revision, int $status = Response::HTTP_OK): JsonResponse
    {
        $body = 'full' === $request->query->get('return') ? $fullPayload() : $minimal;

        return $this->respond($body, $status, ['ETag' => $revision]);
    }

    /**
     * @return array{page: int, perPage: int, offset: int}
     */
    protected function paginationParams(Request $request, int $defaultPerPage = 25, int $maxPerPage = 100): array
    {
        $perPage = clamp($request->query->getInt('per_page', $defaultPerPage), 1, max(1, $maxPerPage));
        $page = clamp($request->query->getInt('page', 1), 1, intdiv(\PHP_INT_MAX, $perPage));

        return [
            'page' => $page,
            'perPage' => $perPage,
            'offset' => ($page - 1) * $perPage,
        ];
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return array<string, mixed>
     */
    protected function paginated(array $items, int $total, int $page, int $perPage): array
    {
        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
        ];
    }
}
