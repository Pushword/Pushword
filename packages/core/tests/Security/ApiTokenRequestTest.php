<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Security;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Pushword\Core\Entity\User;
use Pushword\Core\Security\ApiTokenAdminRequestMatcher;
use Pushword\Core\Security\ApiTokenCredentials;
use Pushword\Core\Security\ApiTokenStore;
use Symfony\Component\HttpFoundation\Request;

final class ApiTokenRequestTest extends TestCase
{
    #[TestWith(['/admin', 'Bearer example-token', 'example-token', true])]
    #[TestWith(['/admin/api-access', 'Bearer example-token', 'example-token', true])]
    #[TestWith(['/logout', 'Bearer example-token', 'example-token', true])]
    #[TestWith(['/administrator', 'Bearer example-token', 'example-token', false])]
    #[TestWith(['/admin', 'Basic example-token', null, false])]
    public function testAdminBearerRequest(string $path, string $authorization, ?string $bearer, bool $matches): void
    {
        $request = Request::create($path);
        $request->headers->set('Authorization', $authorization);

        self::assertSame($bearer, ApiTokenStore::bearer($request));
        self::assertSame($matches, new ApiTokenAdminRequestMatcher()->matches($request));
    }

    public function testRequestCarriesOnlyTypedCredentials(): void
    {
        $request = Request::create('/admin');
        $request->attributes->set(ApiTokenCredentials::class, 'example-token');

        self::assertNull(ApiTokenCredentials::fromRequest($request));

        $credentials = new ApiTokenCredentials(new User());
        $credentials->remember($request);

        self::assertSame($credentials, ApiTokenCredentials::fromRequest($request));
    }
}
