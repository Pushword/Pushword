<?php

declare(strict_types=1);

namespace Pushword\Core\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\PathRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;

final class ApiTokenAdminRequestMatcher implements RequestMatcherInterface
{
    public function matches(Request $request): bool
    {
        return null !== ApiTokenStore::bearer($request)
            && new PathRequestMatcher('^/(?:admin(?:/|$)|logout$)')->matches($request);
    }
}
