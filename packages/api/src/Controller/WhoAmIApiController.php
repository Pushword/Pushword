<?php

declare(strict_types=1);

namespace Pushword\Api\Controller;

use DateTimeInterface;
use Pushword\Core\Entity\ApiAccessToken;
use Pushword\Core\Security\ApiTokenCredentials;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class WhoAmIApiController extends AbstractApiController
{
    /**
     * Identify the user behind the API token used for the request.
     */
    #[Route('/api/whoami', name: 'pushword_api_whoami', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $user = $this->getApiUser();
        $token = ApiTokenCredentials::fromRequest($request)?->token;

        return $this->respond([
            'id' => $user->id,
            'email' => $user->email,
            'username' => $user->getUserIdentifier(),
            'roles' => $user->getRoles(),
        ] + ($token instanceof ApiAccessToken ? ['token' => [
            'name' => $token->name,
            'host' => $token->host,
            'permissions' => $token->permissions,
            'expiresAt' => $token->expiresAt->format(DateTimeInterface::ATOM),
        ]] : []));
    }

    /**
     * @return array<string, mixed>
     */
    public static function describe(): array
    {
        return [
            'paths' => [
                '/api/whoami' => [
                    'get' => [
                        'summary' => 'Identify the user owning the API token used for the request',
                        'responses' => [
                            '200' => [
                                'description' => 'Authenticated user identity',
                                'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/WhoAmI']]],
                            ],
                            '401' => ['description' => 'Missing or invalid API token'],
                        ],
                    ],
                ],
            ],
            'components' => [
                'schemas' => [
                    'WhoAmI' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'email' => ['type' => 'string'],
                            'username' => ['type' => 'string'],
                            'roles' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'token' => [
                                'type' => 'object',
                                'properties' => [
                                    'name' => ['type' => 'string'],
                                    'host' => ['type' => ['string', 'null']],
                                    'permissions' => ['type' => 'array', 'items' => ['type' => 'string']],
                                    'expiresAt' => ['type' => 'string', 'format' => 'date-time'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}
