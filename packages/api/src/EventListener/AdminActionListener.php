<?php

declare(strict_types=1);

namespace Pushword\Api\EventListener;

use Pushword\Api\Routing\AdminRoutes;
use Pushword\Api\Security\AdminActionTokens;
use Pushword\Api\Service\AdminView;
use Pushword\Core\Security\ApiTokenStore;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

final readonly class AdminActionListener
{
    public function __construct(private AdminView $view)
    {
    }

    // Immediately after routing, before the locale subscriber, firewall and EasyAdmin.
    #[AsEventListener(priority: 31)]
    public function request(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $original = $request->attributes->get(AdminRoutes::ORIGINAL);
        if (! \is_string($original)) {
            return;
        }

        if (null === ApiTokenStore::bearer($request)) {
            $event->setResponse(new JsonResponse(['error' => 'unauthenticated'], Response::HTTP_UNAUTHORIZED));

            return;
        }

        // Keep the canonical path and route for site ACLs, the named-token firewall,
        // switch-user, form actions, locks and extension listeners.
        $path = $request->getPathInfo();
        if ('/api/admin' !== $path && ! str_starts_with($path, '/api/admin/')) {
            $event->setResponse(new JsonResponse(['error' => 'invalid_path'], Response::HTTP_BAD_REQUEST));

            return;
        }

        $this->restoreAdminRequest($request, $original);
        if ('json' === $request->getContentTypeFormat() && '' !== $request->getContent()) {
            // Resolve the HTTP method before adding fields from the JSON body.
            $request->getMethod();

            try {
                $request->request->replace($request->toArray());
            } catch (JsonException) {
                $event->setResponse(new JsonResponse(['error' => 'invalid_json'], Response::HTTP_BAD_REQUEST));
            }
        }
    }

    private function restoreAdminRequest(Request $request, string $original): void
    {
        $uri = $request->getRequestUri();
        $offset = \strlen(explode('?', $uri, 2)[0]) - \strlen($request->getPathInfo());
        $server = $request->server->all();
        $server['REQUEST_URI'] = substr_replace($uri, '', $offset, 4);
        $headers = $request->headers->all();
        $attributes = $request->attributes->all();
        $attributes['_route'] = $original;
        $attributes['_route_params'] = $request->attributes->all('_route_params');
        unset($attributes['_route_params'][AdminRoutes::ORIGINAL]);
        $request->initialize(
            $request->query->all(),
            $request->request->all(),
            $attributes,
            $request->cookies->all(),
            $request->files->all(),
            $server,
            $request->getContent(),
        );
        $request->headers->replace($headers);
    }

    #[AsEventListener(priority: 5)]
    public function response(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (! $request->attributes->has(AdminRoutes::ORIGINAL) || ! $event->isMainRequest()) {
            return;
        }

        $response = $event->getResponse();
        $response->headers->set('Cache-Control', 'private, no-store');
        $html = $response->getContent();
        $type = $response->headers->get('Content-Type', 'text/html');
        if (false === $html || ! str_starts_with($type, 'text/html') || $response->isEmpty()
            || 'text/html' === ($request->getAcceptableContentTypes()[0] ?? null)) {
            return;
        }

        $data = ['route' => $request->attributes->get(AdminRoutes::ORIGINAL), 'status' => $response->getStatusCode()];
        if ($response->isRedirect()) {
            $data['redirect'] = AdminView::url($request, (string) $response->headers->get('Location'));
            if ($request->hasSession(true) && ($session = $request->getSession()) instanceof FlashBagAwareSessionInterface) {
                $data['messages'] = $session->getFlashBag()->all();
            }

            $response->headers->remove('Location');
            $response->setStatusCode(Response::HTTP_OK);
        } elseif ($response->isServerError() || \in_array($response->getStatusCode(), [401, 403, 404], true)) {
            $data['error'] = Response::$statusTexts[$response->getStatusCode()] ?? 'Error';
        } else {
            $data += $this->view->describe($request, $html);
            $data['csrf'] = $request->attributes->all(AdminActionTokens::ATTRIBUTE);
            if ([] !== $data['errors'] && $response->isSuccessful() && ! $request->isMethodSafe()) {
                $data['status'] = Response::HTTP_UNPROCESSABLE_ENTITY;
                $response->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        $response->headers->remove('Content-Length');
        $response->headers->set('Content-Type', 'application/json');
        $response->setContent(json_encode($data, JsonResponse::DEFAULT_ENCODING_OPTIONS | \JSON_THROW_ON_ERROR));
    }
}
