<?php

declare(strict_types=1);

namespace Pushword\Api\Security;

use Pushword\Core\Entity\ApiAccessToken;
use Pushword\Core\Site\SiteRegistry;
use Symfony\Component\HttpFoundation\Request;

final readonly class ApiTokenRequestPolicy
{
    public function __construct(
        private SiteRegistry $sites,
        private ApiTokenSections $sections,
    ) {
    }

    public function allows(ApiAccessToken $token, Request $request, bool $adminRequest): bool
    {
        $route = $request->attributes->getString('_route');
        if ($token->hasFullAccess() || \in_array($route, ['pushword_api_whoami', 'pushword_api_docs', 'pushword_logout'], true)) {
            return true;
        }

        $section = $this->sections->forRoute($route, $request->attributes->get('_controller'));
        if (null !== $section && $token->allowsSection($section)) {
            return true;
        }

        if ($adminRequest || null === $token->host || ! \in_array($token->host, $this->sites->getHosts(), true)) {
            return false;
        }

        $allowed = match ($route) {
            'pushword_api_page_search' => $token->allows(ApiAccessToken::READ),
            'pushword_api_page_create' => $token->allows(ApiAccessToken::DRAFT),
            'pushword_api_page_item' => match ($request->getMethod()) {
                'GET', 'HEAD' => $token->allows(ApiAccessToken::READ),
                'PUT', 'PATCH' => $token->allows(ApiAccessToken::DRAFT) || $token->allows(ApiAccessToken::PUBLISH),
                default => false,
            },
            default => false,
        };

        if (! $allowed) {
            return false;
        }

        $host = 'pushword_api_page_search' === $route ? $request->query->get('host', $token->host) : $request->attributes->get('host');

        return \is_string($host) && $this->sites->findHost($host) === $token->host;
    }
}
