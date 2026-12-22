<?php

declare(strict_types=1);

namespace Pushword\Api\EventListener;

use BackedEnum;
use DateTimeInterface;
use EasyCorp\Bundle\EasyAdminBundle\Collection\EntityCollection;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Orm\EntityPaginatorInterface;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\FieldDto;
use Pushword\Api\Routing\AdminRoutes;
use Pushword\Core\Entity\Media;
use Pushword\Core\Entity\Page;
use Stringable;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ViewEvent;

/** Reuse the authorized, filtered index before EasyAdmin renders the table and action forms. */
#[AsEventListener(priority: 10)]
final class AdminListListener
{
    public function __invoke(ViewEvent $event): void
    {
        $request = $event->getRequest();
        $route = $request->attributes->get(AdminRoutes::ORIGINAL);
        if (! \is_string($route) || 'items' !== $request->query->get('apiView')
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
            if (null === $item) {
                // EasyAdmin empties the rows this account may not see.
                continue;
            }

            $items[] = match (true) {
                $item instanceof Page => ['id' => $item->id, 'host' => $item->host, 'slug' => $item->slug, 'h1' => $item->h1],
                $item instanceof Media => ['id' => $item->id, 'filename' => $item->getFileName()],
                default => $this->displayedValues($entity),
            };
        }

        $event->setResponse(new JsonResponse([
            'route' => $route,
            'items' => $items,
            'page' => $paginator->getCurrentPage(),
            'per_page' => $paginator->getPageSize(),
            'total' => $paginator->getNumResults(),
        ]));
    }

    /**
     * What the table would show this account, before templates turn it into HTML.
     *
     * @param EntityDto<object> $entity
     *
     * @return array<string, mixed>
     */
    private function displayedValues(EntityDto $entity): array
    {
        $values = ['id' => $entity->getPrimaryKeyValue()];
        /** @var iterable<FieldDto> $fields */
        $fields = $entity->getFields() ?? [];
        foreach ($fields as $field) {
            $value = $field->getValue();
            $values[$field->getProperty()] = match (true) {
                $value instanceof DateTimeInterface => $value->format(\DATE_ATOM),
                $value instanceof BackedEnum => $value->value,
                is_iterable($value) && ! \is_array($value) => iterator_count($value),
                $value instanceof Stringable => (string) $value,
                \is_object($value), \is_resource($value) => null,
                default => $value,
            };
        }

        return $values;
    }
}
