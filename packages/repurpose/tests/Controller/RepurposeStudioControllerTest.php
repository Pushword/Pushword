<?php

declare(strict_types=1);

namespace Pushword\Repurpose\Tests\Controller;

use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Iterator;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Pushword\Core\Entity\Media;
use Pushword\Core\Entity\Page;
use Pushword\Core\Entity\User;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Core\Tests\PathTrait;
use Pushword\Repurpose\Entity\SocialPost;
use Pushword\Repurpose\Entity\SocialPostRevision;
use Pushword\Repurpose\Model\Carousel;
use Pushword\Repurpose\Model\Counter;
use Pushword\Repurpose\Model\FontPairing;
use Pushword\Repurpose\Model\FreeText;
use Pushword\Repurpose\Model\Slide;
use Pushword\Repurpose\Service\AudioAssetResolver;
use Pushword\Repurpose\Service\CarouselFactory;
use Pushword\Repurpose\Service\FontResolver;
use Pushword\Repurpose\Service\VideoBuilder;
use Pushword\Repurpose\Tests\GoogleFontsMock;
use Pushword\Repurpose\Tests\Service\PictureFixture;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use ZipArchive;

/**
 * The admin studio: an authenticated preview + spec editor. It renders a stored
 * carousel to inline SVG and saves an edited spec through the same validator the
 * agent uses — the human-facing half of the "spec is the primary interface"
 * decision. Session-authenticated (ROLE_PUSHWORD_ADMIN), unlike the token API.
 */
#[Group('integration')]
final class RepurposeStudioControllerTest extends WebTestCase
{
    use PathTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private string $testUserEmail = '';

    private string $testToken = '';

    private ?int $motionMediaId = null;

    private const string HOST = 'repurpose-studio-test.example';

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();

        $this->em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $this->testUserEmail = 'repurpose-studio-test-'.uniqid().'@example.com';

        /** @var class-string<User> $userClass */
        $userClass = self::getContainer()->getParameter('pw.entity_user');
        $user = new $userClass();
        $user->email = $this->testUserEmail;
        $user->setPassword('hashed-password');
        $user->setRoles(['ROLE_EDITOR']);

        $this->testToken = bin2hex(random_bytes(32));
        $user->apiToken = $this->testToken;

        $this->em->persist($user);
        $this->em->flush();

