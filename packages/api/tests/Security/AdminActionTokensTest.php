<?php

declare(strict_types=1);

namespace Pushword\Api\Tests\Security;

use PHPUnit\Framework\TestCase;
use Pushword\Api\Routing\AdminRoutes;
use Pushword\Api\Security\AdminActionTokens;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class AdminActionTokensTest extends TestCase
{
    public function testOnlyTokensRequestedInThisActionAreReturnedAndValidationIsDelegated(): void
    {
        $request = new Request();
        $requests = new RequestStack([$request]);
        $inner = self::createMock(CsrfTokenManagerInterface::class);
        $token = new CsrfToken('save', 'secret');
        $inner->expects(self::exactly(3))->method('getToken')->with('save')->willReturn($token);
        $inner->expects(self::once())->method('isTokenValid')->with($token)->willReturn(false);
        $inner->expects(self::once())->method('refreshToken')->with('save')->willReturn($token);
        $inner->expects(self::once())->method('removeToken')->with('save')->willReturn('secret');
        $tokens = new AdminActionTokens($inner, $requests);
        self::assertSame($token, $tokens->getToken('save'));
        self::assertFalse($request->attributes->has(AdminActionTokens::ATTRIBUTE));
        $request->attributes->set(AdminRoutes::ORIGINAL, 'edit');
        $request->attributes->set(AdminActionTokens::ATTRIBUTE, ['other' => 'value']);
        self::assertSame($token, $tokens->getToken('save'));
        self::assertSame(['other' => 'value', 'save' => 'secret'], $request->attributes->all(AdminActionTokens::ATTRIBUTE));
        $requests->pop();
        self::assertSame($token, $tokens->getToken('save'));
        self::assertFalse($tokens->isTokenValid($token));
        self::assertSame($token, $tokens->refreshToken('save'));
        self::assertSame('secret', $tokens->removeToken('save'));
    }
}
