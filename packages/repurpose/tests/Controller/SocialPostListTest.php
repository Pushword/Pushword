<?php

declare(strict_types=1);

namespace Pushword\Repurpose\Tests\Controller;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Entity\User;
use Pushword\Repurpose\Entity\SocialPost;
use Pushword\Repurpose\Service\CarouselFactory;
use Pushword\Repurpose\Service\CreatorResolverInterface;
use Pushword\Repurpose\Service\SlideRenderer;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[Group('integration')]
final class SocialPostListTest extends WebTestCase
{
    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private User $user;

    private SocialPost $post;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();

        $this->em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        /** @var class-string<User> $userClass */
        $userClass = self::getContainer()->getParameter('pw.entity_user');
        $this->user = new $userClass();
        $this->user->email = 'social-post-list-'.uniqid().'@example.com';
        $this->user->setPassword('hashed-password');
        $this->user->setRoles(['ROLE_ADMIN']);

        $this->em->persist($this->user);

        $this->post = new SocialPost();
        $this->post->host = 'social-post-list.example';
        $this->post->spec = [
            'page' => 'blog/cover-'.uniqid(),
            'network' => 'linkedin',
            'format' => 'linkedin-4-5',
            'slides' => [['title' => 'The cover'], ['title' => 'The second slide']],
        ];
        $this->em->persist($this->post);
        $this->em->flush();

