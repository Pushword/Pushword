<?php

declare(strict_types=1);

namespace Pushword\Admin\Tests\Controller;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Factory\EntityFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Admin\Service\PageCalendar;
use Pushword\Admin\Tests\AbstractAdminTestClass;
use Pushword\Core\Entity\Page;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[Group('integration')]
final class PageCalendarTest extends AbstractAdminTestClass
{
    private const array RANGE = ['start' => '2030-03-31T00:00:00+01:00', 'end' => '2030-04-01T00:00:00+02:00'];

    /** @var list<int> */
    private array $pageIds = [];

    protected function tearDown(): void
    {
        if ([] !== $this->pageIds) {
            $em = self::getContainer()->get(EntityManagerInterface::class);
            foreach ($this->pageIds as $id) {
                $page = $em->find(Page::class, $id);
                if ($page instanceof Page) {
                    $em->remove($page);
                }
            }

            $em->flush();
        }

        parent::tearDown();
    }

    public function testCalendarSharesTheListFiltersAndLoadsOnlyEventsInItsRange(): void
    {
        $client = $this->loginUser();
        $start = $this->createPage('calendar-range-start', self::RANGE['start']);
        $draft = $this->createPage('calendar-range-draft', null);
        $this->createPage('calendar-range-before', '2030-03-30T22:59:59Z');
        $this->createPage('calendar-range-end', self::RANGE['end']);
        $this->createPage('calendar-range-other-host', self::RANGE['start'], 'pushword.piedweb.com');
        $this->createPage('another-query', self::RANGE['start']);
        $this->createPage('calendar-range-redirect', self::RANGE['start'], content: 'Location: /homepage');

        $params = ['query' => 'calendar-range', 'filters' => ['host' => ['comparison' => '=', 'value' => 'localhost.dev']]];
        $list = $client->request(Request::METHOD_GET, '/admin/page', $params);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-admin-calendar], script[src*="/calendar.js"]');

        $calendar = $client->click($list->selectLink('Calendar')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[aria-label="Page views"] [aria-current="page"]', 'Calendar');
        self::assertSelectorNotExists('table.datagrid, [data-events], .page-actions .action-delete');
        self::assertSelectorExists('.action-new');
        self::assertSelectorExists('script[src*="/calendar.js"]');
        $feed = $calendar->filter('[data-admin-calendar]')->attr('data-events-url');
        self::assertNotNull($feed);

        $client->request(Request::METHOD_GET, $feed, self::RANGE);
        self::assertResponseIsSuccessful();
        self::assertSame($params['query'], $client->getRequest()->query->get('query'));
        self::assertSame($params['filters'], $client->getRequest()->query->all('filters'));
        $events = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($events);
        self::assertCount(1, $events);
        $event = $events[0];
        self::assertIsArray($event);
        self::assertSame($start, $event['id']);
        self::assertSame('calendar-range-start', $event['title']);
        self::assertFalse($event['allDay']);
        self::assertIsString($event['start']);
        self::assertEquals(new DateTimeImmutable(self::RANGE['start']), new DateTimeImmutable($event['start']));
        self::assertIsString($event['url']);
        self::assertSame('/admin/page/'.$start.'/edit', parse_url($event['url'], \PHP_URL_PATH));
        self::assertSame(['group' => 'localhost.dev', 'state' => 'Scheduled'], $event['extendedProps']);
        self::assertStringNotContainsString('Private Markdown', (string) $client->getResponse()->getContent());

        $drafts = $client->click($calendar->selectLink('View undated drafts')->link());
        self::assertResponseIsSuccessful();
        self::assertCount(1, $drafts->filter('tr[data-id]'));
        self::assertSelectorExists('tr[data-id="'.$draft.'"]');
        self::assertSame($params['query'], $client->getRequest()->query->get('query'));
        self::assertSame($params['filters'] + ['publishedAt' => 'null'], $client->getRequest()->query->all('filters'));

        $client->click($drafts->selectLink('Calendar')->link());
        self::assertResponseIsSuccessful();
        self::assertSame($params['filters'], $client->getRequest()->query->all('filters'));
    }

