<?php

declare(strict_types=1);

namespace Pushword\Admin\Service;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Factory\EntityFactory;
use Pushword\Core\Entity\Page;
use Pushword\Core\Service\EditorialTimezone;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class PageCalendar
{
    public function __construct(
        private EditorialTimezone $timezone,
        private EntityFactory $entities,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param EntityDto<Page>       $entity
     * @param callable(int): string $editUrl
     */
    public function events(Request $request, QueryBuilder $query, EntityDto $entity, callable $editUrl): JsonResponse
    {
        $start = $this->parseBoundary($request->query->getString('start'));
        $end = $this->parseBoundary($request->query->getString('end'));
        // The largest view is one year plus the days needed to complete its first/last weeks.
        if (! $start instanceof DateTimeImmutable || ! $end instanceof DateTimeImmutable || $end <= $start || $end > $start->modify('+380 days')) {
            return new JsonResponse(['error' => 'invalidRange'], Response::HTTP_BAD_REQUEST);
        }

        $alias = $query->getRootAliases()[0];
        $query->andWhere("$alias.publishedAt >= :calendarStart AND $alias.publishedAt < :calendarEnd")
            ->setParameter('calendarStart', $start, Types::DATETIME_IMMUTABLE)
            ->setParameter('calendarEnd', $end, Types::DATETIME_IMMUTABLE)
            ->resetDQLPart('orderBy');

        $online = $this->translator->trans('adminPagePublishedAtOnline');
        $scheduled = $this->translator->trans('admin.planified');
        $now = new DateTimeImmutable();
        $events = [];
        foreach ($this->rows($query, $entity, $alias) as $page) {
            $id = $page['id'];
            $title = trim(strip_tags($page['h1'])) ?: (trim(strip_tags($page['title'])) ?: ($page['slug'] ?: (string) $id));
            $events[$id] = [
                'id' => $id,
                'title' => $title,
                'start' => $this->timezone->format($page['publishedAt'], DateTimeInterface::ATOM),
                'allDay' => false,
                'url' => $editUrl($id),
                'extendedProps' => [
                    'group' => $page['host'],
                    'state' => $page['publishedAt'] > $now ? $scheduled : $online,
                ],
            ];
        }

        return new JsonResponse(array_values($events));
    }

    /**
     * @param EntityDto<Page> $entity
     *
     * @return iterable<array{id: int, h1: string, title: string, slug: string, host: string, publishedAt: DateTimeInterface}>
     */
    private function rows(QueryBuilder $query, EntityDto $entity, string $alias): iterable
    {
        if (null === $entity->getPermission()) {
            // Avoid hydrating Markdown bodies and managed entities for a read-only feed.
            /** @var list<array{id: int, h1: string, title: string, slug: string, host: string, publishedAt: DateTimeInterface}> $rows */
            $rows = $query->select("$alias.id, $alias.h1, $alias.title, $alias.slug, $alias.host, $alias.publishedAt")->getQuery()->getArrayResult();

            yield from $rows;

            return;
        }

        // A custom entity permission can inspect any field on the actual Page instance.
        /** @var list<Page> $pages */
        $pages = $query->getQuery()->getResult();
        foreach ($this->entities->createCollection($entity, $pages) as $dto) {
            $page = $dto->getInstance();
            if ($dto->isAccessible() && $page instanceof Page && null !== $page->id && $page->publishedAt instanceof DateTimeInterface) {
                yield [
                    'id' => $page->id,
                    'h1' => $page->h1,
                    'title' => $page->title,
                    'slug' => $page->slug,
                    'host' => $page->host,
                    'publishedAt' => $page->publishedAt,
                ];
            }
        }
    }

    private function parseBoundary(string $value): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $value);
        if (false === $date || false !== DateTimeImmutable::getLastErrors()) {
            return null;
        }

        // Doctrine's datetime columns store the server wall clock without the offset.
        return $date->setTimezone(new DateTimeZone(date_default_timezone_get()));
    }
}
