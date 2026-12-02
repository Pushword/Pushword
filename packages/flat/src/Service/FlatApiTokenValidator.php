<?php

declare(strict_types=1);

namespace Pushword\Flat\Service;

use Pushword\Core\Entity\User;
use Pushword\Core\Security\ApiTokenCredentials;
use Pushword\Core\Security\ApiTokenStore;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Validates API tokens for webhook lock/unlock operations.
 * Webhooks accept legacy tokens and named tokens with Flat access.
 */
final readonly class FlatApiTokenValidator
{
    public function __construct(
        private ApiTokenStore $tokens,
        private RoleHierarchyInterface $roleHierarchy,
    ) {
    }

    /**
     * Validate a Bearer token and return the associated user.
     */
    public function validateToken(string $token): ?User
    {
        $credentials = $this->tokens->resolve($token);

        return $this->authorizedUser($credentials);
    }

    private function authorizedUser(?ApiTokenCredentials $credentials): ?User
    {
        if (! $credentials instanceof ApiTokenCredentials || false === $credentials->token?->allowsSection('Flat')) {
            return null;
        }

        return \in_array('ROLE_EDITOR', $this->roleHierarchy->getReachableRoleNames($credentials->user->getRoles()), true)
            ? $credentials->user
            : null;
    }

    /**
     * Extract Bearer token from Authorization header.
     */
    public function extractTokenFromRequest(Request $request): ?string
    {
        return ApiTokenStore::bearer($request);
    }

    /**
     * Validate request and return the associated user.
     */
    public function validateRequest(Request $request): ?User
    {
        $credentials = ApiTokenCredentials::fromRequest($request);
        if ($credentials instanceof ApiTokenCredentials) {
            return $this->authorizedUser($credentials);
        }

        $token = $this->extractTokenFromRequest($request);

        if (null === $token) {
            return null;
        }

        return $this->validateToken($token);
    }
}
