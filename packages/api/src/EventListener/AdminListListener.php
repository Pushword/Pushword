<?php

declare(strict_types=1);

namespace Pushword\Api\EventListener;

use EasyCorp\Bundle\EasyAdminBundle\Collection\EntityCollection;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Orm\EntityPaginatorInterface;
use Pushword\Api\Routing\AdminRoutes;
use Pushword\Core\Entity\Media;
use Pushword\Core\Entity\Page;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ViewEvent;

/** Reuse the authorized, filtered index before EasyAdmin renders the table and action forms. */
#[AsEventListener(priority: 10)]
final class AdminListListener
{
    public const array ROUTES = ['admin_page_index', 'admin_media_index'];

    public function __invoke(ViewEvent $event): void
    {
        $request = $event->getRequest();
        $route = $request->attributes->get(AdminRoutes::ORIGINAL);
        if (! \in_array($route, self::ROUTES, true) || 'items' !== $request->query->get('apiView')
            || 'text/html' === ($request->getAcceptableContentTypes()[0] ?? null)) {
            return;
        }

        $view = $event->getControllerResult();
        if (! $view instanceof KeyValueStore) {
            return;
        }

        $entities = $view->get('entities');
        $paginator = $view->get('paginator');
        if (! $entities instanceof EntityCollection || ! $paginator instanceof EntityPaginatorInterface) {
            return;
        }

        $items = [];
        foreach ($entities as $entity) {
            $item = $entity->getInstance();
            if ($item instanceof Page) {
                $items[] = ['id' => $item->id, 'host' => $item->host, 'slug' => $item->slug, 'h1' => $item->h1];
            } elseif ($item instanceof Media) {
                $items[] = ['id' => $item->id, 'filename' => $item->getFileName()];
            }
        }

        $event->setResponse(new JsonResponse([
            'route' => $route,
            'items' => $items,
            'page' => $paginator->getCurrentPage(),
            'per_page' => $paginator->getPageSize(),
            'total' => $paginator->getNumResults(),
        ]));
    }
}