        $this->client->loginUser($this->user);
    }

    protected function tearDown(): void
    {
        $em = $this->client->getContainer()->get('doctrine.orm.default_entity_manager');
        foreach ([$em->find(SocialPost::class, $this->post->id), $em->find($this->user::class, $this->user->id)] as $entity) {
            if (null !== $entity) {
                $em->remove($entity);
            }
        }

        $em->flush();
        parent::tearDown();
    }

    public function testListPutsStatusFirstAndOffersCoverPreview(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/social-post', ['query' => $this->post->page]);

        self::assertResponseIsSuccessful();
        self::assertSame('Status', trim($crawler->filter('thead th[data-column]')->first()->text()));
        self::assertSame(['status', 'id', 'plannedAt', 'updatedAt'], $crawler->filter('thead th[data-column]')->each(static fn (Crawler $node): ?string => $node->attr('data-column')));
        self::assertSame('Carousel', trim($crawler->filter('thead th[data-column="id"]')->text()));
        self::assertSelectorNotExists('thead th[data-column="id"] a');
        self::assertStringContainsString('sort%5BupdatedAt%5D=ASC', (string) $crawler->filter('th[data-column="updatedAt"].sorted a')->attr('href'));
        $row = $crawler->filter('tr[data-id="'.$this->post->id.'"]');
        self::assertCount(1, $row);
        self::assertSame('status', $row->filter('td[data-column]')->first()->attr('data-column'));
        $summary = $row->filter('td[data-column="id"]');
        self::assertSame('The cover', $summary->filter('a.pw-list-title')->text());
        self::assertSame('/admin/repurpose/studio/'.$this->post->id, $summary->filter('a.pw-list-title')->attr('href'));
        self::assertStringContainsString('linkedin · '.$this->post->host, $summary->text());
        self::assertStringContainsString($this->post->page, $summary->text());
        $trigger = $row->filter('button[data-bs-toggle="modal"]');
        self::assertSame('Preview the cover of '.$this->post->page.' · linkedin', $trigger->attr('aria-label'));
        self::assertSame('/admin/repurpose/'.$this->post->id.'/cover.svg?v='.$this->post->version, $trigger->filter('img')->attr('src'));
        $modal = $crawler->filter((string) $trigger->attr('data-bs-target'));
        self::assertSame($modal->filter('h2')->attr('id'), $modal->attr('aria-labelledby'));
        self::assertSame('/admin/repurpose/'.$this->post->id.'/cover.svg?v='.$this->post->version, $modal->filter('img')->attr('src'));
        self::assertCount(2, $modal->filter('[data-bs-dismiss="modal"]'));
        self::assertSame('/admin/repurpose/studio/'.$this->post->id, $modal->filter('a')->attr('href'));
        $actions = $row->filter('td.actions');
        $studio = $actions->filter('a.action-edit:not(.dropdown-item)[aria-label="Studio"]');
        self::assertSame('Studio', $studio->text());
        $delete = $actions->filter('.pw-row-menu .dropdown-item[data-action-name="delete"][data-action-confirmation="true"]');
        self::assertCount(1, $delete);
        self::assertSame('/admin/social-post/'.$this->post->id.'/delete', parse_url($delete->attr('formaction') ?? '', \PHP_URL_PATH));
        self::assertCount(0, $actions->filter('.action-delete:not(.dropdown-item)'));

        $this->client->click($studio->link());
        self::assertResponseRedirects('/admin/repurpose/studio/'.$this->post->id);
    }

    #[DataProvider('statusBadges')]
    public function testStatusIsShownWithItsLabelAndBadge(string $status, string $label, string $color): void
    {
        $this->post->spec = [...$this->post->spec, 'status' => $status];
        $this->em->flush();

        $this->client->request(Request::METHOD_GET, '/admin/social-post', ['query' => $this->post->page]);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('td[data-column="status"] .badge-'.$color, $label);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function statusBadges(): iterable
    {
        yield 'draft' => ['draft', 'Draft', 'warning'];
        yield 'planned' => ['planned', 'Planned', 'info'];
        yield 'posted' => ['posted', 'Posted', 'success'];
    }

    public function testAnEditorCanOpenTheStudioWithoutADeleteMenu(): void
    {
        $this->user->setRoles(['ROLE_EDITOR']);
        $this->em->flush();
        $this->client->loginUser($this->user);

        $this->client->request(Request::METHOD_GET, '/admin/social-post', ['query' => $this->post->page]);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('td.actions a.action-edit');
        self::assertSelectorNotExists('td.actions .pw-row-menu, td.actions .action-delete');
    }

    public function testCalendarSwitchPreservesSearchAndShowsThePlannedInstant(): void
    {
        $title = 'Planned <carousel> & notes';
        $this->post->spec = [
            ...$this->post->spec,
            'plannedAt' => '2030-03-31T10:30:00+02:00',
            'slides' => [['title' => $title]],
            'status' => 'planned',
        ];
        $this->em->flush();
        $this->em->detach($this->post);

        $query = $this->post->page;
        $filters = ['network' => ['comparison' => '=', 'value' => $this->post->network]];
        $list = $this->client->request(Request::METHOD_GET, '/admin/social-post', ['query' => $query, 'filters' => $filters]);
        self::assertResponseIsSuccessful();
        $views = '[role="group"][aria-label="Carousel views"]';
        self::assertSelectorTextSame($views.' [aria-current="page"]', 'List');
        self::assertSelectorNotExists('[data-admin-calendar]');

        $calendar = $this->client->click($list->filter($views)->selectLink('Calendar')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame($views.' [aria-current="page"]', 'Calendar');
        self::assertSelectorNotExists('table.datagrid');
        self::assertSame($query, $this->client->getRequest()->query->get('query'));
        self::assertSame($filters, $this->client->getRequest()->query->all('filters'));

        $data = $calendar->filter('[data-admin-calendar]');
        self::assertNull($data->attr('data-create-url'));
        $events = json_decode((string) $data->attr('data-events'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($events);
        self::assertCount(1, $events);
        $event = $events[0];
        self::assertIsArray($event);
        self::assertSame($this->post->id, $event['id']);
        self::assertSame($title, $event['title']);
        self::assertIsString($event['start']);
        self::assertSame('2030-03-31T08:30:00+00:00', new DateTimeImmutable($event['start'])->setTimezone(new DateTimeZone('UTC'))->format(\DATE_ATOM));
        self::assertSame('/admin/repurpose/studio/'.$this->post->id, $event['url']);
        self::assertSame(['group' => 'linkedin', 'source' => $this->post->host, 'state' => 'Planned'], $event['extendedProps']);
        self::assertSelectorNotExists('.pw-calendar-undated');

        $this->client->click($calendar->filter($views)->selectLink('List')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('tr[data-id="'.$this->post->id.'"]');
        self::assertSame($query, $this->client->getRequest()->query->get('query'));
        self::assertSame($filters, $this->client->getRequest()->query->all('filters'));
    }

    public function testCalendarListsUndatedDraftsAndHonorsFilters(): void
    {
        $params = ['view' => 'calendar', 'query' => $this->post->page];
        $this->client->request(Request::METHOD_GET, '/admin/social-post', $params);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-admin-calendar]');
        self::assertSelectorTextContains('.pw-calendar-undated p', 'set its planned date in Studio');
        self::assertSelectorTextSame('.pw-calendar-undated a', 'The cover');
        self::assertSelectorExists('.pw-calendar-undated a[href="/admin/repurpose/studio/'.$this->post->id.'"]');

        $params['filters'] = ['network' => ['comparison' => '=', 'value' => 'instagram']];
        $empty = $this->client->request(Request::METHOD_GET, '/admin/social-post', $params);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-admin-calendar], .pw-calendar-undated');
        self::assertSelectorTextSame('.pw-empty-state__title', 'No result');

        $this->client->click($empty->selectLink('Clear search and filters')->link());

        self::assertResponseIsSuccessful();
        self::assertSame('calendar', $this->client->getRequest()->query->get('view'));
        self::assertSame([], $this->client->getRequest()->query->all('filters'));
        self::assertSelectorExists('.pw-calendar-undated a[href="/admin/repurpose/studio/'.$this->post->id.'"]');
    }

    public function testUntitledPageCarouselFallsBackToItsSource(): void
    {
        $this->post->spec = [...$this->post->spec, 'slides' => [['title' => '   ']]];
        $this->em->flush();

        $this->client->request(Request::METHOD_GET, '/admin/social-post', ['query' => $this->post->page]);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('a.pw-list-title', $this->post->page);
    }

    public function testStandaloneCarouselShowsItsTitleAndStandaloneContext(): void
    {
        $this->post->spec = [...$this->post->spec, 'page' => 'standalone/'.uniqid()];
        $this->em->flush();

        $this->client->request(Request::METHOD_GET, '/admin/social-post', ['query' => $this->post->page]);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('a.pw-list-title', 'The cover');
        self::assertSelectorTextContains('td[data-column="id"]', 'Standalone carousel');

        $this->post->spec = [...$this->post->spec, 'slides' => []];
        $this->em->flush();
        $this->client->request(Request::METHOD_GET, '/admin/social-post', ['query' => $this->post->page]);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('a.pw-list-title', 'Untitled carousel');
        self::assertSelectorNotExists('button[data-bs-target^="#repurpose-cover-"]');
    }

    public function testCarouselTitleIsEscaped(): void
    {
        $title = '<script>alert("title")</script>';
        $this->post->spec = [...$this->post->spec, 'slides' => [['title' => $title]]];
        $this->em->flush();

        $this->client->request(Request::METHOD_GET, '/admin/social-post', ['query' => $this->post->page]);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('a.pw-list-title', $title);
        self::assertSelectorNotExists('a.pw-list-title script');
    }

    public function testGroupedMetadataRemainsSearchable(): void
    {
        foreach ([$this->post->host, $this->post->network] as $query) {
            $this->client->request(Request::METHOD_GET, '/admin/social-post', ['query' => $query]);

            self::assertResponseIsSuccessful();
            self::assertSelectorExists('tr[data-id="'.$this->post->id.'"]');
        }
    }

    public function testMetadataFiltersAndDateSortingRemainAvailable(): void
    {
        $filters = [
            'host' => ['comparison' => '=', 'value' => $this->post->host],
            'network' => ['comparison' => '=', 'value' => $this->post->network],
        ];
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/social-post', ['filters' => $filters, 'sort' => ['plannedAt' => 'ASC']]);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('tr[data-id="'.$this->post->id.'"]');
        self::assertStringContainsString('sort%5BplannedAt%5D=DESC', (string) $crawler->filter('th[data-column="plannedAt"] a')->attr('href'));
        self::assertSelectorExists('th[data-column="updatedAt"] a');

        $filters['network']['value'] = 'instagram';
        $this->client->request(Request::METHOD_GET, '/admin/social-post', ['filters' => $filters]);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('tr[data-id="'.$this->post->id.'"]');
    }

    public function testEmptyHostDoesNotLeaveAMetadataSeparator(): void
    {
        $this->post->host = '';
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/social-post', ['query' => $this->post->page]);

        self::assertResponseIsSuccessful();
        self::assertSame('linkedin', $crawler->filter('td[data-column="id"] a.pw-list-title + div')->text());
    }

    public function testCoverMatchesTheCanonicalFirstSlideWithoutChangingThePost(): void
    {
        $spec = $this->post->spec;
        $container = self::getContainer();
        $carousel = $container->get(CarouselFactory::class)->fromArray($spec);
        $creator = $container->get(CreatorResolverInterface::class)->resolve($carousel, $this->post->host);
        $expected = $container->get(SlideRenderer::class)->renderSlide($carousel, 0, $creator);

        $this->client->request(Request::METHOD_GET, '/admin/repurpose/'.$this->post->id.'/cover.svg');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/svg+xml');
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('private'));
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertSame($expected, $this->client->getResponse()->getContent());
        $this->em->refresh($this->post);
        self::assertSame($spec, $this->post->spec);
    }

    public function testEmptyCarouselHasNoPreviewTrigger(): void
    {
        $this->post->spec = [...$this->post->spec, 'slides' => []];
        $this->em->flush();

        $this->client->request(Request::METHOD_GET, '/admin/social-post', ['query' => $this->post->page]);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('td[data-column="id"]', 'No slides');
        self::assertSelectorTextSame('a.pw-list-title', $this->post->page);
        self::assertSelectorNotExists('button[data-bs-target^="#repurpose-cover-"]');

        $this->client->request(Request::METHOD_GET, '/admin/repurpose/'.$this->post->id.'/cover.svg');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testCoverReflectsSavedEdits(): void
    {
        $url = '/admin/repurpose/'.$this->post->id.'/cover.svg';
        $this->client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        $original = $this->client->getResponse()->getContent();

        $this->post->spec = [...$this->post->spec, 'slides' => [['title' => 'The updated cover']]];
        $this->em->flush();
        $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseIsSuccessful();
        self::assertNotSame($original, $this->client->getResponse()->getContent());
        $svg = new Crawler((string) $this->client->getResponse()->getContent());
        $text = $svg->filter('text')->each(static fn (Crawler $node): string => $node->text());
        self::assertStringContainsString('The updated cover', implode(' ', $text));
    }

    public function testMissingCarouselReturnsNotFound(): void
    {
        $this->client->request(Request::METHOD_GET, '/admin/repurpose/2147483647/cover.svg');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testCoverRequiresAuthentication(): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request(Request::METHOD_GET, '/admin/repurpose/'.$this->post->id.'/cover.svg');

        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testCoverRequiresTheAdminRole(): void
    {
        $this->user->setRoles(['ROLE_USER']);
        $this->em->flush();
        $this->client->loginUser($this->user);

        $this->client->request(Request::METHOD_GET, '/admin/repurpose/'.$this->post->id.'/cover.svg');

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }
}