    public function testCalendarAcceptsItsMaximumRangeWhenThereAreNoMatchingPages(): void
    {
        $client = $this->loginUser();
        $client->request(Request::METHOD_GET, '/admin/page', [
            'start' => '2025-01-01T00:00:00Z',
            'end' => '2026-01-16T00:00:00Z',
            'view' => 'calendar',
            'calendarFeed' => 1,
            'query' => 'calendar-without-any-matching-pages',
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame('[]', $client->getResponse()->getContent());
    }

    /** @param array<string, string> $range */
    #[DataProvider('invalidRanges')]
    public function testCalendarRejectsInvalidRanges(array $range): void
    {
        $client = $this->loginUser();
        $client->request(Request::METHOD_GET, '/admin/page', $range + ['view' => 'calendar', 'calendarFeed' => 1]);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        self::assertJsonStringEqualsJsonString('{"error":"invalidRange"}', (string) $client->getResponse()->getContent());
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function invalidRanges(): iterable
    {
        yield 'missing start' => [['end' => self::RANGE['end']]];
        yield 'missing end' => [['start' => self::RANGE['start']]];
        yield 'normalized date' => [['start' => '2030-02-31T00:00:00Z', 'end' => self::RANGE['end']]];
        yield 'inverted bounds' => [['start' => self::RANGE['end'], 'end' => self::RANGE['start']]];
        yield 'equal bounds' => [['start' => self::RANGE['end'], 'end' => self::RANGE['end']]];
        yield 'more than a calendar year' => [['start' => self::RANGE['start'], 'end' => '2032-01-01T00:00:00Z']];
    }

    public function testCalendarRespectsAConfiguredEntityPermission(): void
    {
        $this->loginUser();
        $date = '2000-01-01T12:00:00Z';
        $withTitle = $this->createPage('calendar-permission-title', $date, h1: ' <em> </em> ', title: ' <em>Editorial title</em> ');
        $withSlug = $this->createPage('calendar-permission-slug', $date, h1: '');
        $withoutTitle = $this->createPage('', $date, h1: '');
        $factory = self::getContainer()->get(EntityFactory::class);
        $calendar = self::getContainer()->get(PageCalendar::class);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        // Older rows can have an empty slug. Current writes assign one automatically.
        $em->getConnection()->update('page', ['slug' => ''], ['id' => $withoutTitle]);
        $em->clear();
        $query = $em->createQueryBuilder()
            ->select('p')->from(Page::class, 'p')->where('p.id IN (:ids)')->setParameter('ids', [$withTitle, $withSlug, $withoutTitle]);
        $request = new Request(['start' => '2000-01-01T00:00:00Z', 'end' => '2000-02-01T00:00:00Z']);
        $editUrl = static fn (int $id): string => '/admin/page/'.$id.'/edit';

        foreach ([null, 'ROLE_EDITOR'] as $permission) {
            $visible = $calendar->events($request, clone $query, $factory->create(Page::class, entityPermission: $permission), $editUrl);
            $events = json_decode((string) $visible->getContent(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsArray($events);
            $titles = array_column($events, 'title', 'id');
            self::assertCount(3, $titles);
            self::assertSame('Editorial title', $titles[$withTitle]);
            self::assertSame('calendar-permission-slug', $titles[$withSlug]);
            self::assertSame((string) $withoutTitle, $titles[$withoutTitle]);
            self::assertIsArray($events[0]);
            self::assertSame(['group' => 'localhost.dev', 'state' => 'Online'], $events[0]['extendedProps']);
        }

        $hidden = $calendar->events($request, clone $query, $factory->create(Page::class, entityPermission: 'ROLE_NO_CALENDAR_ACCESS'), $editUrl);
        self::assertSame('[]', $hidden->getContent());
    }

    private function createPage(
        string $slug,
        ?string $date,
        string $host = 'localhost.dev',
        string $content = 'Private Markdown',
        ?string $h1 = null,
        string $title = '',
    ): int {
        $page = new Page();
        $page->host = $host;
        $page->locale = 'en';
        $page->slug = $slug;
        $page->h1 = $h1 ?? '<em> '.$slug.' </em>';
        $page->title = $title;
        $page->mainContent = $content;
        $page->publishedAt = null === $date ? null : new DateTime($date)->setTimezone(new DateTimeZone(date_default_timezone_get()));

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($page);
        $em->flush();
        self::assertNotNull($page->id);
        $this->pageIds[] = $page->id;

        return $page->id;
    }
}
