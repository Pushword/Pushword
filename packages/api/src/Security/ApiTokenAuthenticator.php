<?php

declare(strict_types=1);

namespace Pushword\Api\Security;

use Pushword\Core\Entity\ApiAccessToken;
use Pushword\Core\Security\ApiTokenCredentials;
use Pushword\Core\Security\ApiTokenStore;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

final class ApiTokenAuthenticator extends AbstractAuthenticator
{
    private const string TOKEN_ID = 'pushword_api_token_id';

    public function __construct(
        private readonly ApiTokenStore $tokens,
        private readonly ApiTokenRequestPolicy $policy,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly RoleHierarchyInterface $roles,
    ) {
    }

    public function supports(Request $request): bool
    {
        return null !== ApiTokenStore::bearer($request);
    }

    public function authenticate(Request $request): SelfValidatingPassport
    {
        $secret = ApiTokenStore::bearer($request) ?? '';
        if ('' === $secret) {
            throw new CustomUserMessageAuthenticationException('Missing API token');
        }

        $credentials = $this->tokens->resolve($secret);
        if (! $credentials instanceof ApiTokenCredentials) {
            throw new CustomUserMessageAuthenticationException('Invalid API token');
        }

        $credentials->remember($request);

        $passport = new SelfValidatingPassport(new UserBadge($credentials->user->getUserIdentifier(), static fn (): object => $credentials->user));
        $passport->setAttribute(self::TOKEN_ID, true === $credentials->token?->allowsSection('users') ? $credentials->token->id : null);

        return $passport;
    }

    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        $id = $passport->getAttribute(self::TOKEN_ID);
        $current = $this->tokenStorage->getToken();
        if ('admin_api' === $firewallName && null !== $id && $current instanceof SwitchUserToken) {
            $original = $current->getOriginalToken();
            if ($original->hasAttribute(self::TOKEN_ID) && $original->getAttribute(self::TOKEN_ID) === $id
                && \in_array('ROLE_ALLOWED_TO_SWITCH', $this->roles->getReachableRoleNames($passport->getUser()->getRoles()), true)) {
                return $current;
            }
        }

        $token = parent::createToken($passport, $firewallName);
        $token->setAttribute(self::TOKEN_ID, $id);

        return $token;
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        $credential = ApiTokenCredentials::fromRequest($request)?->token;
        $adminRequest = 'admin_api' === $firewallName;
        $allowed = $credential instanceof ApiAccessToken ? $this->policy->allows($credential, $request, $adminRequest) : ! $adminRequest;
        if (! $allowed) {
            return new JsonResponse(['error' => 'forbidden_token_scope'], Response::HTTP_FORBIDDEN);
        }

        if ($credential instanceof ApiAccessToken) {
            $this->tokens->recordUse($credential);
        }

        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): JsonResponse
    {
        return new JsonResponse(
            ['error' => 'unauthenticated', 'message' => $exception->getMessageKey()],
            Response::HTTP_UNAUTHORIZED,
        );
    }
}