        $this->client->loginUser($user);
    }

    protected function tearDown(): void
    {
        $container = $this->client->getContainer();
        $em = $container->get('doctrine.orm.default_entity_manager');
        foreach ($em->getRepository(SocialPost::class)->findBy(['host' => self::HOST]) as $post) {
            $em->remove($post);
        }

        if (null !== $this->motionMediaId) {
            $media = $em->find(Media::class, $this->motionMediaId);
            if (null !== $media) {
                $em->remove($media);
            }
        }

        /** @var class-string<User> $userClass */
        $userClass = $container->getParameter('pw.entity_user');
        $user = $em->getRepository($userClass)->findOneBy(['email' => $this->testUserEmail]);
        if (null !== $user) {
            $em->remove($user);
        }

        $em->flush();
        parent::tearDown();
    }

    /**
     * @param array<string, string> $expected what the script says, by its own key
     */
    #[TestWith(['en', ['inherit' => 'inherit', 'notSaved' => 'Not saved', 'save' => 'Save'], 'Back', 'Honeycomb'])]
    #[TestWith(['fr', ['inherit' => 'hérité', 'notSaved' => 'Non enregistré', 'save' => 'Enregistrer'], 'Retour', 'Nid d’abeille'])]
    public function testTheStudioSpeaksTheLanguageOfItsEditor(string $locale, array $expected, string $back, string $effect): void
    {
        $this->speak($locale);
        $post = $this->persistPost();
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/repurpose/studio/'.$post->id);

        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertSame($locale, $crawler->filter('html')->attr('lang'));
        self::assertSelectorTextSame('header .back', '← '.$back);
        self::assertStringContainsString('"label":"'.$effect.'"', $html);
        self::assertDoesNotMatchRegularExpression('/\brepurpose(?:Studio|Field|Word|Status|Effect|Canvas|Audio|Video|List|Preview|Help)[A-Z]/', $html, 'every key has its words');

        self::assertSame(1, preg_match('/^ +messages: (\{.+\}),$/m', $html, $matches));
        $messages = json_decode($matches[1], true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($messages);
        self::assertSame($expected, array_intersect_key($messages, $expected));
        self::assertIsArray($messages['canvasActions']);
        self::assertSame('fr' === $locale ? 'Supprimer la slide' : 'Delete slide', $messages['canvasActions']['removeSlide'] ?? null);

        self::assertIsArray($messages['words']);
        $values = [...Slide::LAYOUTS, ...Slide::ALIGNS, ...FreeText::FONTS, ...Counter::STYLES, ...Counter::ALIGNS, ...Carousel::STATUSES, ...Carousel::CREATOR_ORIENTATIONS, ...Carousel::CREATOR_ON_SLIDES];
        self::assertSame([], array_values(array_diff($values, array_keys($messages['words']))), 'a value on offer reads as a word');
    }

    public function testWhatIsWrongIsToldInTheLanguageOfTheEditor(): void
    {
        $this->speak('fr');
        $post = $this->persistPost();
        $url = '/admin/repurpose/studio/'.$post->id;

        $refused = $this->postJson($url.'/preview', [...$post->spec, 'slides' => [['title' => 'A', 'textScale' => 9]]]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['path' => 'slides[0].textScale', 'message' => "L'échelle du texte doit être entre 0,5 et 2."]], $refused['violations']);

        $warned = $this->postJson($url.'/preview', [...$post->spec, 'creator' => 'jane', 'slides' => [['title' => 'A', 'palette' => ['bg' => '#ffffff', 'text' => '#eeeeee']]]]);
        self::assertResponseIsSuccessful();
        self::assertIsArray($warned['warnings']);
        $messages = array_filter(array_column($warned['warnings'], 'message', 'path'), is_string(...));
        self::assertSame(['slides[0].title', 'creator'], array_keys($messages));
        self::assertStringStartsWith('Texte #eeeeee sur le fond #ffffff : contraste estimé à 1.2:1, sous le minimum de 3:1', $messages['slides[0].title']);
        self::assertStringEndsWith('Choisissez une couleur de texte plus foncée.', $messages['slides[0].title']);
        self::assertStringStartsWith('Auteur « jane » inconnu : la signature du site,', $messages['creator']);
        self::assertStringContainsString('Auteurs connus : robin.', $messages['creator']);

        $this->persistPost([...$post->spec, 'page' => 'blog/taken']);
        $refused = $this->saveSpec($post, [...$post->spec, 'page' => 'blog/taken']);
        self::assertSame([['path' => 'page', 'message' => 'Un carrousel existe déjà pour cette page sur ce réseau.']], $refused['violations'] ?? null);

        $this->client->request(Request::METHOD_GET, $url.'/network/youtube');
        self::assertSelectorTextSame('h1', 'Créer une version YouTube Shorts');
        self::assertSelectorTextSame('main p', 'Créer une version YouTube Shorts distincte à partir de ce carrousel ? Les slides passent au format vertical. La vidéo jointe est conservée telle quelle.');
        self::assertSelectorTextSame('main button', 'Créer la version');
    }

    public function testCreationsAreConfirmedInTheLanguageOfTheEditor(): void
    {
        $this->speak('fr');
        $page = new Page();
        $page->host = self::HOST;
        $page->slug = 'repurpose-confirmation-test';
        $page->h1 = 'Repurpose source';
        $this->em->persist($page);
        $this->em->flush();
        $post = $this->persistPost();

        try {
            foreach ([
                '/admin/repurpose/studio/new' => ['Créer un carrousel', 'Créer un brouillon de carrousel indépendant ?', 'Créer le carrousel'],
                '/admin/repurpose/from-page/'.$page->id => ['Repurposer la page', 'Créer un brouillon de carrousel à partir de cette page ?', 'Créer le carrousel'],
                '/admin/repurpose/studio/'.$post->id.'/network/x' => ['Créer une version X', 'Créer une version X distincte à partir de ce carrousel ? Seules les quatre premières images sont copiées. Relisez la légende dans X avant de publier.', 'Créer la version'],
                '/admin/repurpose/studio/'.$post->id.'/network/instagram' => ['Créer une version Instagram', 'Créer une version Instagram distincte à partir de ce carrousel ?', 'Créer la version'],
            ] as $url => [$title, $message, $button]) {
                $this->client->request(Request::METHOD_GET, $url);
                self::assertSelectorTextSame('h1', $title);
                self::assertSelectorTextSame('main p', $message);
                self::assertSelectorTextSame('main button', $button);
            }
        } finally {
            $page = $this->em->find(Page::class, $page->id);
            self::assertInstanceOf(Page::class, $page);
            $this->em->remove($page);
            $this->em->flush();
        }
    }

    public function testStudioCoeditingFollowsTheSiteOfTheCarousel(): void
    {
        $post = $this->persistPost();
        $post->host = 'admin-block-editor.test';

        $this->em->flush();
        $url = '/admin/repurpose/studio/'.$post->id;

        try {
            $this->client->request(Request::METHOD_GET, $url);
            self::assertStringContainsString('autoJoin: false', (string) $this->client->getResponse()->getContent());
            $site = self::getContainer()->get(SiteRegistry::class)->get($post->host);
            $site->setCustomProperty('admin_collaboration_by_default', true);
            $this->client->request(Request::METHOD_GET, $url);
            self::assertStringContainsString('autoJoin: true', (string) $this->client->getResponse()->getContent());
        } finally {
            $stored = $this->em->find(SocialPost::class, $post->id);
            if (null !== $stored) {
                $this->em->remove($stored);
                $this->em->flush();
            }
        }
    }

    public function testClassicStudioSeesCollaborativeModeBeforeAnyEdit(): void
    {
        $post = $this->persistPost();
        $studioUrl = '/admin/repurpose/studio/'.$post->id;
        $this->client->request(Request::METHOD_GET, $studioUrl);
        $html = (string) $this->client->getResponse()->getContent();
        self::assertSame(1, preg_match('/draftToken: "([^"]+)"/', $html, $matches));
        $tab = bin2hex(random_bytes(16));
        $headers = ['HTTP_X_COLLABORATION_TOKEN' => $matches[1], 'HTTP_X_COLLABORATION_TAB' => $tab];

        $this->client->request(Request::METHOD_GET, $studioUrl.'/revision');
        self::assertSame(['revision' => $post->revision(), 'collaborative' => false], $this->readJson());
        $this->client->jsonRequest(Request::METHOD_POST, $studioUrl.'/draft', ['after' => 0], $headers);
        self::assertResponseIsSuccessful();
        $this->client->request(Request::METHOD_GET, $studioUrl.'/revision');
        self::assertSame(['revision' => $post->revision(), 'collaborative' => true], $this->readJson());
        $this->client->request(Request::METHOD_DELETE, $studioUrl.'/draft', server: ['HTTP_X_COLLABORATION_TAB' => $tab]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request(Request::METHOD_DELETE, $studioUrl.'/draft', server: $headers);
        self::assertResponseStatusCodeSame(204);
        $this->client->request(Request::METHOD_GET, $studioUrl.'/revision');
        self::assertSame(['revision' => $post->revision(), 'collaborative' => false], $this->readJson());
    }

    public function testStudioAndAgentAutosaveTheSameCarouselWithGroupedHistory(): void
    {
        $post = $this->persistPost();
        $revision = $post->revision();
        $browserUrl = '/admin/repurpose/studio/'.$post->id.'/draft';
        $apiUrl = '/api/repurpose/'.$post->id.'/draft';
        $this->client->request(Request::METHOD_GET, '/admin/repurpose/studio/'.$post->id);
        $html = (string) $this->client->getResponse()->getContent();
        self::assertSame(1, preg_match('/draftToken: "([^"]+)"/', $html, $matches));
        $browser = ['HTTP_X_COLLABORATION_TOKEN' => $matches[1], 'HTTP_IF_MATCH' => $revision];
        $agent = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->testToken];

        $this->client->jsonRequest(Request::METHOD_POST, $browserUrl, ['after' => 0]);
        self::assertResponseStatusCodeSame(403);
        $this->client->jsonRequest(Request::METHOD_POST, $apiUrl, ['after' => 0]);
        self::assertResponseStatusCodeSame(401);
        $this->client->jsonRequest(Request::METHOD_POST, $browserUrl, ['after' => 0], $browser);
        self::assertResponseIsSuccessful();
        $room = $this->readJson()['room'];
        self::assertIsString($room);

        /** @var array{carousel: array<string, array{snapshot: string, content: array<string, mixed>}>} $fixture */
        $fixture = json_decode(new Filesystem()->readFile(\dirname(__DIR__, 3).'/core/tests/Collaboration/fixtures/live-editing.json'), true, flags: \JSON_THROW_ON_ERROR);
        $scenarios = $fixture['carousel'];
        $edit = static fn (int $after, string $name): array => [
            'room' => $room, 'after' => $after, 'snapshot' => $scenarios[$name]['snapshot'],
            'content' => json_encode($scenarios[$name]['content'], \JSON_THROW_ON_ERROR),
        ];

        $this->client->jsonRequest(Request::METHOD_POST, $browserUrl, $edit(0, 'studio'), $browser);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->readJson()['accepted']);

        $this->client->jsonRequest(Request::METHOD_POST, $browserUrl, ['after' => 0], $browser);
        self::assertResponseIsSuccessful();
        self::assertIsArray($this->readJson()['anchor']);
        self::assertSame($scenarios['studio']['snapshot'], $this->readJson()['snapshot']);
        self::assertSame($room, $this->readJson()['room']);

        $this->client->jsonRequest(Request::METHOD_POST, $apiUrl, $edit(1, 'invalid'), $agent);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('invalid_content', $this->readJson()['error']);
        $this->client->jsonRequest(Request::METHOD_POST, $apiUrl, [
            ...$edit(1, 'agent'), 'content' => '[]',
        ], $agent);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('invalid_snapshot', $this->readJson()['error']);
        $this->client->jsonRequest(Request::METHOD_POST, $apiUrl, $edit(1, 'network'), $agent);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('invalid_content', $this->readJson()['error']);
        self::assertSame([['path' => 'network', 'message' => 'Use the network switcher to change the carousel network.']], $this->readJson()['violations']);

        $this->persistPost([...$post->spec, 'page' => 'blog/live-collision']);
        $this->client->jsonRequest(Request::METHOD_POST, $apiUrl, $edit(1, 'collision'), $agent);
        self::assertResponseStatusCodeSame(422);
        self::assertSame([['path' => 'page', 'message' => 'A carousel already exists for this page on this network.']], $this->readJson()['violations']);

        $this->client->jsonRequest(Request::METHOD_POST, $apiUrl, $edit(1, 'agent'), $agent);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->readJson()['accepted']);
        $saved = $this->em->find(SocialPost::class, $post->id);
        self::assertInstanceOf(SocialPost::class, $saved);
        $this->em->refresh($saved);
        self::assertEquals($scenarios['agent']['content'], $saved->spec);
        self::assertSame(3, $saved->version);
        self::assertSame(1, $this->em->getRepository(SocialPostRevision::class)->count(['post' => $post->id]));
    }

    public function testStudioRendersTheEditorShell(): void
    {
        $post = $this->persistPost();

        $this->client->request(Request::METHOD_GET, '/admin/repurpose/studio/'.$post->id);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $html = (string) $this->client->getResponse()->getContent();
        // The Alpine studio shell, the source editor, and the deck data the client renders.
        self::assertStringContainsString('x-data="repurposeStudio()"', $html);
        self::assertStringContainsString('window.RP_STUDIO', $html);
        self::assertStringContainsString('id="rp-spec"', $html);
        // A rendered slide SVG is embedded in the config blob (tag-escaped for <script>).
        self::assertStringContainsString('\u003Csvg', $html);
        // The deck previews at the network's mobile-feed width (the zoom slider's
        // CSS variable falls back to it) and says so.
        self::assertStringContainsString('width: var(--rp-slide-w, 390px)', $html);
        self::assertStringContainsString('linkedin mobile feed width', $html);
        // The byline picker offers the host's configured creators, not a blind
        // free-text key (the test host resolves to the default app's config).
        self::assertStringContainsString('"creators":{"robin":"Robin"}', $html);
        // The free-text editor's font choices and the zoom slider's base width.
        self::assertStringContainsString('"textFonts":["body","heading"]', $html);
        self::assertStringContainsString('feedWidth: 390', $html);
        self::assertStringContainsString('slideLimit: 300', $html);
        self::assertStringContainsString('"linkedin-4-5":"4:5 · 1080 × 1350 px"', $html);
        self::assertStringContainsString('— brand —', $html);
        // Deck interactions: drag-to-move free texts, wheel-adjustable sliders,
        // hover-to-reveal a slide's panel row.
        self::assertStringContainsString('deckTextDown(i, $event)', $html);
        self::assertStringContainsString('sliderWheel($event)', $html);
        self::assertStringContainsString('hoverSlide(i)', $html);
        // Each stack field carries a convert-to-free-text button (title, tagline,
        // paragraph) beside dragging the block on the slide. The inline editor offers
        // it too, next to the scale the three share.
        self::assertSame(4, substr_count($html, '→ free text'));
        // A text is sized where it is edited: the inline editor and the panel bind the
        // same two controls.
        self::assertSame(2, substr_count($html, 'x-model.number="t.size"'));
        self::assertSame(2, substr_count($html, 'x-model.number="slide.textScale"'));
        // The panel is scrolled to these by class.
        self::assertStringContainsString('class="text-settings stack-text"', $html);
        self::assertStringContainsString('class="free-text text-settings"', $html);
        // Focusing a text's settings outlines it on its slide.
        self::assertStringContainsString('@focusin="selectFromPanel(i, t)"', $html);
        self::assertStringContainsString("@focusin=\"selectFromPanel(i, null, 'title')\"", $html);
        self::assertStringContainsString("freeTextFromField(i, 'title')", $html);
        // So does focusing an image's settings, among the images of a slide.
        self::assertStringContainsString('@focusin="selectImageFromPanel(i, k)"', $html);
        self::assertStringContainsString('imageSelection?.image === cellImage(slide, k)', $html);
        self::assertStringContainsString('class="btn-xs image-pick"', $html);
        // The selected image is outlined like a text, with its own actions under the preview.
        self::assertStringContainsString(':style="selectionFrame(i) || {}"', $html);
        self::assertStringContainsString('@click="cropSelectedImage()"', $html);
        self::assertStringContainsString('@click="openSelectedImage()"', $html);
        // Settings of a counter or a byline that is not drawn are hidden.
        self::assertStringContainsString('x-show="\'none\' !== spec.counter.style"', $html);
        self::assertStringContainsString('x-show="\'none\' !== spec.creatorOnSlides"', $html);
        // The server refuses a darkening without an image, so its slider goes with it.
        self::assertMatchesRegularExpression('/x-show="slideHasMedia\(slide\)"[^>]*>\s*<label[^>]*>Image darkening/', $html);
        // Violations and warnings lead to the settings they are about.
        self::assertStringContainsString('@click="openPlace(issue.path, false)"', $html);
        self::assertStringContainsString('@click="openPlace(issue.path, true)"', $html);
        self::assertSame(1, substr_count($html, 'data-rp-palette="text"'));
        self::assertSame(1, substr_count($html, 'data-rp-palette="accent"'));
        // The popovers must position through an object :style: a string binding
        // rewrites the whole style attribute, wiping the display x-show manages,
        // and x-show skips re-applying an unchanged value — the popover would
        // stick open (ghost) after a drag or a blind Escape.
        self::assertStringContainsString(':style="{ top: textPop.top', $html);
        self::assertStringContainsString(':style="{ top: colorPop.top', $html);
        // Both bundles carry a version query. Without it they sit at a stable URL
        // under a long public max-age, and a CDN serves the previous release's
        // studio for days after a deploy.
        self::assertMatchesRegularExpression('#/bundles/pushwordrepurpose/repurpose\.js\?v=\d+#', $html);
        self::assertMatchesRegularExpression('#/bundles/pushwordcore/alpine\.js\?v=\d+#', $html);
        self::assertMatchesRegularExpression('#/bundles/pushwordcore/contextHelp\.js\?v=\d+#', $html);
        self::assertSelectorExists('[data-pw-help] [data-pw-help-content]');
        self::assertSelectorExists('#rp-audio-fields label[for="rp-voice-volume"]');
        self::assertSelectorExists('#rp-audio-fields label[for="rp-music-fadeOut"]');
        self::assertSelectorExists('#rp-audio-ducking[type="checkbox"]');
        self::assertSelectorExists('#rp-music-fadeOut[aria-describedby="rp-music-fadeOut-error"]');
        self::assertSelectorExists('#rp-music-fadeOut-error');
        self::assertSelectorExists('#rp-voice-volume[aria-describedby="rp-voice-volume-error"]');
    }

    public function testSaveEditedSpecPersistsNewCopy(): void
    {
        $post = $this->persistPost();

        $spec = $this->validSpec();
        $spec['slides'] = [['title' => 'A brand new headline', 'image' => ['media' => '1.jpg']]];
        $this->saveSpec($post, $spec);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $reloaded = $this->em->getRepository(SocialPost::class)->find($post->id);
        self::assertInstanceOf(SocialPost::class, $reloaded);

        $slides = $reloaded->spec['slides'] ?? null;
        self::assertIsArray($slides);
        $firstSlide = $slides[0] ?? null;
        self::assertIsArray($firstSlide);
        self::assertSame('A brand new headline', $firstSlide['title']);
    }

    public function testSaveAndPreviewKeepFreeImageFrames(): void
    {
        $post = $this->persistPost();
        $spec = $this->validSpec();
        $spec['slides'] = [['imageLayout' => 'free', 'images' => [
            ['media' => '1.jpg', 'x' => 0.1, 'y' => 0.2, 'width' => 0.45, 'height' => 0.6],
        ]]];
        $this->saveSpec($post, $spec);
        self::assertResponseIsSuccessful();

        $reloaded = $this->em->getRepository(SocialPost::class)->find($post->id);
        self::assertInstanceOf(SocialPost::class, $reloaded);
        self::assertEquals($spec['slides'], $reloaded->spec['slides']);

        $body = $this->postJson('/admin/repurpose/studio/'.$post->id.'/preview', $spec);
        self::assertResponseIsSuccessful();
        self::assertIsArray($body['slides']);
        self::assertIsString($body['slides'][0]);
        self::assertStringContainsString('<rect x="108" y="270" width="486" height="810"', $body['slides'][0]);
    }

    public function testStudioAndApiRejectStaleEditsAndShareTheCurrentRevision(): void
    {
        $post = $this->persistPost();
        $studio = '/admin/repurpose/studio/'.$post->id;
        $api = '/api/repurpose/'.self::HOST.'/'.$post->network.'/'.$post->page;
        $revision = $post->revision();
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$this->testToken, 'CONTENT_TYPE' => 'application/json'];

        $this->client->request(Request::METHOD_GET, $studio.'/revision');
        self::assertResponseIsSuccessful();
        self::assertSame($revision, $this->responseJson()['revision']);
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));

        $editorSpec = [...$this->validSpec(), 'slides' => [['title' => 'Studio headline']]];
        $this->postJson($studio.'/save', $editorSpec);
        self::assertResponseStatusCodeSame(Response::HTTP_PRECONDITION_REQUIRED);
        $saved = $this->postJson($studio.'/save', $editorSpec, $revision);
        self::assertResponseIsSuccessful();
        self::assertIsString($saved['revision']);
        self::assertNotSame($revision, $saved['revision']);

        $agentSpec = [...$this->validSpec(), 'caption' => 'Agent caption'];
        $this->client->request(Request::METHOD_PUT, $api, server: [...$headers, 'HTTP_IF_MATCH' => $revision], content: (string) json_encode($agentSpec));
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $conflict = $this->responseJson();
        self::assertSame('revision_mismatch', $conflict['error']);
        self::assertSame($revision, $conflict['your_revision']);
        self::assertSame($saved['revision'], $conflict['current_revision']);
        self::assertIsArray($conflict['current']);
        self::assertSame($editorSpec, $conflict['current']['spec']);

        $merged = [
            ...$editorSpec,
            'caption' => 'Agent caption',
            'palette' => ['bg' => '#112233', 'text' => '#112233'],
            'creator' => 'unknown-author',
            'creatorOnSlides' => 'all',
        ];
        $this->client->request(Request::METHOD_PUT, $api, server: [...$headers, 'HTTP_IF_MATCH' => $saved['revision']], content: (string) json_encode($merged));
        self::assertResponseIsSuccessful();
        $updated = $this->responseJson()['revision'];
        self::assertNotSame($saved['revision'], $updated);

        $this->client->request(Request::METHOD_GET, $studio.'/revision');
        self::assertSame($updated, $this->responseJson()['revision']);

        $this->client->request(Request::METHOD_GET, $studio.'/preview');
        self::assertResponseIsSuccessful();
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
        $preview = $this->responseJson();
        self::assertSame($updated, $preview['revision']);
        self::assertSame($merged, $preview['spec']);
        self::assertIsArray($preview['slides']);
        self::assertIsString($preview['slides'][0]);
        self::assertStringContainsString('Studio headline', $preview['slides'][0]);
        self::assertNull($preview['video']);
        self::assertIsArray($preview['warnings']);
        self::assertSame(['slides[0].title', 'creator'], array_column($preview['warnings'], 'path'));

        $this->postJson($studio.'/save', $editorSpec, $saved['revision']);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);

        $this->client->request(Request::METHOD_GET, $api, server: $headers);
        self::assertSame($merged, $this->responseJson()['spec']);
    }

    public function testWritesAreGuardedEvenWhenAnotherWriterSavesAfterTheRead(): void
    {
        $post = $this->persistPost();
        $otherEditor = new EntityManager($this->em->getConnection(), $this->em->getConfiguration());
        $stale = $otherEditor->find(SocialPost::class, $post->id);
        self::assertInstanceOf(SocialPost::class, $stale);

        $latestSpec = [...$post->spec, 'caption' => 'First saved caption'];
        $post->spec = $latestSpec;
        $this->em->flush();

        self::assertFalse($this->em->getRepository(SocialPost::class)->deleteAtVersion($stale));

        $stale->spec = [...$stale->spec, 'caption' => 'Stale caption'];

        try {
            $otherEditor->flush();
            self::fail('A stale carousel was saved.');
        } catch (OptimisticLockException) {
            $this->em->refresh($post);
            self::assertSame($latestSpec, $post->spec);
        }
    }

    public function testMotionExampleOpensWithAPlayableVideoAndStaticSlides(): void
    {
        $filename = 'studio-motion-nord.mp4';
        new Filesystem()->copy(\dirname(__DIR__, 3).'/dev-app/media~/repurpose-nord.mp4', $this->getMediaDir().'/'.$filename);
        $media = new Media()
            ->setFileName($filename)
            ->setMimeType('video/mp4')
            ->setDimensions([1080, 1920])
            ->setProjectDir(self::getContainer()->getParameter('kernel.project_dir'))
            ->setStoreIn($this->getMediaDir())
            ->setHash();
        $this->em->persist($media);
        /** @var array<string, mixed> $spec */
        $spec = json_decode((string) file_get_contents(__DIR__.'/../../examples/nord/spec.json'), true, flags: \JSON_THROW_ON_ERROR);
        $post = $this->persistPost([...$spec, 'video' => $filename]);
        $this->motionMediaId = $media->id;
        $carousel = new CarouselFactory()->fromArray($post->spec);
        self::assertCount(0, self::getContainer()->get(ValidatorInterface::class)->validate($carousel));

        $this->client->request(Request::METHOD_GET, '/admin/repurpose/studio/'.$post->id);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#rp-slide-preview');
        self::assertSelectorExists('#rp-video-preview video[controls][playsinline]');
        self::assertStringContainsString($filename, (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('slideLimit: 20', (string) $this->client->getResponse()->getContent());

        $body = $this->postJson('/admin/repurpose/studio/'.$post->id.'/preview', $post->spec);
        self::assertResponseIsSuccessful();
        self::assertIsArray($body['slides']);
        self::assertCount(5, $body['slides']);
        self::assertIsArray($body['video']);
        self::assertSame($filename, $body['video']['name']);
        self::assertIsString($body['video']['url']);

        $this->client->request(Request::METHOD_GET, $body['video']['url'], server: ['HTTP_RANGE' => 'bytes=0-31']);
        self::assertResponseStatusCodeSame(Response::HTTP_PARTIAL_CONTENT);
        self::assertSame('video/mp4', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringStartsWith('bytes 0-31/', (string) $this->client->getResponse()->headers->get('Content-Range'));
    }

    public function testSaveCanAttachAndDetachARenderedVideo(): void
    {
        $post = $this->persistPost();
        $spec = [...$this->validSpec(), 'video' => 'repurpose-nord.mp4'];
        $this->saveSpec($post, $spec);
        self::assertResponseIsSuccessful();
        $saved = $this->em->find(SocialPost::class, $post->id);
        self::assertInstanceOf(SocialPost::class, $saved);
        self::assertSame('repurpose-nord.mp4', $saved->spec['video']);

        $this->saveSpec($post, $this->validSpec());
        self::assertResponseIsSuccessful();
        $saved = $this->em->find(SocialPost::class, $post->id);
        self::assertInstanceOf(SocialPost::class, $saved);
        self::assertArrayNotHasKey('video', $saved->spec);
    }

    public function testPreviewDoesNotExposeMissingOrNonVideoMedia(): void
    {
        $post = $this->persistPost();
        $impostor = new Media()->setFileName('studio-image.mp4')->setMimeType('image/jpeg')->setHash('studio-image');
        $this->em->persist($impostor);
        $this->em->flush();

        try {
            foreach ([null, 'absent-video.mp4', 'studio-image.mp4'] as $video) {
                $body = $this->postJson('/admin/repurpose/studio/'.$post->id.'/preview', [...$this->validSpec(), 'video' => $video]);
                self::assertResponseIsSuccessful();
                self::assertNull($body['video']);
                self::assertIsArray($body['slides']);
                self::assertCount(1, $body['slides']);
            }
        } finally {
            $stored = $this->em->find(Media::class, $impostor->id);
            if (null !== $stored) {
                $this->em->remove($stored);
            }

            $this->em->flush();
        }
    }

    public function testSavePinsNetworkButAllowsRelinkingThePage(): void
    {
        $post = $this->persistPost();

        $spec = $this->validSpec();
        $spec['page'] = 'blog/some-other-page';
        $spec['network'] = 'instagram'; // ignored — network is fixed, switched via its own route
        $this->saveSpec($post, $spec);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $reloaded = $this->em->getRepository(SocialPost::class)->find($post->id);
        self::assertInstanceOf(SocialPost::class, $reloaded);
        self::assertSame('blog/some-other-page', $reloaded->page); // page re-linked
        self::assertSame('linkedin', $reloaded->network);          // network pinned
    }

    public function testSaveRejectsRelinkingToAPageThatAlreadyHasACarousel(): void
    {
        $post = $this->persistPost();

        $other = new SocialPost();
        $other->host = self::HOST;

        $otherSpec = $this->validSpec();
        $otherSpec['page'] = 'blog/occupied';
        $other->spec = $otherSpec;
        $this->em->persist($other);
        $this->em->flush();

        $spec = $this->validSpec();
        $spec['page'] = 'blog/occupied';
        $body = $this->saveSpec($post, $spec);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        self::assertNotEmpty($body['violations']);

        $reloaded = $this->em->getRepository(SocialPost::class)->find($post->id);
        self::assertInstanceOf(SocialPost::class, $reloaded);
        self::assertSame('blog/studio-article', $reloaded->page); // unchanged
    }

    public function testCreateStandaloneDraftOpensTheStudio(): void
    {
        $before = $this->em->getRepository(SocialPost::class)->count([]);
        $this->client->request(Request::METHOD_GET, '/admin/repurpose/studio/new');

        self::assertResponseIsSuccessful();
        self::assertSame($before, $this->em->getRepository(SocialPost::class)->count([]));
        self::assertSelectorExists('main.pw-confirmation button[type="submit"]');
        self::assertSelectorExists('main.pw-confirmation a[href="/admin"]');

        $this->client->submitForm('Create carousel');

        self::assertResponseRedirects();
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('#/admin/repurpose/studio/\d+#', $location);

        preg_match('#/studio/(\d+)#', $location, $matches);
        $created = $this->em->getRepository(SocialPost::class)->find((int) ($matches[1] ?? 0));
        self::assertInstanceOf(SocialPost::class, $created);
        // A page-less draft: a generated standalone slug, not linked to any page.
        self::assertStringStartsWith('standalone/', $created->page);
        self::assertSame([['layout' => 'center', 'align' => 'center', 'title' => 'New carousel']], $created->spec['slides'] ?? null);

        $this->em->remove($created); // created on the default host, outside tearDown's HOST scope
        $this->em->flush();
    }

    public function testRepurposeFromPageGetDoesNotCreateCarousel(): void
    {
        $page = new Page();
        $page->host = self::HOST;
        $page->slug = 'repurpose-from-page-test';
        $page->h1 = 'Repurpose source';

        $this->em->persist($page);
        $this->em->flush();
        self::assertNotNull($page->id);
        $before = $this->em->getRepository(SocialPost::class)->count([]);

        try {
            $this->client->request(Request::METHOD_GET, '/admin/repurpose/from-page/'.$page->id);

            self::assertResponseIsSuccessful();
            self::assertSame($before, $this->em->getRepository(SocialPost::class)->count([]));
            self::assertSelectorExists('main.pw-confirmation a[href$="/page/'.$page->id.'/edit"]');
        } finally {
            $this->em->remove($page);
            $this->em->flush();
        }
    }

    public function testSavingAStandaloneCarouselKeepsItsGeneratedSlug(): void
    {
        $post = new SocialPost();
        $post->host = self::HOST;

        $spec = $this->validSpec();
        $spec['page'] = 'standalone/deadbeef';
        $post->spec = $spec;
        $this->em->persist($post);
        $this->em->flush();

        // The studio shows a standalone slug as a blank page field, so it saves with
        // page omitted; the server must restore the generated slug, not trip NotBlank.
        $edited = $this->validSpec();
        unset($edited['page']);
        $edited['slides'] = [['title' => 'Edited standalone']];
        $this->saveSpec($post, $edited);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $reloaded = $this->em->getRepository(SocialPost::class)->find($post->id);
        self::assertInstanceOf(SocialPost::class, $reloaded);
        self::assertSame('standalone/deadbeef', $reloaded->page); // slug preserved
    }

    public function testSaveRejectsAnInvalidSpecWithViolations(): void
    {
        $post = $this->persistPost();

        // A linkedin post cannot use an instagram-only format.
        $spec = $this->validSpec();
        $spec['format'] = 'instagram-4-5';
        $body = $this->saveSpec($post, $spec);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        self::assertNotEmpty($body['violations']);
    }

    public function testPreviewRendersSvgWithoutPersisting(): void
    {
        $post = $this->persistPost();

        $spec = $this->validSpec();
        $spec['slides'] = [['title' => 'Preview only'], ['title' => 'Second']];
        $body = $this->postJson('/admin/repurpose/studio/'.$post->id.'/preview', $spec);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $slides = $body['slides'] ?? null;
        self::assertIsArray($slides);
        self::assertCount(2, $slides);
        $first = $slides[0] ?? null;
        self::assertIsString($first);
        self::assertStringContainsString('<svg', $first);
        // Contrast advisories ride along so the studio can surface them.
        self::assertIsArray($body['warnings'] ?? null);

        // Preview never touches the row: the stored spec still has its one slide.
        $reloaded = $this->em->getRepository(SocialPost::class)->find($post->id);
        self::assertInstanceOf(SocialPost::class, $reloaded);
        $stored = $reloaded->spec['slides'] ?? null;
        self::assertIsArray($stored);
        self::assertCount(1, $stored);
    }

    public function testPreviewRejectsInvalidSpecWithViolations(): void
    {
        $post = $this->persistPost();

        $spec = $this->validSpec();
        $spec['format'] = 'instagram-4-5';
        $body = $this->postJson('/admin/repurpose/studio/'.$post->id.'/preview', $spec);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        self::assertNotEmpty($body['violations']);
    }

    public function testSwitchNetworkClonesToANewSiblingCarousel(): void
    {
        $post = $this->persistPost();

        $this->client->request(Request::METHOD_GET, '/admin/repurpose/studio/'.$post->id.'/network/instagram');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('main.pw-confirmation a[href="/admin/repurpose/studio/'.$post->id.'"]');
        self::assertNull($this->em->getRepository(SocialPost::class)
            ->findOneBy(['host' => self::HOST, 'page' => 'blog/studio-article', 'network' => 'instagram']));

        $this->client->submitForm('Create version');

        self::assertResponseRedirects();

        $sibling = $this->em->getRepository(SocialPost::class)
            ->findOneBy(['host' => self::HOST, 'page' => 'blog/studio-article', 'network' => 'instagram']);
        self::assertInstanceOf(SocialPost::class, $sibling);
        self::assertNotSame($post->id, $sibling->id);
        // Format is retargeted to the network's primary one; the slides are carried over.
        self::assertSame('instagram-4-5', $sibling->format);
        $siblingSlides = $sibling->spec['slides'] ?? null;
        self::assertIsArray($siblingSlides);
        self::assertCount(1, $siblingSlides);
        self::assertStringContainsString('/admin/repurpose/studio/'.$sibling->id, (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testSwitchNetworkRecutsPinterestAsOneCaptionedPin(): void
    {
        $post = $this->persistPost();
        $spec = $this->validSpec();
        $spec['slides'] = [
            ['title' => 'Original headline', 'image' => ['media' => '1.jpg']],
            ['title' => 'Second idea'],
        ];
        $post->spec = $spec;
        $this->em->flush();

        $this->client->request(Request::METHOD_GET, '/admin/repurpose/studio/'.$post->id.'/network/pinterest');

        self::assertResponseIsSuccessful();
        $this->client->submitForm('Create version');
        self::assertResponseRedirects();
        $sibling = $this->em->getRepository(SocialPost::class)
            ->findOneBy(['host' => self::HOST, 'page' => 'blog/studio-article', 'network' => 'pinterest']);
        self::assertInstanceOf(SocialPost::class, $sibling);
        self::assertSame('pinterest-2-3', $sibling->format);
        self::assertSame('Original headline', $sibling->spec['caption'] ?? null);
        $slides = $sibling->spec['slides'] ?? null;
        self::assertIsArray($slides);
        self::assertCount(1, $slides);
        self::assertIsArray($slides[0] ?? null);
        self::assertFalse($slides[0]['swipe'] ?? true);
    }

    public function testSwitchNetworkReusesAnExistingSibling(): void
    {
        $post = $this->persistPost();

        $instagram = new SocialPost();
        $instagram->host = self::HOST;

        $spec = $this->validSpec();
        $spec['network'] = 'instagram';
        $spec['format'] = 'instagram-4-5';
        $instagram->spec = $spec;
        $this->em->persist($instagram);
        $this->em->flush();

        $before = \count($this->em->getRepository(SocialPost::class)->findBy(['host' => self::HOST]));

        $this->client->request(Request::METHOD_GET, '/admin/repurpose/studio/'.$post->id.'/network/instagram');

        self::assertSame(Response::HTTP_FOUND, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('/admin/repurpose/studio/'.$instagram->id, (string) $this->client->getResponse()->headers->get('Location'));
        // No duplicate created — the existing sibling is reused.
        self::assertCount($before, $this->em->getRepository(SocialPost::class)->findBy(['host' => self::HOST]));
    }

    public function testSwitchToVideoNetworksKeepsTheRenderedVideo(): void
    {
        $post = $this->persistPost();
        $post->spec = [...$post->spec, 'video' => 'ready.mp4'];

        $this->em->flush();

        foreach (['youtube', 'tiktok'] as $network) {
            $this->client->request(Request::METHOD_GET, '/admin/repurpose/studio/'.$post->id.'/network/'.$network);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('main.pw-confirmation h1', 'youtube' === $network ? 'YouTube Shorts' : 'TikTok');
            self::assertSelectorTextContains('main.pw-confirmation p', 'Any attached video is kept as is.');
            $this->client->submitForm('Create version');
            self::assertResponseRedirects();

            $sibling = $this->em->getRepository(SocialPost::class)
                ->findOneBy(['host' => self::HOST, 'page' => $post->page, 'network' => $network]);
            self::assertInstanceOf(SocialPost::class, $sibling);
            self::assertSame('story-9-16', $sibling->format);
            self::assertSame('ready.mp4', $sibling->spec['video'] ?? null);

            $this->client->followRedirect();
            self::assertResponseIsSuccessful();
        }
    }

    public function testSwitchToXKeepsOnlyFourImages(): void
    {
        $post = $this->persistPost();
        $post->spec = [...$post->spec, 'slides' => array_fill(0, 5, ['title' => 'An idea'])];

        $this->em->flush();

        $this->client->request(Request::METHOD_GET, '/admin/repurpose/studio/'.$post->id.'/network/x');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main.pw-confirmation p', 'Only the first four images are copied.');
        $this->client->submitForm('Create version');
        self::assertResponseRedirects();

        $sibling = $this->em->getRepository(SocialPost::class)
            ->findOneBy(['host' => self::HOST, 'page' => $post->page, 'network' => 'x']);
        self::assertInstanceOf(SocialPost::class, $sibling);
        self::assertSame('x-16-9', $sibling->format);
        $slides = $sibling->spec['slides'];
        self::assertIsArray($slides);
        self::assertCount(4, $slides);
        $validator = self::getContainer()->get(ValidatorInterface::class);
        self::assertCount(0, $validator->validate(new CarouselFactory()->fromArray($sibling->spec)));
    }

    public function testSwitchNetworkRejectsAnUnknownNetwork(): void
    {
        $post = $this->persistPost();

        $this->client->request(Request::METHOD_GET, '/admin/repurpose/studio/'.$post->id.'/network/myspace');

        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
    }

    public function testExportSvgReturnsAZipOfVectorSlides(): void
    {
        $post = $this->persistPost();

        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><rect/></svg>';
        $this->client->request(
            Request::METHOD_POST,
            '/admin/repurpose/studio/'.$post->id.'/export',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            (string) json_encode(['svgs' => [$svg]]),
        );

        $response = $this->client->getResponse();
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('application/zip', $response->headers->get('Content-Type'));
        self::assertStringContainsString('-svg.zip', (string) $response->headers->get('Content-Disposition'));

        $tmp = (string) tempnam(sys_get_temp_dir(), 'pw-studio-svg-');
        file_put_contents($tmp, (string) $response->getContent());
        $zip = new ZipArchive();
        self::assertTrue($zip->open($tmp));
        // The SVG is bundled verbatim alongside the caption — no raster artifacts.
        self::assertSame($svg, $zip->getFromName('slide-1.svg'));
        self::assertNotFalse($zip->getFromName('caption.txt'));
        self::assertFalse($zip->getFromName('slide-1.png'));
        $zip->close();
        @unlink($tmp);
    }

    public function testExportedAndPinnedPngsLoseTheBlocksTheBrowserAdded(): void
    {
        $dirty = 'data:image/png;base64,'.base64_encode(PictureFixture::png(['eXIf' => PictureFixture::exif(), 'tEXt' => "Software\0".PictureFixture::SECRET]));

        $this->postJson('/admin/repurpose/studio/'.$this->persistPost()->id.'/export', ['slides' => [$dirty, 'data:image/png;base64,AAAA']]);
        self::assertResponseIsSuccessful();
        $path = (string) tempnam(sys_get_temp_dir(), 'pw-studio-png-');
        file_put_contents($path, (string) $this->client->getResponse()->getContent());
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path));
        $slide = (string) $zip->getFromName('slide-1.png');
        self::assertFalse($zip->getFromName('slide-2.png'), 'What is not a picture is dropped.');
        $zip->close();
        @unlink($path);

        $post = $this->persistPinterestPost();
        $this->postJson('/admin/repurpose/studio/'.$post->id.'/pin-image', ['png' => $dirty]);
        self::assertResponseIsSuccessful();
        $pin = self::getContainer()->getParameter('pw.public_dir').'/repurpose-pin/'.$post->id.'.png';
        self::assertStringEqualsFile($pin, $slide);
        @unlink($pin);

        self::assertSame([32, 16], \array_slice((array) getimagesizefromstring($slide), 0, 2));
        self::assertStringNotContainsString(PictureFixture::SECRET, $slide);
    }

    public function testExportVideoReturnsAnMp4OrWarnsWhenFfmpegIsMissing(): void
    {
        $post = $this->persistPost();

        $this->client->request(
            Request::METHOD_POST,
            '/admin/repurpose/studio/'.$post->id.'/export-video',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            (string) json_encode(['slides' => [$this->pngDataUrl(), $this->pngDataUrl()]]),
        );

        $response = $this->client->getResponse();
        if (Response::HTTP_OK === $response->getStatusCode()) {
            // ffmpeg on the host: a real MP4 (the 'ftyp' box sits at offset 4).
            self::assertSame('video/mp4', $response->headers->get('Content-Type'));
            self::assertStringContainsString('.mp4', (string) $response->headers->get('Content-Disposition'));
            self::assertSame('ftyp', substr((string) $response->getContent(), 4, 4));
        } else {
            // No ffmpeg: an honest install hint, not a broken file.
            self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
            self::assertStringContainsStringIgnoringCase('ffmpeg', (string) $response->getContent());
        }
    }

    public function testExportVideoRejectsAMissingSlidesPayload(): void
    {
        $post = $this->persistPost();

        // Request-shape errors are a 400 regardless of ffmpeg (validated first).
        $this->postJson('/admin/repurpose/studio/'.$post->id.'/export-video', ['notSlides' => 1]);

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
    }

    public function testAudioSettingsCanBeSavedAndRemovedIndependently(): void
    {
        $post = $this->persistPost();
        $audio = ['voice' => ['media' => 'voice.wav', 'volume' => 0, 'fadeIn' => 0.2], 'music' => ['media' => 'music.mp3', 'volume' => 0.3, 'fadeOut' => 2], 'ducking' => false];
        $this->saveSpec($post, [...$this->validSpec(), 'audio' => $audio]);
        self::assertResponseIsSuccessful();
        self::assertSame($audio, $this->em->find(SocialPost::class, $post->id)?->spec['audio']);
        unset($audio['voice']);
        $this->saveSpec($post, [...$this->validSpec(), 'audio' => $audio]);
        self::assertResponseIsSuccessful();
        self::assertSame($audio, $this->em->find(SocialPost::class, $post->id)?->spec['audio']);
    }

    public function testVideoExportUsesUnsavedAudioAndAllowsDetachingIt(): void
    {
        $post = $this->persistPost();
        $audio = ['voice' => ['media' => 'missing-narration.wav']];
        $body = $this->postJson('/admin/repurpose/studio/'.$post->id.'/export-video', ['slides' => [$this->pngDataUrl()], 'audio' => $audio]);
        if (! self::getContainer()->get(VideoBuilder::class)->available()) {
            self::assertResponseStatusCodeSame(Response::HTTP_SERVICE_UNAVAILABLE);

            return;
        }

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame([['path' => 'audio.voice.media', 'message' => 'This audio file is missing from the media library, unreadable or in an unsupported format.']], $body['violations'] ?? null);
        $post->spec = [...$post->spec, 'audio' => $audio];
        $this->em->flush();
        $this->postJson('/admin/repurpose/studio/'.$post->id.'/export-video', ['slides' => [$this->pngDataUrl()], 'audio' => null]);
        self::assertResponseIsSuccessful();
        self::assertSame('ftyp', substr((string) $this->client->getResponse()->getContent(), 4, 4));
    }

    public function testVideoExportReportsInvalidAudioPerFieldEvenWithoutFfmpeg(): void
    {
        $post = $this->persistPost();
        self::getContainer()->set(VideoBuilder::class, new VideoBuilder(self::getContainer()->get(AudioAssetResolver::class), '/nonexistent/ffmpeg-binary'));

        $body = $this->postJson('/admin/repurpose/studio/'.$post->id.'/export-video', ['slides' => [$this->pngDataUrl()], 'audio' => ['music' => ['media' => '../music.mp3', 'volume' => 2]]]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertIsArray($body['violations'] ?? null);
        self::assertSame(['audio.music.media', 'audio.music.volume'], array_column($body['violations'], 'path'));
    }

    public function testExportVideoRejectsSlidesThatDecodeToNothing(): void
    {
        $post = $this->persistPost();

        // A slide whose base64 payload cannot be decoded leaves nothing to encode.
        $this->postJson('/admin/repurpose/studio/'.$post->id.'/export-video', ['slides' => ['data:image/png;base64,@@@@']]);

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
    }

    public function testExportVideoWarnsWhenFfmpegIsUnavailable(): void
    {
        $post = $this->persistPost();

        // Force the "no ffmpeg" branch on any host by pointing the builder at a
        // binary that does not exist.
        self::getContainer()->set(VideoBuilder::class, new VideoBuilder(self::getContainer()->get(AudioAssetResolver::class), '/nonexistent/ffmpeg-binary'));

        $this->client->request(
            Request::METHOD_POST,
            '/admin/repurpose/studio/'.$post->id.'/export-video',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            (string) json_encode(['slides' => [$this->pngDataUrl()]]),
        );

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsStringIgnoringCase('ffmpeg', (string) $this->client->getResponse()->getContent());
    }

    public function testPinImageStoresAPublicPngAndReturnsAPinterestUrl(): void
    {
        $post = $this->persistPinterestPost();

        $body = $this->postJson('/admin/repurpose/studio/'.$post->id.'/pin-image', ['png' => $this->pngDataUrl()]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertIsString($body['url'] ?? null);
        self::assertStringContainsString('/repurpose-pin/'.$post->id.'.png', $body['url']);
        self::assertIsString($body['pinUrl'] ?? null);
        self::assertStringStartsWith('https://www.pinterest.com/pin/create/button/?', $body['pinUrl']);
        self::assertStringContainsString('A+caption+to+pin', $body['pinUrl']);

        // The PNG landed under the web root where Pinterest can fetch it.
        $publicDir = self::getContainer()->getParameter('pw.public_dir');
        $file = $publicDir.'/repurpose-pin/'.$post->id.'.png';
        self::assertFileExists($file);
        @unlink($file);
    }

    public function testPinImageUsesTheCurrentStudioCaptionAndHashtags(): void
    {
        $post = $this->persistPinterestPost();
        $spec = $post->spec;
        $spec['caption'] = 'The caption currently shown in the studio';
        $spec['hashtags'] = ['hiking', '#alps'];

        $body = $this->postJson('/admin/repurpose/studio/'.$post->id.'/pin-image', [
            'png' => $this->pngDataUrl(),
            'spec' => $spec,
        ]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertIsString($body['pinUrl'] ?? null);
        parse_str((string) parse_url($body['pinUrl'], \PHP_URL_QUERY), $query);
        self::assertSame("The caption currently shown in the studio\n\n#hiking #alps", $query['description'] ?? null);

        $publicDir = self::getContainer()->getParameter('pw.public_dir');
        @unlink($publicDir.'/repurpose-pin/'.$post->id.'.png');
    }

    public function testPinImageRejectsACurrentSpecWithoutCaption(): void
    {
        $post = $this->persistPinterestPost();
        $spec = $post->spec;
        unset($spec['caption']);

        $body = $this->postJson('/admin/repurpose/studio/'.$post->id.'/pin-image', [
            'png' => $this->pngDataUrl(),
            'spec' => $spec,
        ]);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        self::assertNotEmpty($body['violations'] ?? []);
    }

    public function testPinImageRejectsANonPinterestNetwork(): void
    {
        $post = $this->persistPost(); // a linkedin carousel

        $this->postJson('/admin/repurpose/studio/'.$post->id.'/pin-image', ['png' => 'data:image/png;base64,AAAA']);

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
    }

    public function testPinImageRejectsAMissingPng(): void
    {
        $post = $this->persistPinterestPost();

        $this->postJson('/admin/repurpose/studio/'.$post->id.'/pin-image', ['notPng' => 'x']);

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
    }

    /**
     * A real PNG as a `data:` URL, as the studio's canvas rasteriser would POST it.
     * ffmpeg upscales it to the carousel format — content is irrelevant, only that
     * it decodes.
     */
    private function pngDataUrl(): string
    {
        $image = imagecreatetruecolor(16, 20);

        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();

        return 'data:image/png;base64,'.base64_encode($bytes);
    }

    public function testPreviewDownloadsTheMissingFamiliesOfACustomFontPairing(): void
    {
        $google = new GoogleFontsMock(unknown: ['Nope']);
        self::getContainer()->set('http_client', $google->client());
        $fonts = self::getContainer()->get(FontResolver::class);
        $post = $this->persistPost();

        try {
            $body = $this->postJson('/admin/repurpose/studio/'.$post->id.'/preview', [...$this->validSpec(), 'fontPairing' => ['heading' => 'Gabarito', 'body' => 'Poppins']]);
            self::assertResponseIsSuccessful();
            self::assertIsArray($body['slides'] ?? null);
            self::assertTrue($fonts->isInstalled(new FontPairing('Gabarito', 'Poppins')));
            self::assertCount(4, $google->takeRequests(), 'two faces, a stylesheet and a TTF each');

            $this->postJson('/admin/repurpose/studio/'.$post->id.'/preview', [...$this->validSpec(), 'fontPairing' => ['heading' => 'Gabarito', 'body' => 'Poppins']]);
            self::assertSame([], $google->takeRequests(), 'served from the font dir from then on');

            $body = $this->postJson('/admin/repurpose/studio/'.$post->id.'/preview', [...$this->validSpec(), 'fontPairing' => ['heading' => 'Nope', 'body' => 'Poppins']]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
            self::assertIsArray($body['violations'] ?? null);
            self::assertSame(['fontPairing.heading'], array_column($body['violations'], 'path'));
        } finally {
            new Filesystem()->remove($fonts->installDir());
        }
    }

    /**
     * A spec synced from another machine reaches the studio before its fonts do.
     */
    #[DataProvider('savedCarouselPaths')]
    public function testLoadingTheSavedCarouselInstallsTheStoredPairing(string $suffix): void
    {
        $google = new GoogleFontsMock();
        self::getContainer()->set('http_client', $google->client());
        $fonts = self::getContainer()->get(FontResolver::class);
        $post = $this->persistPost([...$this->validSpec(), 'fontPairing' => ['heading' => 'Gabarito', 'body' => 'Poppins']]);

        try {
            $this->client->request(Request::METHOD_GET, '/admin/repurpose/studio/'.$post->id.$suffix);
            self::assertResponseIsSuccessful();
            self::assertTrue($fonts->isInstalled(new FontPairing('Gabarito', 'Poppins')));
        } finally {
            new Filesystem()->remove($fonts->installDir());
        }
    }

    /** @return Iterator<string, array{string}> */
    public static function savedCarouselPaths(): Iterator
    {
        yield 'editor' => [''];
        yield 'saved preview' => ['/preview'];
    }

    /** @return array<array-key, mixed> */
    private function readJson(): array
    {
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($payload);

        return $payload;
    }

    public function testAVideoThatCannotBeEncodedSaysWhy(): void
    {
        $prefix = 'La vidéo n’a pas pu être encodée : ';
        $this->speak('fr');
        $post = $this->persistPost();
        self::getContainer()->set(VideoBuilder::class, new VideoBuilder(self::getContainer()->get(AudioAssetResolver::class), '/bin/false'));

        $body = $this->postJson('/admin/repurpose/studio/'.$post->id.'/export-video', ['slides' => [$this->pngDataUrl()], 'audio' => null]);

        self::assertResponseStatusCodeSame(Response::HTTP_INTERNAL_SERVER_ERROR);
        self::assertIsString($body['error'] ?? null);
        self::assertStringStartsWith($prefix, $body['error']);
        self::assertGreaterThan(\strlen($prefix), \strlen($body['error']));
    }

    /** @param array<string, mixed>|null $spec */
    private function persistPost(?array $spec = null): SocialPost
    {
        $post = new SocialPost();
        $post->host = self::HOST;
        $post->spec = $spec ?? $this->validSpec();

        $this->em->persist($post);
        $this->em->flush();

        return $post;
    }

    private function speak(string $locale): void
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $this->testUserEmail]);
        self::assertInstanceOf(User::class, $user);
        $user->locale = $locale;
        $this->em->flush();
    }

    private function persistPinterestPost(): SocialPost
    {
        $post = new SocialPost();
        $post->host = self::HOST;
        $post->spec = [
            'page' => 'blog/studio-article', 'network' => 'pinterest', 'format' => 'pinterest-2-3',
            'caption' => 'A caption to pin',
            'slides' => [['title' => 'Cover', 'image' => ['media' => '1.jpg']]],
        ];

        $this->em->persist($post);
        $this->em->flush();

        return $post;
    }

    /**
     * @return array<string, mixed>
     */
    private function validSpec(): array
    {
        return [
            'page' => 'blog/studio-article',
            'network' => 'linkedin',
            'format' => 'linkedin-4-5',
            'slides' => [
                ['title' => 'Original headline', 'image' => ['media' => '1.jpg']],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function saveSpec(SocialPost $post, array $body): array
    {
        return $this->postJson('/admin/repurpose/studio/'.$post->id.'/save', $body, $post->revision());
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function postJson(string $url, array $body, ?string $revision = null): array
    {
        $headers = ['CONTENT_TYPE' => 'application/json'];
        if (null !== $revision) {
            $headers['HTTP_IF_MATCH'] = $revision;
        }

        $this->client->request(Request::METHOD_POST, $url, [], [], $headers, (string) json_encode($body));

        return $this->responseJson();
    }

    /** @return array<string, mixed> */
    private function responseJson(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);
        if (! \is_array($decoded)) {
            return [];
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
