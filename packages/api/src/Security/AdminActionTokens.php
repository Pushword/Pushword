<?php

declare(strict_types=1);

namespace Pushword\Api\Security;

use Pushword\Api\Routing\AdminRoutes;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/** Include tokens issued by the view, including actions normally invoked by JavaScript. */
#[AsDecorator(decorates: 'security.csrf.token_manager')]
final readonly class AdminActionTokens implements CsrfTokenManagerInterface
{
    public const string ATTRIBUTE = '_pushword_admin_csrf';

    public function __construct(private CsrfTokenManagerInterface $inner, private RequestStack $requests)
    {
    }

    public function getToken(string $tokenId): CsrfToken
    {
        $token = $this->inner->getToken($tokenId);
        $request = $this->requests->getCurrentRequest();
        if ($request instanceof Request && $request->attributes->has(AdminRoutes::ORIGINAL)) {
            $tokens = $request->attributes->all(self::ATTRIBUTE);
            $tokens[$tokenId] = $token->getValue();
            $request->attributes->set(self::ATTRIBUTE, $tokens);
        }

        return $token;
    }

    public function refreshToken(string $tokenId): CsrfToken
    {
        return $this->inner->refreshToken($tokenId);
    }

    public function removeToken(string $tokenId): ?string
    {
        return $this->inner->removeToken($tokenId);
    }

    public function isTokenValid(CsrfToken $token): bool
    {
        return $this->inner->isTokenValid($token);
    }
}
