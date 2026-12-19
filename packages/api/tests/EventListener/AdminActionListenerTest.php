<?php

declare(strict_types=1);

namespace Pushword\Api\Tests\EventListener;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Pushword\Api\EventListener\AdminActionListener;
use Pushword\Api\Routing\AdminRoutes;
use Pushword\Api\Security\AdminActionTokens;
use Pushword\Api\Service\AdminView;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class AdminActionListenerTest extends TestCase
{
    private function dispatch(Request $request): RequestEvent
    {
        $event = new RequestEvent(self::createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
        new AdminActionListener(new AdminView())->request($event);

        return $event;
    }

    public function testCanonicalRequestPreservesSessionHeadersBasePathQueryAndRawPayload(): void
    {
        $body = '{"Page":{"name":"Test","_token":"csrf"},"_method":"DELETE"}';
        $request = Request::create('https://site.test/sub/index.php/api/admin/item/2?back=/api/admin', 'POST', server: [
            'SCRIPT_NAME' => '/sub/index.php', 'SCRIPT_FILENAME' => '/sub/index.php', 'CONTENT_TYPE' => 'application/json',
        ], content: $body);
        $request->headers->set('Authorization', 'Bearer example');
        $request->cookies->set('test', 'cookie');
        $request->setSession($session = new Session(new MockArraySessionStorage()));
        $request->attributes->set(AdminRoutes::ORIGINAL, 'edit');
        $request->attributes->set('_route_params', ['id' => 2, AdminRoutes::ORIGINAL => 'edit']);
        self::assertFalse($this->dispatch($request)->hasResponse());
        self::assertSame('edit', $request->attributes->get('_route'));
        self::assertSame(['id' => 2], $request->attributes->all('_route_params'));
        self::assertSame('/sub/index.php/admin/item/2?back=/api/admin', $request->getRequestUri());
        self::assertSame('/admin/item/2', $request->getPathInfo());
        self::assertSame('/api/admin', $request->query->get('back'));
        self::assertSame('Bearer example', $request->headers->get('Authorization'));
        self::assertSame('cookie', $request->cookies->get('test'));
        self::assertSame($session, $request->getSession());
        self::assertSame('POST', $request->getMethod());
        self::assertSame($body, $request->getContent());
        self::assertSame(['name' => 'Test', '_token' => 'csrf'], $request->request->all('Page'));
    }

    #[TestWith(['/api/admin', '', 401])]
    #[TestWith(['/api/admin/invalid', 'Bearer example', 400])]
    #[TestWith(['/api/administrator', 'Bearer example', 400])]
    public function testRejectsMissingCredentialsMalformedJsonAndWrongPrefix(string $path, string $authorization, int $status): void
    {
        $request = Request::create($path, 'POST', server: ['HTTP_AUTHORIZATION' => $authorization, 'CONTENT_TYPE' => 'application/json'], content: '{');
        $request->attributes->set(AdminRoutes::ORIGINAL, 'edit');
        $response = $this->dispatch($request)->getResponse();
        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame($status, $response->getStatusCode());
        self::assertStringContainsString(match ($path) {
            '/api/administrator' => 'invalid_path',
            '/api/admin/invalid' => 'invalid_json',
            default => 'unauthenticated',
        }, (string) $response->getContent());
    }

    public function testUnrelatedRequestsAndNativeRepresentationsStayIntact(): void
    {
        $request = Request::create('/api/admin', 'POST', ['a' => '1'], server: ['HTTP_AUTHORIZATION' => 'Bearer x', 'HTTP_ACCEPT' => 'application/json'], content: 'a=1');
        self::assertFalse($this->dispatch($request)->hasResponse());
        self::assertSame('/api/admin', $request->getPathInfo());
        $original = new Response('<span>Admin</span>');
        $this->respond($request, $original);
        self::assertSame('<span>Admin</span>', $original->getContent());
        self::assertFalse($original->headers->hasCacheControlDirective('no-store'));
        $request->attributes->set(AdminRoutes::ORIGINAL, 'admin');
        self::assertFalse($this->dispatch($request)->hasResponse());
        self::assertSame('/admin', $request->getPathInfo());
        self::assertSame(['a' => '1'], $request->request->all());
        foreach ([new JsonResponse(['ok' => true]), new Response('zip', headers: ['Content-Type' => 'application/zip']), new StreamedResponse(), new Response('', Response::HTTP_NO_CONTENT)] as $response) {
            $body = $response->getContent();
            $this->respond($request, $response);
            self::assertSame($body, $response->getContent());
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        }

        $this->respond($request, $original, HttpKernelInterface::SUB_REQUEST);
        self::assertSame('<span>Admin</span>', $original->getContent());
        self::assertFalse($original->headers->hasCacheControlDirective('no-store'));
        $request->headers->set('Accept', 'text/html');
        $this->respond($request, $original);
        self::assertSame('<span>Admin</span>', $original->getContent());
    }

    public function testRedirectWithoutFlashesDoesNotStartALazySession(): void
    {
        $request = Request::create('/admin', server: ['HTTP_ACCEPT' => 'application/json']);
        $request->attributes->set(AdminRoutes::ORIGINAL, 'admin');
        $request->setSessionFactory(static fn (): never => self::fail('Session was opened'));
        $response = new RedirectResponse('/admin/page');
        $this->respond($request, $response);
        self::assertSame(['route' => 'admin', 'status' => 302, 'redirect' => '/api/admin/page'], json_decode((string) $response->getContent(), true));
    }

    public function testSuccessfulSubmitWithoutValidationErrorsRemainsSuccessful(): void
    {
        $request = Request::create('/admin', 'POST', server: ['HTTP_ACCEPT' => 'application/json']);
        $request->attributes->set(AdminRoutes::ORIGINAL, 'save');
        $response = new Response('<span>Fish &amp; chips</span>');
        $this->respond($request, $response);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Fish \u0026 chips', (string) $response->getContent());
    }

    public function testRedirectRetainsCookiesAndFlashesWithoutForwardingCredentials(): void
    {
        $request = Request::create('/admin', 'POST', server: ['HTTP_ACCEPT' => 'application/json']);
        $request->attributes->set(AdminRoutes::ORIGINAL, 'save');
        $session = new Session(new MockArraySessionStorage());
        $session->getFlashBag()->add('success', 'Saved');
        $request->setSession($session);
        $response = new RedirectResponse('/admin/edit', Response::HTTP_SEE_OTHER, ['Set-Cookie' => 'session=example']);
        $this->respond($request, $response);
        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($response->headers->has('Location'));
        self::assertTrue($response->headers->has('Set-Cookie'));
        self::assertSame('application/json', $response->headers->get('Content-Type'));
        self::assertSame(['route' => 'save', 'status' => 303, 'redirect' => '/api/admin/edit', 'messages' => ['success' => ['Saved']]], json_decode((string) $response->getContent(), true));
    }

    public function testInvalidFormReturnsTokensAndErrorsButServerErrorsDoNotExposeDebugPages(): void
    {
        $request = Request::create('/admin', 'POST', server: ['HTTP_ACCEPT' => 'application/json']);
        $request->attributes->set(AdminRoutes::ORIGINAL, 'edit');
        $request->attributes->set(AdminActionTokens::ATTRIBUTE, ['edit' => 'token']);
        $response = new Response('<div class="invalid-feedback">Required</div>', headers: ['Content-Length' => '44']);
        $this->respond($request, $response);
        self::assertSame(422, $response->getStatusCode());
        self::assertFalse($response->headers->has('Content-Length'));
        $result = json_decode((string) $response->getContent(), true);
        self::assertIsArray($result);
        self::assertSame('edit', $result['route']);
        self::assertSame(422, $result['status']);
        self::assertSame(['edit' => 'token'], $result['csrf']);
        self::assertSame(['Required'], $result['errors']);
        foreach ([401, 403, 404, 500] as $status) {
            $error = new Response('internal details', $status);
            $this->respond($request, $error);
            self::assertSame(['route' => 'edit', 'status' => $status, 'error' => Response::$statusTexts[$status]], json_decode((string) $error->getContent(), true));
        }
    }

    private function respond(Request $request, Response $response, int $type = HttpKernelInterface::MAIN_REQUEST): void
    {
        $event = new ResponseEvent(self::createStub(HttpKernelInterface::class), $request, $type, $response);
        new AdminActionListener(new AdminView())->response($event);
    }
}
