<?php

declare(strict_types=1);

namespace Pushword\Repurpose\Tests\Controller;

use DateTime;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Override;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Collaboration\LiveWrite;
use Pushword\Core\Entity\User;
use Pushword\Repurpose\Entity\SocialPost;
use Pushword\Repurpose\Entity\SocialPostRevision;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[Group('integration')]
final class RepurposeHistoryControllerTest extends WebTestCase
{
    private const string HOST = 'repurpose-history-test.example';

    private KernelBrowser $client;

    private string $email;

    private string $token;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->email = 'repurpose-history-'.uniqid().'@example.com';
        $this->token = bin2hex(random_bytes(32));

        /** @var class-string<User> $userClass */
        $userClass = self::getContainer()->getParameter('pw.entity_user');
        $user = new $userClass();
        $user->email = $this->email;
        $user->apiToken = $this->token;
        $user->setPassword('hashed-password');
        $user->setRoles(['ROLE_ADMIN', 'ROLE_EDITOR']);
        $this->entityManager()->persist($user);
        $this->entityManager()->flush();
        $this->client->loginUser($user);
    }

    protected function tearDown(): void
    {
        $manager = $this->entityManager();
        foreach ($manager->getRepository(SocialPost::class)->findBy(['host' => self::HOST]) as $post) {
            $manager->remove($post);
        }

        /** @var class-string<User> $userClass */
        $userClass = self::getContainer()->getParameter('pw.entity_user');
        $user = $manager->getRepository($userClass)->findOneBy(['email' => $this->email]);
        if (null !== $user) {
            $manager->remove($user);
        }

        $manager->flush();
        parent::tearDown();
    }

    public function testStudioAndApiWritesCanBeComparedAndRestored(): void
    {
        $post = $this->createPost('article');
        $studio = '/admin/repurpose/studio/'.$post->id;
        $history = $studio.'/history';

        $this->client->request(Request::METHOD_GET, $studio);
        self::assertSelectorExists('a[href="'.$history.'"][target="_blank"]');
        $this->client->clickLink('Version history');
        self::assertSelectorTextContains('.empty', 'Previous versions will appear here');

        $editedSlide = ['title' => 'Edited <script>headline</script>'];
        $studioSpec = [...$post->spec, 'slides' => [$editedSlide]];
        $second = $this->save($studio.'/save', $studioSpec, $post->revision());
        self::assertSame($second, $this->save($studio.'/save', $studioSpec, $second));

        $apiSpec = [
            ...$studioSpec,
            'status' => 'posted',
            'caption' => 'API caption',
            'slides' => [$editedSlide, ['title' => 'Café / chalet']],
        ];
        $this->client->jsonRequest(Request::METHOD_PUT, '/api/repurpose/'.self::HOST.'/linkedin/article', $apiSpec, [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
            'HTTP_IF_MATCH' => $second,
        ]);
        self::assertResponseIsSuccessful();

        $original = $this->client->request(Request::METHOD_GET, $history.'?version=1');
        self::assertResponseIsSuccessful();
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertSelectorTextContains('[aria-current="page"] time', '2024');
        self::assertSelectorTextSame('th[scope="col"]#selected-version', 'Version 1');
        self::assertSelectorTextSame('th[scope="col"]#compared-version', 'Current version');
        self::assertSame(['Slide 1 Changed', 'Title', 'Slide 2 Added', 'Status', 'Caption'], $original->filter('.field-name')->each(static fn (Crawler $field): string => $field->text()));
        self::assertSelectorTextContains('.comparison', 'Edited <script>headline</script>');
        self::assertSelectorNotExists('.values script');
        self::assertSelectorTextContains('.missing', 'No slide');
        self::assertSelectorNotExists('.values pre');
        $pictures = $original->filter('.values img')->each(static fn (Crawler $image): ?string => $image->attr('src'));
        self::assertSame([
            '/admin/repurpose/'.$post->id.'/1/slide-0.svg',
            '/admin/repurpose/'.$post->id.'/current/slide-0.svg',
            '/admin/repurpose/'.$post->id.'/current/slide-1.svg',
        ], $pictures);
        self::assertSelectorExists('img[alt="Slide 2, Current version"][width="1080"][height="1350"]');
        self::assertSame(['Original', 'Edited', 'chalet'], array_map($this->wordOfThePicture(...), $pictures));
        $this->client->request(Request::METHOD_GET, $history.'?version=1');

        $this->client->submitForm('Compare', ['compare' => '2'], Request::METHOD_GET);
        self::assertSelectorTextContains('#compared-version', 'Version 2');
        $title = 'th[scope="row"]:contains("Title")';
        self::assertSelectorTextSame($title.' + td', 'Version 1 Original headline');
        self::assertSelectorTextSame($title.' + td + td', 'Version 2 Edited <script>headline</script>');
        self::assertSelectorCount(2, 'th[scope="row"]');
        self::assertSelectorTextContains('#restore-hint', 'Draft');

        $this->client->submitForm('Restore version 1');
        self::assertResponseRedirects($studio, Response::HTTP_SEE_OTHER);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.studio-restored', 'Carousel version restored.');

        $persisted = $this->entityManager()->find(SocialPost::class, $post->id);
        self::assertInstanceOf(SocialPost::class, $persisted);
        self::assertSame($post->spec, $persisted->spec);
        self::assertSame('draft', $persisted->status);
        self::assertSame(4, $persisted->version);

        $versions = $this->entityManager()->getRepository(SocialPostRevision::class);
        self::assertSame([3, 2, 1], array_keys($versions->datesFor($persisted)));
        self::assertSame($apiSpec, $versions->findFor($persisted, 3)?->spec);

        $connection = $this->entityManager()->getConnection();
        $blob = $connection->fetchOne('SELECT spec FROM social_post_revision WHERE post_id = ? AND version = ?', [$post->id, 3]);
        $compressed = \is_resource($blob) ? stream_get_contents($blob) : $blob;
        self::assertIsString($compressed);
        self::assertSame(gzcompress(json_encode($apiSpec, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION), 1), $compressed);

        $currentJson = $connection->fetchOne('SELECT spec FROM social_post WHERE id = ?', [$post->id]);
        self::assertIsString($currentJson);
        self::assertSame($post->spec, json_decode($currentJson, true, flags: \JSON_THROW_ON_ERROR));

        $this->client->request(Request::METHOD_GET, $history.'?version=1');
        self::assertSelectorTextContains('.empty', 'These versions contain the same values.');
        self::assertSelectorNotExists('table');
        self::assertSelectorNotExists('form[method="post"]');
        self::assertSelectorTextContains('summary', 'View source of version 1');
    }

    public function testARestorationSaysWhereItComesFromUntilTheNextEditAndCanBeUndone(): void
    {
        $post = $this->createPost('article');
        $studio = '/admin/repurpose/studio/'.$post->id;
        $second = [...$post->spec, 'caption' => 'Second'];
        $this->save($studio.'/save', $second, $post->revision());

        $this->client->request(Request::METHOD_GET, $studio.'/history');
        self::assertSelectorTextNotContains('.versions', 'Restored from');
        $this->client->submitForm('Restore version 1');
        $this->client->followRedirect();
        $undo = $this->client->getCrawler()->filter('form.studio-restored')->form();

        $this->client->request(Request::METHOD_GET, $studio.'/history');
        self::assertSelectorTextContains('.versions li:first-child', 'Restored from version 1');
        self::assertSelectorCount(1, '.versions small');

        $this->client->submit($undo);
        self::assertResponseRedirects($studio, Response::HTTP_SEE_OTHER);
        $restored = $this->entityManager()->find(SocialPost::class, $post->id);
        self::assertInstanceOf(SocialPost::class, $restored);
        self::assertSame($second, $restored->spec);
        self::assertSame(2, $restored->restoredFrom);
        self::assertArrayNotHasKey('restoredFrom', $restored->spec);

        $this->save($studio.'/save', [...$second, 'caption' => 'Fifth'], $restored->revision());
        $this->client->request(Request::METHOD_GET, $studio.'/history');
        self::assertSame(
            ['Restored from version 2', 'Restored from version 1'],
            $this->client->getCrawler()->filter('.versions small')->each(static fn (Crawler $label): string => $label->text()),
        );
        self::assertSelectorNotExists('.versions li:first-child small');
        self::assertNull($this->entityManager()->find(SocialPost::class, $post->id)?->restoredFrom);
    }

    public function testRestoringTheSameValuesWritesNothing(): void
    {
        $post = $this->createPost('article');
        $studio = '/admin/repurpose/studio/'.$post->id;
        $original = $post->spec;
        $revision = $this->save($studio.'/save', [...$original, 'caption' => 'Second'], $post->revision());
        $this->client->request(Request::METHOD_GET, $studio.'/history');
        $form = $this->client->getCrawler()->selectButton('Restore version 1')->form();
        $form['revision'] = $this->save($studio.'/save', $original, $revision);

        $this->client->submit($form);
        self::assertResponseRedirects($studio.'/history?version=1', Response::HTTP_SEE_OTHER);
        $this->client->followRedirect();
        self::assertAnySelectorTextContains('[role="alert"]', 'These versions contain the same values.');
        self::assertSame(3, $this->entityManager()->find(SocialPost::class, $post->id)?->version);
    }

    public function testTheComparisonDistinguishesMissingAndEmptyValuesAndShowsTheRestoredStatus(): void
    {
        $post = $this->createPost('article');
        $post->spec = [...$post->spec, 'status' => 'planned', 'caption' => ''];
        $this->entityManager()->flush();
        $post->spec = [...$post->spec, 'status' => 'posted', 'caption' => '0'];
        $this->entityManager()->flush();

        $history = '/admin/repurpose/studio/'.$post->id.'/history?version=2';
        $this->client->request(Request::METHOD_GET, $history.'&compare=1');
        $caption = 'th[scope="row"]:contains("Caption")';
        self::assertSelectorTextSame($caption.' + td', 'Version 2 Empty');
        self::assertSelectorTextSame($caption.' + td + td', 'Version 1 Not set');
        self::assertSelectorTextContains('#restore-hint', 'Planned');

        $this->client->request(Request::METHOD_GET, $history);
        self::assertSelectorTextSame($caption.' + td + td', 'Current version 0');
    }

    public function testValuesAreToldAsTheStudioNamesThem(): void
    {
        $post = $this->createPost('article');
        $post->spec = [
            ...$post->spec,
            'plannedAt' => '2027-01-12T09:30',
            'creatorOnSlides' => 'intro-outro',
            'palette' => ['bg' => '#0b5ed7'],
            'unheardOf' => 'kept as it is',
            'background' => 'hexagon',
            'slides' => [['title' => 'Original headline', 'swipe' => true, 'textScale' => 1.2, 'image' => ['media' => '1.jpg', 'zoom' => 1.8]]],
        ];
        $this->entityManager()->flush();

        $this->client->request(Request::METHOD_GET, '/admin/repurpose/studio/'.$post->id.'/history');
        self::assertResponseIsSuccessful();
        foreach ([
            'Planned for' => 'Tuesday, January 12, 2027 at 9:30',
            'Author shown on' => 'First and last slides',
            'Colours · Background' => '#0b5ed7',
            'Background effect' => 'Honeycomb',
            'unheardOf' => 'kept as it is',
            'Swipe hint' => 'Yes',
            'Image · File' => '1.jpg',
            'Fine tuning' => 'Text scale: 1.2 Image · Zoom: 1.8',
        ] as $field => $value) {
            $row = 'th[scope="row"]:contains("'.$field.'")';
            self::assertStringStartsWith('Version 1 ', $this->textOf($row.' + td'));
            self::assertStringStartsWith('Current version '.$value, $this->textOf($row.' + td + td'));
        }

        self::assertSelectorExists('.swatch[style="background: #0b5ed7"]');
    }

    public function testAnEditorGoesBackToAVersion(): void
    {
        $post = $this->createPost('article');
        $post->spec = [...$post->spec, 'caption' => 'Second'];
        $this->entityManager()->flush();
        $user = $this->entityManager()->getRepository(User::class)->findOneBy(['email' => $this->email]);
        self::assertInstanceOf(User::class, $user);
        $user->setRoles(['ROLE_EDITOR']);
        $this->entityManager()->flush();
        $this->client->loginUser($user);

        $history = '/admin/repurpose/studio/'.$post->id.'/history';
        $this->client->request(Request::METHOD_GET, $history);
        self::assertSelectorTextContains('.comparison', 'Second');

        $this->client->submit($this->client->request(Request::METHOD_GET, $history.'?version=1')->filter('form.restore')->form());
        self::assertResponseRedirects('/admin/repurpose/studio/'.$post->id);
        self::assertArrayNotHasKey('caption', $this->entityManager()->find(SocialPost::class, $post->id)->spec ?? []);
    }

    public function testARemovedSlideAndANewLookAreShownAsSuch(): void
    {
        $post = $this->createPost('article');
        $post->spec = [...$post->spec, 'slides' => [['title' => 'Kept'], ['title' => 'Dropped']]];
        $this->entityManager()->flush();
        $post->spec = [...$post->spec, 'format' => 'linkedin-1-1', 'slides' => [['title' => 'Kept']]];
        $this->entityManager()->flush();

        $history = '/admin/repurpose/studio/'.$post->id.'/history';
        $crawler = $this->client->request(Request::METHOD_GET, $history.'?version=2');
        self::assertResponseIsSuccessful();
        self::assertSame(
            ['Slide 1 Shows the new settings', 'Slide 2 Removed'],
            $crawler->filter('.slide .field-name')->each(static fn (Crawler $field): string => $field->text()),
        );
        self::assertSelectorTextSame('th[scope="row"]:contains("Removed") + td + td', 'Current version No slide');

        // Each picture keeps the room its own version needs.
        $heights = static fn (Crawler $page): array => $page->filter('.slide img')->each(static fn (Crawler $image): ?string => $image->attr('height'));
        self::assertSame(['1350', '1080', '1350'], $heights($crawler));
        self::assertSame(['1350', '1350', '1350'], $heights($this->client->request(Request::METHOD_GET, $history.'?version=1&compare=2')));
    }

    public function testASlideThatIsNotThereHasNoPicture(): void
    {
        $post = $this->createPost('article');
        foreach (['current/slide-1', '7/slide-0'] as $missing) {
            $this->client->request(Request::METHOD_GET, '/admin/repurpose/'.$post->id.'/'.$missing.'.svg');
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, $missing);
        }

        $this->client->request(Request::METHOD_GET, '/admin/repurpose/0/current/slide-0.svg');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testRestoreAvailabilityDependsOnTheCurrentCarouselWhenComparingArchives(): void
    {
        $post = $this->createPost('article');
        $published = [...$post->spec, 'status' => 'posted'];
        $withoutStatus = $post->spec;
        unset($withoutStatus['status']);
        foreach ([$withoutStatus, $published, $withoutStatus, $published] as $spec) {
            $post->spec = $spec;
            $this->entityManager()->flush();
        }

        $history = '/admin/repurpose/studio/'.$post->id.'/history';
        $this->client->request(Request::METHOD_GET, $history.'?version=3&compare=2');
        self::assertSelectorExists('.values');
        self::assertSelectorNotExists('form[method="post"]');

        $this->client->request(Request::METHOD_GET, $history.'?version=2&compare=4');
        self::assertSelectorTextContains('.empty', 'These versions contain the same values.');
        self::assertSelectorTextContains('#restore-hint', 'Posted');
        self::assertSelectorTextSame('form[method="post"] button', 'Restore version 2');
    }

    public function testRestoreRejectsStaleAndForgedRequests(): void
    {
        $post = $this->createPost('article');
        $studio = '/admin/repurpose/studio/'.$post->id;
        $history = $studio.'/history';
        $restore = $history.'/1/restore';
        $second = $this->save($studio.'/save', [...$post->spec, 'caption' => 'Second'], $post->revision());

        $page = $this->client->request(Request::METHOD_GET, $history);
        $staleForm = $page->selectButton('Restore version 1')->form();
        $latest = [...$post->spec, 'caption' => 'Third'];
        $third = $this->save($studio.'/save', $latest, $second);

        $this->client->request(Request::METHOD_POST, $restore, ['revision' => $third]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->submit($staleForm);
        self::assertResponseRedirects($history.'?version=1', Response::HTTP_SEE_OTHER);
        $this->client->followRedirect();
        self::assertAnySelectorTextContains('[role="alert"]', 'This carousel changed');
        $persisted = $this->entityManager()->find(SocialPost::class, $post->id);
        self::assertSame($latest, $persisted?->spec);

        $another = $this->createPost('unrelated');
        $another->updatedAt = new DateTime('2024-02-01 12:00:00');
        $this->entityManager()->flush();
        $this->client->request(Request::METHOD_GET, '/admin/repurpose/studio/'.$another->id.'/history?version=1');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testRestoreRejectsASourcePageAlreadyTakenByAnotherCarousel(): void
    {
        $post = $this->createPost('original');
        $studio = '/admin/repurpose/studio/'.$post->id;
        $this->save($studio.'/save', [...$post->spec, 'page' => 'moved'], $post->revision());
        $this->createPost('original');

        $this->client->request(Request::METHOD_GET, $studio.'/history');
        $this->client->submitForm('Restore version 1');
        self::assertResponseRedirects($studio.'/history?version=1', Response::HTTP_SEE_OTHER);
        $this->client->followRedirect();
        self::assertAnySelectorTextContains('[role="alert"]', 'Another carousel already uses the saved source page');
        $persisted = $this->entityManager()->find(SocialPost::class, $post->id);
        self::assertInstanceOf(SocialPost::class, $persisted);
        self::assertSame('moved', $persisted->page);
        self::assertSame([1], array_keys($this->entityManager()->getRepository(SocialPostRevision::class)->datesFor($persisted)));
    }

    public function testRestoreRejectsAWriteAfterTheRevisionCheck(): void
    {
        $post = $this->createPost('article');
        $studio = '/admin/repurpose/studio/'.$post->id;
        $latest = [...$post->spec, 'caption' => 'Second'];
        $this->save($studio.'/save', $latest, $post->revision());
        $this->client->request(Request::METHOD_GET, $studio.'/history');

        $this->client->disableReboot();

        $events = $this->entityManager()->getEventManager();
        $concurrentWrite = new readonly class($post->id) {
            public function __construct(private ?int $postId)
            {
            }

            public function onFlush(OnFlushEventArgs $event): void
            {
                // Invalidate the loaded post just before the ORM's optimistic write.
                $event->getObjectManager()->getConnection()->executeStatement('UPDATE social_post SET version = version + 1 WHERE id = ?', [$this->postId]);
            }
        };
        $events->addEventListener([Events::onFlush], $concurrentWrite);

        try {
            $this->client->submitForm('Restore version 1');
        } finally {
            $events->removeEventListener([Events::onFlush], $concurrentWrite);
            $this->client->enableReboot();
        }

        self::assertResponseRedirects($studio.'/history?version=1', Response::HTTP_SEE_OTHER);
        $this->client->followRedirect();
        self::assertAnySelectorTextContains('[role="alert"]', 'This carousel changed');
        $persisted = $this->entityManager()->find(SocialPost::class, $post->id);
        self::assertInstanceOf(SocialPost::class, $persisted);
        self::assertSame($latest, $persisted->spec);
        self::assertSame([1], array_keys($this->entityManager()->getRepository(SocialPostRevision::class)->datesFor($persisted)));
    }

    public function testCarouselEditPrunesOldVersionsWithoutRenumberingSurvivors(): void
    {
        $post = $this->createPost('article');
        $other = $this->createPost('other');
        $manager = $this->entityManager();
        $other->spec = [...$other->spec, 'caption' => 'Separate history'];
        for ($i = 1; $i <= 5; ++$i) {
            $post->spec = [...$post->spec, 'caption' => 'Change '.$i];
            $manager->flush();
        }

        $day = intdiv(time() - 60 * 86400, 86400) * 86400;
        $week = intdiv(time() - 150 * 86400, 604800) * 604800;
        foreach ([$week + 10, $week + 86400, $day + 10, $day + 20] as $index => $timestamp) {
            $manager->getConnection()->update('social_post_revision', ['saved_at' => date('Y-m-d H:i:s', $timestamp)], ['post_id' => $post->id, 'version' => $index + 1]);
        }

        $revisions = $manager->getRepository(SocialPostRevision::class);
        $live = self::getContainer()->get(LiveWrite::class);
        $live->begin($post, false);

        try {
            $post->spec = [...$post->spec, 'caption' => 'Live edit'];
            $manager->flush();
        } finally {
            $live->end();
        }

        self::assertSame([5, 4, 3, 2, 1], array_keys($revisions->datesFor($post)));
        $post->spec = [...$post->spec, 'caption' => 'Latest'];
        $manager->flush();
        self::assertSame([7, 5, 4, 2], array_keys($revisions->datesFor($post)));
        self::assertSame([1], array_keys($revisions->datesFor($other)));
        self::assertSame('Change 3', $revisions->findFor($post, 4)?->spec['caption']);
    }

    public function testHistoryTracksOnlySpecEditsAndIsDeletedWithTheCarousel(): void
    {
        $post = $this->createPost('article');
        $manager = $this->entityManager();
        $revisions = $manager->getRepository(SocialPostRevision::class);
        $post->updatedAt = new DateTime('2024-02-01 12:00:00');
        $manager->flush();
        $previousDates = $revisions->datesFor($post);
        self::assertSame([], $previousDates);

        $version = $post->version;
        $reader = new EntityManager($manager->getConnection(), $manager->getConfiguration());
        $stale = $reader->find(SocialPost::class, $post->id);
        self::assertInstanceOf(SocialPost::class, $stale);
        $post->spec = [...$post->spec, 'caption' => 'New caption'];
        $manager->flush();
        $dates = $revisions->datesFor($post);
        self::assertSame([$version], array_keys($dates));
        self::assertSame('2024-02-01', $dates[$version]->format('Y-m-d'));
        self::assertSame([], $revisions->datesFor($stale));
        self::assertNull($revisions->findFor($stale, $version));

        self::assertTrue($manager->getRepository(SocialPost::class)->deleteAtVersion($post));
        self::assertNull($revisions->findFor($post, $version));
    }

    private function createPost(string $page): SocialPost
    {
        $post = new SocialPost();
        $post->host = self::HOST;
        $post->updatedAt = new DateTime('2024-01-15 12:00:00');
        $post->spec = [
            'page' => $page, 'network' => 'linkedin', 'format' => 'linkedin-4-5', 'status' => 'draft',
            'slides' => [['title' => 'Original headline']],
        ];

        $this->entityManager()->persist($post);
        $this->entityManager()->flush();

        return $post;
    }

    /** @param array<string, mixed> $spec */
    private function save(string $url, array $spec, string $revision): string
    {
        $this->client->jsonRequest(Request::METHOD_POST, $url, $spec, ['HTTP_IF_MATCH' => $revision]);
        self::assertResponseIsSuccessful();
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertIsString($payload['revision']);

        return $payload['revision'];
    }

    /** Which slide a picture shows: each word is drawn apart, so one of its own tells it. */
    private function wordOfThePicture(?string $url): string
    {
        $this->client->request(Request::METHOD_GET, (string) $url);
        self::assertResponseHeaderSame('Content-Type', 'image/svg+xml');
        $svg = (string) $this->client->getResponse()->getContent();
        $words = array_values(array_filter(['Original', 'Edited', 'chalet'], static fn (string $word): bool => str_contains($svg, $word)));

        return implode(' ', $words);
    }

    private function textOf(string $selector): string
    {
        return $this->client->getCrawler()->filter($selector)->first()->text();
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get('doctrine.orm.default_entity_manager');
    }
}
