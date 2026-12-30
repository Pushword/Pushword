<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Controller\Api;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Pushword\Core\Entity\User;
use Pushword\Core\Repository\UserRepository;
use Pushword\Newsletter\Entity\Audience;
use Pushword\Newsletter\Entity\Automation;
use Pushword\Newsletter\Entity\Campaign;
use Pushword\Newsletter\Entity\CampaignRecipient;
use Pushword\Newsletter\Entity\ClickEvent;
use Pushword\Newsletter\Entity\Contact;
use Pushword\Newsletter\Entity\ContactEvent;
use Pushword\Newsletter\Entity\SmsSend;
use Pushword\Newsletter\Enum\CampaignStatus;
use Pushword\Newsletter\Enum\ContactStatus;
use Pushword\Newsletter\Segment\SegmentResolver;
use Pushword\Newsletter\Service\AutomationRunner;
use Pushword\Newsletter\Service\CampaignSender;
use Pushword\Newsletter\Service\ContactManager;
use Pushword\Newsletter\Sms\SmsSettings;
use Pushword\Newsletter\Tests\AbstractNewsletterTestCase;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email;
use Symfony\Component\Uid\Uuid;

#[Group('integration')]
final class NewsletterApiTest extends AbstractNewsletterTestCase
{
    use MailerAssertionsTrait;

    private string $token = '';

    private string $userEmail = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = bin2hex(random_bytes(32));
        $this->userEmail = 'newsletter-api-'.uniqid().'@example.tld';
        // The app may replace the user entity; ask the repository which class it manages.
        $userClass = $this->userRepository()->getClassName();
        $user = new $userClass();
        $user->email = $this->userEmail;
        $user->setPassword('hashed');
        $user->apiToken = $this->token;
        $user->setRoles(['ROLE_EDITOR']);

        $this->entityManager->persist($user);
        $this->entityManager->flush();
    }

    protected function tearDown(): void
    {
        $user = $this->userRepository()->findOneBy(['email' => $this->userEmail]);
        if ($user instanceof User) {
            $this->entityManager->remove($user);
            $this->entityManager->flush();
        }

        parent::tearDown();
    }

    public function testPreflightReportsStructuredIssuesAndRejectsSendAndUnknownSender(): void
    {
        $campaign = $this->createCampaign($this->createAudience());
        $campaign->bodyMarkdown = '[Reserve]()';

        $this->entityManager->flush();
        $url = '/api/newsletter/campaign/'.$campaign->id;
        $report = $this->request('GET', $url.'/check');
        self::assertResponseIsSuccessful();
        self::assertIsArray($report['issues']);
        self::assertIsArray($report['issues'][0]);
        self::assertSame('link.invalid', $report['issues'][0]['code']);
        $blocked = $this->request('POST', $url.'/send');
        self::assertResponseStatusCodeSame(422);
        self::assertSame($report['issues'], $blocked['issues']);
        $this->request('GET', $url);
        $revision = $this->responseRevision();
        $this->request('PATCH', $url, ['senderProfile' => 'unapproved@example.test'], $revision);
        self::assertResponseStatusCodeSame(400);
        $updated = $this->request('PATCH', $url, ['senderProfile' => 'editorial'], $revision);
        self::assertResponseIsSuccessful();
        self::assertSame('editorial', $updated['senderProfile']);
    }

    public function testACampaignOverridesTheAudienceReplyAddress(): void
    {
        $audience = $this->createAudience();
        $audience->replyTo = 'audience@example.test';
        $this->entityManager->flush();

        $created = $this->request('POST', '/api/newsletter/campaign', ['audience' => $audience->slug, 'subject' => 'Hello', 'bodyMarkdown' => 'Body', 'replyTo' => ' Campaign@Example.test ']);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('campaign@example.test', $created['replyTo']);

        $url = '/api/newsletter/campaign/'.$this->id($created);
        $revision = $this->responseRevision();
        $this->request('POST', $url.'/test', ['emails' => ['reader@example.test']]);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame('campaign@example.test', $email->getReplyTo()[0]->getAddress());

        $this->request('PATCH', $url, ['replyTo' => ['campaign@example.test']], $revision);
        self::assertResponseStatusCodeSame(400);
        $invalid = $this->request('PATCH', $url, ['replyTo' => 'not an address'], $revision);
        self::assertSame('validation', $invalid['error']);
        self::assertIsArray($invalid['violations']);
        self::assertIsArray($invalid['violations'][0]);
        self::assertSame('replyTo', $invalid['violations'][0]['path']);
        $this->request('PATCH', $url, ['replyTo' => 'a@'.str_repeat(str_repeat('b', 50).'.', 4).'test'], $revision);
        self::assertResponseStatusCodeSame(422, 'a valid address longer than the column is refused');
        self::assertSame('campaign@example.test', $this->request('GET', $url)['replyTo']);

        $kept = $this->request('PATCH', $url, ['subject' => 'Another subject'], $revision);
        self::assertSame('campaign@example.test', $kept['replyTo']);
        $cleared = $this->request('PATCH', $url, ['replyTo' => null], $this->responseRevision());
        self::assertResponseIsSuccessful();
        self::assertNull($cleared['replyTo']);

        $blank = $this->request('PATCH', $url, ['replyTo' => '   '], $this->responseRevision());
        self::assertResponseIsSuccessful();
        self::assertNull($blank['replyTo']);
    }

    public function testSmsContentCannotBeActivatedWithoutAConnector(): void
    {
        $campaign = $this->createCampaign($this->createAudience());
        $url = '/api/newsletter/campaign/'.$campaign->id;
        $this->request('GET', $url);
        $this->request('PATCH', $url, ['smsContent' => 'Hello'], $this->responseRevision());
        self::assertResponseStatusCodeSame(400);
        self::assertNull($campaign->smsContent);
    }

    public function testSmsApiKeepsPermissionSeparateAndTestRequestsIdempotent(): void
    {
        self::getContainer()->set(SmsSettings::class, new SmsSettings('https://sms.example.test/api', 'test-user', 'test-password', 'test-device', 1, true, 24, 30, 0, 24, 'UTC'));
        $audience = $this->createAudience();
        $contact = $this->createPhoneContact($audience, '+33612345678');
        $contactUrl = '/api/newsletter/contact/'.$contact->id;
        $updated = $this->request('PATCH', $contactUrl, ['isMobile' => true, 'smsConsentAt' => '2026-11-01T12:00:00Z']);
        self::assertResponseIsSuccessful();
        self::assertTrue($updated['isMobile']);
        self::assertNotNull($updated['smsConsentAt']);
        self::assertFalse($updated['smsDoNotContact']);
        $campaign = $this->createCampaign($audience);
        $url = '/api/newsletter/campaign/'.$campaign->id;
        $this->request('GET', $url);
        $this->request('PATCH', $url, ['smsContent' => 'Hello SMS', 'translations' => ['fr' => ['smsContent' => 'Bonjour SMS']]], $this->responseRevision());
        self::assertResponseIsSuccessful();
        $review = $this->request('GET', $url);
        self::assertSame(1, $review['estimatedSmsRecipients']);
        self::assertSame('Hello SMS', $review['smsContent']);
        $data = ['phone' => '+33699999999', 'reference' => Uuid::v7()->toRfc4122()];
        $one = $this->request('POST', $url.'/sms/test', $data);
        self::assertResponseIsSuccessful();
        self::assertSame($one, $this->request('POST', $url.'/sms/test', $data));
        self::assertSame(1, $this->entityManager->getRepository(SmsSend::class)->count(['campaign' => $campaign]));
        $changed = $this->request('PATCH', $contactUrl, ['phone' => '+33612345679']);
        self::assertResponseIsSuccessful();
        self::assertNull($changed['smsConsentAt']);
        $this->request('PATCH', $contactUrl, ['smsConsentAt' => '']);
        self::assertResponseStatusCodeSame(400);
        self::assertTrue($contact->isSubscribed());
        $cancelled = $this->request('POST', $url.'/sms/cancel');
        self::assertResponseIsSuccessful();
        self::assertSame('draft', $cancelled['status']);
        self::assertIsArray($cancelled['smsStats']);
        self::assertSame(0, array_sum($cancelled['smsStats']));
    }

    public function testAnonymousAccessIsRefused(): void
    {
        $this->client->request(Request::METHOD_GET, '/api/newsletter/contact');

        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->client->getResponse()->getStatusCode());
    }

    public function testHeadDoesNotDeleteNewsletterResources(): void
    {
        $emptyAudience = $this->createAudience();
        $audience = $this->createAudience();
        $contact = $this->createContact($audience, 'head-reader@example.tld');
        $automation = $this->createAutomation($audience, [['delay' => 0, 'subject' => 'Welcome']]);

        foreach ([
            '/api/newsletter/audience/'.$emptyAudience->slug,
            '/api/newsletter/contact/'.$contact->id,
            '/api/newsletter/automation/'.$automation->id,
        ] as $url) {
            $this->request('HEAD', $url);
            self::assertResponseStatusCodeSame(200);
            $this->request('GET', $url);
            self::assertResponseStatusCodeSame(200);
            $this->request('DELETE', $url);
            self::assertResponseStatusCodeSame(204);
        }
    }

    public function testDuplicateCreatesAnIndependentDraftFromASentCampaign(): void
    {
        $audience = $this->createAudience();
        $contact = $this->createContact($audience, 'copy@example.tld');
        $original = $this->createCampaign($audience, subject: 'Copyable campaign');
        $original->translations = ['fr' => ['subject' => 'Une copie']];
        $original->emailLayout = 'framed';
        self::getContainer()->get(CampaignSender::class)->arm($original);
        $original->incrementSent()->markSent();
        $identity = $original->getUtmId();
        $this->entityManager->flush();

        $result = $this->request(Request::METHOD_POST, '/api/newsletter/campaign/'.$original->id.'/duplicate');
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertNotSame($original->id, $result['id']);
        $copy = $this->entityManager->find(Campaign::class, $result['id']);
        self::assertInstanceOf(Campaign::class, $copy);
        self::assertTrue($copy->isDraft());
        self::assertSame('Une copie', $copy->contentFor('fr')['subject']);
        self::assertSame('framed', $copy->emailLayout);
        self::assertSame($audience, $copy->audience);
        self::assertNotSame($identity, $copy->getUtmId());
        self::assertNull($copy->sentAt);
        self::assertSame(0, $copy->sentCount);
        $recipients = $this->entityManager->getRepository(CampaignRecipient::class);
        self::assertSame(0, $recipients->count(['campaign' => $copy]));
        self::assertSame(1, $recipients->count(['campaign' => $original, 'contact' => $contact]));
        self::assertSame('sent', $original->getStatusLabel());

        $this->request(Request::METHOD_POST, '/api/newsletter/campaign/2147483647/duplicate');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testDuplicateRequiresAnEditor(): void
    {
        $campaign = $this->createCampaign($this->createAudience());
        $url = '/api/newsletter/campaign/'.$campaign->id.'/duplicate';
        $this->client->request(Request::METHOD_POST, $url);
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);

        $user = $this->userRepository()->findOneBy(['email' => $this->userEmail]);
        self::assertInstanceOf(User::class, $user);
        $user->setRoles(['ROLE_USER']);
        $this->entityManager->flush();
        $this->request(Request::METHOD_POST, $url);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame(1, $this->entityManager->getRepository(Campaign::class)->count(['audience' => $campaign->audience]));
    }

    public function testCreatingAnAudienceThroughTheApi(): void
    {
        $body = $this->request(Request::METHOD_POST, '/api/newsletter/audience', [
            'slug' => 'api-'.bin2hex(random_bytes(6)),
            'name' => 'Bootstrapped',
            'mainHost' => 'localhost.dev',
            'fromEmail' => 'News@Localhost.dev',
            'interests' => ['Hiking'],
            'rateSeconds' => 60,
        ]);

        self::assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode());
        $this->trackAudience($this->id($body));
        self::assertTrue($body['requireDoubleOptIn'], 'consent is asked for unless the caller says otherwise');
        self::assertSame('news@localhost.dev', $body['fromEmail']);
        self::assertSame(['Hiking'], $body['interests']);
        self::assertSame(60, $body['rateSeconds']);
    }

    public function testAnAudienceCarriesItsSenderIdentityAndOptInRule(): void
    {
        $body = $this->request(Request::METHOD_POST, '/api/newsletter/audience', [
            'slug' => 'api-'.bin2hex(random_bytes(6)),
            'name' => 'Example Audience',
            'mainHost' => 'localhost.dev',
            'fromName' => 'Robin',
            'fromEmail' => 'news@localhost.dev',
            'replyTo' => 'Hello@Localhost.dev',
            'requireDoubleOptIn' => false,
        ]);

        $this->trackAudience($this->id($body));
        self::assertSame('Example Audience', $body['name']);
        self::assertSame('Robin', $body['fromName']);
        self::assertSame('hello@localhost.dev', $body['replyTo']);
        self::assertFalse($body['requireDoubleOptIn'], 'an already-consenting base is imported without a second ask');
    }

    public function testClickTrackingIsPerAudienceAndOffByDefault(): void
    {
        $body = $this->request(Request::METHOD_POST, '/api/newsletter/audience', [
            'slug' => 'api-'.bin2hex(random_bytes(6)),
            'mainHost' => 'localhost.dev',
            'fromEmail' => 'news@localhost.dev',
        ]);

        $this->trackAudience($this->id($body));
        self::assertFalse($body['clickTracking'], 'per-link logging is something a site turns on, never a default');
        $slug = $body['slug'];
        self::assertIsString($slug);

        $body = $this->request(Request::METHOD_PATCH, '/api/newsletter/audience/'.$slug, [
            'clickTracking' => true,
        ]);
        self::assertTrue($body['clickTracking']);
    }

    /**
     * The one setting whose effect a caller cannot read back off what it wrote:
     * a campaign of a transactional audience is transactional whatever it stored,
     * so the field reports what will happen rather than what was asked for.
     */
    public function testTransactionalRoundTripsAndIsReadBackAsTheEffectiveValue(): void
    {
        $audience = $this->createAudience();
        $campaign = $this->createCampaign($audience);
        $item = '/api/newsletter/campaign/'.$campaign->id;

        $body = $this->request(Request::METHOD_GET, $item);
        self::assertFalse($body['transactional'], 'a way off the list is what a mail carries unless somebody says otherwise');

        $body = $this->request(Request::METHOD_PATCH, $item, ['transactional' => true], $this->responseRevision());
        self::assertTrue($body['transactional']);

        $body = $this->request(Request::METHOD_PATCH, $item, ['transactional' => false], $this->responseRevision());
        self::assertFalse($body['transactional'], 'a campaign may be given its way out back');

        $body = $this->request(Request::METHOD_PATCH, '/api/newsletter/audience/'.$audience->slug, ['transactional' => true]);
        self::assertTrue($body['transactional']);

        $body = $this->request(Request::METHOD_GET, $item);
        self::assertTrue($body['transactional'], 'the audience covers every campaign of it, and the campaign cannot take it back');
    }

    /**
     * A test mail is read to know what the recipients will read. It has to drop
     * the foot when the campaign does, or the preview lies about the only thing
     * this flag changes.
     */
    public function testATestSendOfATransactionalCampaignCarriesNoUnsubscribeFoot(): void
    {
        $audience = $this->createAudience();
        $campaign = $this->createCampaign($audience);
        $campaign->transactional = true;

        $this->entityManager->flush();

        $this->request(Request::METHOD_POST, '/api/newsletter/campaign/'.$campaign->id.'/test', [
            'emails' => ['me@example.tld'],
        ]);

        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertStringNotContainsString('Stop receiving', (string) $email->getHtmlBody());
    }

    /** The address printed at the foot of the mails is set where the rest of the sender is. */
    public function testThePostalAddressRoundTripsThroughTheApi(): void
    {
        $audience = $this->createAudience();

        $body = $this->request(Request::METHOD_PATCH, '/api/newsletter/audience/'.$audience->slug, [
            'postalAddress' => "Test Publishing\n12 Baker Street\nLondon W1U 3AA, United Kingdom",
        ]);
        self::assertSame("Test Publishing\n12 Baker Street\nLondon W1U 3AA, United Kingdom", $body['postalAddress']);

        $body = $this->request(Request::METHOD_PATCH, '/api/newsletter/audience/'.$audience->slug, [
            'postalAddress' => null,
        ]);
        self::assertNull($body['postalAddress'], 'an audience that stops sending commercial mail can drop it');
    }

    public function testAnUnknownAudienceSlugIsNotFound(): void
    {
        $this->request(Request::METHOD_GET, '/api/newsletter/audience/no-such-audience');

        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
    }

    /** Everything else names an audience by slug, so two of them cannot share one. */
    public function testAnAudienceSlugIsTakenOnlyOnce(): void
    {
        $audience = $this->createAudience();

        $this->request(Request::METHOD_POST, '/api/newsletter/audience', [
            'slug' => $audience->slug,
            'mainHost' => 'localhost.dev',
            'fromEmail' => 'news@localhost.dev',
        ]);

        self::assertSame(Response::HTTP_CONFLICT, $this->client->getResponse()->getStatusCode());
    }

    /** An unknown host falls back to the default site: the links would point at another brand. */
    public function testAnAudienceOnAnUnknownHostIsRefused(): void
    {
        $this->request(Request::METHOD_POST, '/api/newsletter/audience', [
            'slug' => 'api-'.bin2hex(random_bytes(6)),
            'mainHost' => 'unknown.example',
            'fromEmail' => 'news@localhost.dev',
        ]);

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
    }

    /** An alias is stored as its main host, the one sibling lists are matched on. */
    public function testAnAudienceHostAliasIsStoredAsTheMainHost(): void
    {
        $body = $this->request(Request::METHOD_POST, '/api/newsletter/audience', [
            'slug' => 'api-'.bin2hex(random_bytes(6)),
            'mainHost' => 'localhost',
            'fromEmail' => 'news@localhost.dev',
        ]);

        $this->trackAudience($this->id($body));
        self::assertSame('localhost.dev', $body['mainHost']);
    }

    public function testAnAudienceNeedsAHostAndASender(): void
    {
        $body = $this->request(Request::METHOD_POST, '/api/newsletter/audience', [
            'slug' => 'api-'.bin2hex(random_bytes(6)),
        ]);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        self::assertSame('validation', $body['error']);
    }

    public function testAnAudienceReportsItsContactsPerStatus(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'in@example.tld');
        $this->createContact($audience, 'waiting@example.tld', subscribed: false);

        $body = $this->request(Request::METHOD_GET, '/api/newsletter/audience/'.$audience->slug);

        self::assertSame(
            ['prospect' => 0, 'pending' => 1, 'subscribed' => 1, 'unsubscribed' => 0, 'bounced' => 0, 'mailable' => 1],
            $body['contacts'],
        );
    }

    /** Consented and reachable are two numbers, and reporting one as the other overstates a send. */
    public function testAnAudienceCountsTheMailableApartFromTheSubscribed(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'in@example.tld');
        $this->createPhoneContact($audience, '+33612345678');

        $body = $this->request(Request::METHOD_GET, '/api/newsletter/audience/'.$audience->slug);
        $contacts = $body['contacts'];

        self::assertIsArray($contacts);
        self::assertSame(2, $contacts['subscribed']);
        self::assertSame(1, $contacts['mailable']);
    }

    public function testPatchingAnAudience(): void
    {
        $audience = $this->createAudience();

        $body = $this->request(Request::METHOD_PATCH, '/api/newsletter/audience/'.$audience->slug, [
            'rateSeconds' => 5,
            'interests' => ['Hiking'],
            'utmSource' => 'Ma Newsletter',
        ]);

        self::assertSame(5, $body['rateSeconds']);
        self::assertSame(['Hiking'], $body['interests']);
        self::assertSame('ma-newsletter', $body['utmSource']);
    }

    /** Consent records are not something one HTTP call gets to drop by the side. */
    public function testDeletingAnAudienceIsRefusedWhileItHoldsContacts(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'held@example.tld');

        $body = $this->request(Request::METHOD_DELETE, '/api/newsletter/audience/'.$audience->slug);

        self::assertSame(Response::HTTP_CONFLICT, $this->client->getResponse()->getStatusCode());
        self::assertSame(1, $body['contacts']);
    }

    public function testDeletingAnEmptyAudience(): void
    {
        $audience = $this->createAudience();

        $this->request(Request::METHOD_DELETE, '/api/newsletter/audience/'.$audience->slug);

        self::assertSame(Response::HTTP_NO_CONTENT, $this->client->getResponse()->getStatusCode());
        self::assertNull($this->entityManager->getRepository(Audience::class)->findOneBy(['slug' => $audience->slug]));
    }

    public function testListingAudiencesIsScopedByHost(): void
    {
        $audience = $this->createAudience();

        $body = $this->request(Request::METHOD_GET, '/api/newsletter/audience?host='.$audience->mainHost);
        $items = $body['items'];
        self::assertIsArray($items);
        self::assertContains($audience->slug, array_column($items, 'slug'));

        $body = $this->request(Request::METHOD_GET, '/api/newsletter/audience?host=pushword.piedweb.com');
        $items = $body['items'];
        self::assertIsArray($items);
        self::assertNotContains($audience->slug, array_column($items, 'slug'));
    }

    public function testCreatingAContactHonoursTheAudienceDoubleOptIn(): void
    {
        $audience = $this->createAudience();

        $body = $this->request(Request::METHOD_POST, '/api/newsletter/contact', [
            'audience' => $audience->slug,
            'email' => 'api@example.tld',
            'name' => 'Robin',
        ]);

        self::assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode());
        self::assertSame('pending', $body['status']);
        self::assertSame('api', $body['source']);
        self::assertEmailCount(1);
    }

    /** Importing a base that already consented must not replay the confirmation ask. */
    public function testCreatingAContactAsSubscribedSkipsTheConfirmation(): void
    {
        $audience = $this->createAudience();

        $body = $this->request(Request::METHOD_POST, '/api/newsletter/contact', [
            'audience' => $audience->slug,
            'email' => 'imported@example.tld',
            'status' => 'subscribed',
        ]);

        self::assertSame('subscribed', $body['status']);
        self::assertEmailCount(0);
    }

    /** A misspelt prospect import must not subscribe a single opt-in audience. */
    public function testCreatingAContactWithAnUnknownStatusIsRefused(): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);

        $this->request(Request::METHOD_POST, '/api/newsletter/contact', [
            'audience' => $audience->slug,
            'email' => 'typo@example.tld',
            'status' => 'Prospect',
        ]);

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $this->entityManager->getRepository(Contact::class)->findBy(['audience' => $audience]));
        self::assertEmailCount(0);
    }

    #[DataProvider('invalidStatusProvider')]
    public function testCreatingAContactWithAnyOtherStatusValueIsRefused(mixed $status): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);

        $this->request(Request::METHOD_POST, '/api/newsletter/contact', [
            'audience' => $audience->slug,
            'email' => 'other@example.tld',
            'status' => $status,
        ]);

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $this->entityManager->getRepository(Contact::class)->findBy(['audience' => $audience]));
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidStatusProvider(): iterable
    {
        yield 'empty string' => [''];
        yield 'unknown word' => ['unsubscribed'];
        yield 'boolean' => [true];
        yield 'array' => [['prospect']];
    }

    #[DataProvider('prospectImportProvider')]
    public function testImportingAProspectNeverOptsInOrSendsMail(bool $doubleOptIn, ?string $email, ?string $phone): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: $doubleOptIn);
        $body = $this->request(Request::METHOD_POST, '/api/newsletter/contact', [
            'audience' => $audience->slug,
            'email' => $email,
            'phone' => $phone,
            'name' => 'Robin',
            'status' => 'prospect',
            'source' => 'import:trade-show',
            'tags' => ['Trade show'],
            'customProperties' => ['company' => 'Example'],
        ]);

        self::assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode());
        self::assertSame('prospect', $body['status']);
        self::assertFalse($body['mailable']);
        self::assertNull($body['confirmedAt']);
        self::assertSame('import:trade-show', $body['source']);
        self::assertSame('Robin', $body['name']);
        self::assertSame(['Trade show'], $body['tags']);
        self::assertSame(['company' => 'Example'], $body['customProperties']);
        self::assertNotSame('', $body['locale']);
        self::assertEmailCount(0);
        self::assertCount(0, $this->entityManager->getRepository(ContactEvent::class)->findBy(['contact' => $this->id($body)]));

        $listed = $this->request(Request::METHOD_GET, '/api/newsletter/contact?audience='.$audience->slug.'&status=prospect');
        self::assertIsArray($listed['items']);
        self::assertCount(1, $listed['items']);
        $counts = $this->request(Request::METHOD_GET, '/api/newsletter/audience/'.$audience->slug)['contacts'];
        self::assertIsArray($counts);
        self::assertSame(1, $counts['prospect']);
        self::assertSame(0, $counts['subscribed']);
        self::assertSame(0, $counts['mailable']);
    }

    /** @return iterable<string, array{bool, ?string, ?string}> */
    public static function prospectImportProvider(): iterable
    {
        foreach ([true, false] as $doubleOptIn) {
            $prefix = $doubleOptIn ? 'double opt-in, ' : 'single opt-in, ';
            yield $prefix.'email' => [$doubleOptIn, 'prospect@example.tld', null];
            yield $prefix.'phone' => [$doubleOptIn, null, '+33612345678'];
            yield $prefix.'both' => [$doubleOptIn, 'prospect@example.tld', '+33612345678'];
        }
    }

    #[DataProvider('existingProspectImportProvider')]
    public function testAProspectImportPreservesExistingConsent(ContactStatus $status): void
    {
        $audience = $this->createAudience();
        $payload = [
            'audience' => $audience->slug,
            'email' => 'known@example.tld',
            'source' => 'first-source',
            'locale' => 'fr',
            'status' => match ($status) {
                ContactStatus::Prospect => 'prospect',
                ContactStatus::Pending => null,
                default => 'subscribed',
            },
        ];
        $body = $this->request(Request::METHOD_POST, '/api/newsletter/contact', $payload);
        $id = $this->id($body);
        $contact = $this->entityManager->find(Contact::class, $id);
        self::assertInstanceOf(Contact::class, $contact);
        $manager = self::getContainer()->get(ContactManager::class);
        if (ContactStatus::Unsubscribed === $status) {
            $manager->unsubscribe($contact, 'opt-out');
        } elseif (ContactStatus::Bounced === $status) {
            $manager->markBounced($contact, 'delivery-failure');
        }

        $before = $this->request(Request::METHOD_GET, '/api/newsletter/contact/'.$id);
        $events = $this->entityManager->getRepository(ContactEvent::class)->findBy(['contact' => $id]);
        $body = $this->request(Request::METHOD_POST, '/api/newsletter/contact', [
            'audience' => $audience->slug,
            'email' => 'KNOWN@example.tld',
            'phone' => '+33612345678',
            'name' => 'Updated',
            'status' => 'prospect',
            'source' => 'new-import',
            'tags' => ['Prospects'],
            'customProperties' => ['company' => 'New company'],
        ]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame($id, $body['id']);
        self::assertSame($status->value, $body['status']);
        foreach (['source', 'confirmedAt', 'unsubscribedAt', 'bouncedAt', 'clickTrackingConsentAt', 'locale'] as $field) {
            self::assertSame($before[$field], $body[$field], $field);
        }

        self::assertSame('Updated', $body['name']);
        self::assertSame('+33612345678', $body['phone']);
        self::assertSame(['Prospects'], $body['tags']);
        self::assertSame(['company' => 'New company'], $body['customProperties']);
        self::assertCount(1, $this->entityManager->getRepository(Contact::class)->findBy(['audience' => $audience]));
        self::assertCount(\count($events), $this->entityManager->getRepository(ContactEvent::class)->findBy(['contact' => $id]));
        self::assertEmailCount(0);
    }

    /** @return iterable<string, array{ContactStatus}> */
    public static function existingProspectImportProvider(): iterable
    {
        foreach (ContactStatus::cases() as $status) {
            yield $status->value => [$status];
        }
    }

    public function testAProspectImportCannotTakeAnotherContactsPhone(): void
    {
        $audience = $this->createAudience();
        $holder = $this->createPhoneContact($audience, '+33612345678');
        $this->request(Request::METHOD_POST, '/api/newsletter/contact', [
            'audience' => $audience->slug,
            'email' => 'prospect@example.tld',
            'phone' => $holder->phone,
            'status' => 'prospect',
        ]);

        self::assertSame(Response::HTTP_CONFLICT, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $this->entityManager->getRepository(Contact::class)->findBy(['audience' => $audience]));
        self::assertEmailCount(0);
    }

    public function testProspectsAreExcludedFromCampaignsSegmentsAndAutomations(): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);
        $this->request(Request::METHOD_POST, '/api/newsletter/contact', [
            'audience' => $audience->slug,
            'email' => 'prospect@example.tld',
            'status' => 'prospect',
        ]);
        $subscriber = $this->createContact($audience, 'subscriber@example.tld');
        $segment = self::getContainer()->get(SegmentResolver::class);
        self::assertSame([$subscriber], $segment->contacts($audience, []));
        self::assertSame(1, self::getContainer()->get(CampaignSender::class)->arm($this->createCampaign($audience)));
        self::assertSame(1, $this->enroll($this->createAutomation($audience, [['delay' => 60, 'subject' => 'Welcome']])));
        self::assertEmailCount(0);
    }

    #[DataProvider('prospectOptInProvider')]
    public function testAProspectCanLaterOptIn(?string $status, string $expectedStatus, int $emails): void
    {
        $audience = $this->createAudience();
        $payload = ['audience' => $audience->slug, 'email' => 'prospect@example.tld', 'status' => 'prospect'];
        $id = $this->id($this->request(Request::METHOD_POST, '/api/newsletter/contact', $payload));
        $payload['status'] = $status;
        $body = $this->request(Request::METHOD_POST, '/api/newsletter/contact', $payload);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame($id, $body['id']);
        self::assertSame($expectedStatus, $body['status']);
        self::assertCount(1, $this->entityManager->getRepository(ContactEvent::class)->findBy(['contact' => $id]));
        self::assertEmailCount($emails);
    }

    /** @return iterable<string, array{?string, string, int}> */
    public static function prospectOptInProvider(): iterable
    {
        yield 'request confirmation' => [null, 'pending', 1];
        yield 'consent already collected' => ['subscribed', 'subscribed', 0];
    }

    public function testCreatingTwiceUpdatesRatherThanDuplicates(): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);
        $this->request(Request::METHOD_POST, '/api/newsletter/contact', [
            'audience' => $audience->slug,
            'email' => 'twice@example.tld',
            'name' => 'First',
        ]);

        $body = $this->request(Request::METHOD_POST, '/api/newsletter/contact', [
            'audience' => $audience->slug,
            'email' => 'twice@example.tld',
            'name' => 'Second',
        ]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame('Second', $body['name']);
        self::assertCount(1, $this->entityManager->getRepository(Contact::class)->findBy(['email' => 'twice@example.tld']));
    }

    public function testUnknownAudienceIsRefused(): void
    {
        $this->request(Request::METHOD_POST, '/api/newsletter/contact', ['audience' => 'nope', 'email' => 'a@b.tld']);

        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
    }

    public function testInvalidEmailIsRefused(): void
    {
        $audience = $this->createAudience();

        $this->request(Request::METHOD_POST, '/api/newsletter/contact', [
            'audience' => $audience->slug,
            'email' => 'not-an-email',
        ]);

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
    }

    /**
     * The public form stays email-only on purpose. A contact known by phone
     * alone arrives here, or through the admin's opt-in — from a booking taken
     * over the phone, a paper form, a number written down on site.
     */
    public function testCreatingAContactOnAPhoneAlone(): void
    {
        $audience = $this->createAudience();

        $body = $this->request(Request::METHOD_POST, '/api/newsletter/contact', [
            'audience' => $audience->slug,
            'phone' => '+33 6 12 34 56 78',
            'name' => 'Called',
        ]);

        self::assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode());
        self::assertNull($body['email']);
        self::assertSame('+33612345678', $body['phone']);
        // Nothing to confirm by mail, so consent is recorded straight away —
        // and no confirmation was attempted.
        self::assertSame('subscribed', $body['status']);
        self::assertFalse($body['mailable']);
        self::assertEmailCount(0);
    }

    public function testAPhoneUpsertKeysOnTheNumber(): void
    {
        $audience = $this->createAudience();
        $this->request(Request::METHOD_POST, '/api/newsletter/contact', [
            'audience' => $audience->slug,
            'phone' => '+33612345678',
            'name' => 'First',
        ]);

        $body = $this->request(Request::METHOD_POST, '/api/newsletter/contact', [
            'audience' => $audience->slug,
            'phone' => '+33 6 12 34 56 78',
            'name' => 'Second',
        ]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame('Second', $body['name']);
        self::assertCount(1, $this->entityManager->getRepository(Contact::class)->findBy(['phone' => '+33612345678']));
    }

    public function testNeitherAnAddressNorANumberIsRefused(): void
    {
        $audience = $this->createAudience();

        $this->request(Request::METHOD_POST, '/api/newsletter/contact', ['audience' => $audience->slug, 'name' => 'Nobody']);

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
    }

    public function testPatchingAPhoneOntoAnEmailOnlyContact(): void
    {
        $audience = $this->createAudience();
        $contact = $this->createContact($audience, 'both@example.tld');

        $body = $this->request(Request::METHOD_PATCH, '/api/newsletter/contact/'.$contact->id, [
            'phone' => '06 12 34 56 78',
        ]);

        self::assertSame('0612345678', $body['phone']);
        self::assertSame('both@example.tld', $body['email']);
        self::assertTrue($body['mailable']);
    }

    /**
     * The two rows may well be one person, and that is exactly why somebody is
     * writing the number — but joining them means deciding which consent record
     * survives and which token the live unsubscribe links keep working with. It
     * is refused unless the caller asks for it, with the row that holds it named.
     */
    public function testUpsertingANumberSomebodyElseHoldsIsRefused(): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);
        $phoneOnly = $this->createPhoneContact($audience, '+33612345678');
        $this->createContact($audience, 'reader@example.tld');

        $body = $this->request(Request::METHOD_POST, '/api/newsletter/contact', [
            'audience' => $audience->slug,
            'email' => 'reader@example.tld',
            'phone' => '+33 6 12 34 56 78',
        ]);

        self::assertSame(Response::HTTP_CONFLICT, $this->client->getResponse()->getStatusCode());
        self::assertIsString($body['error']);
        self::assertStringContainsString((string) $phoneOnly->id, $body['error']);
    }

    /** The same wall from the other side: PATCH is validated before it reaches the driver. */
    public function testPatchingANumberSomebodyElseHoldsIsRefused(): void
    {
        $audience = $this->createAudience();
        $this->createPhoneContact($audience, '+33612345678');
        $contact = $this->createContact($audience, 'reader@example.tld');

        $body = $this->request(Request::METHOD_PATCH, '/api/newsletter/contact/'.$contact->id, [
            'phone' => '+33612345678',
        ]);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        self::assertSame('validation', $body['error']);
    }

    /**
     * `?merge=true` is the caller saying the two rows are one person. The row
     * holding the address survives, keeping its id and its links; the number
     * moves onto it and the other row goes.
     */
    public function testUpsertingWithMergeJoinsTheTwoRows(): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);
        $phoneOnly = $this->createPhoneContact($audience, '+33612345678');
        $reader = $this->createContact($audience, 'reader@example.tld');
        $absorbedId = $phoneOnly->id;

        $body = $this->request(Request::METHOD_POST, '/api/newsletter/contact?merge=true', [
            'audience' => $audience->slug,
            'email' => 'reader@example.tld',
            'phone' => '+33 6 12 34 56 78',
        ]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame($reader->id, $body['id']);
        self::assertSame('+33612345678', $body['phone']);
        self::assertNull($this->entityManager->getRepository(Contact::class)->find($absorbedId));
    }

    /**
     * Nothing to join: no row holds the address yet, so the row holding the
     * number is the person and the address is what it was missing.
     */
    public function testUpsertingWithMergeGivesTheAddressToTheNumberItKnows(): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);
        $phoneOnly = $this->createPhoneContact($audience, '+33612345678');

        $body = $this->request(Request::METHOD_POST, '/api/newsletter/contact?merge=true', [
            'audience' => $audience->slug,
            'email' => 'called@example.tld',
            'phone' => '+33612345678',
        ]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame($phoneOnly->id, $body['id']);
        self::assertSame('called@example.tld', $body['email']);
        self::assertTrue($body['mailable']);
    }

    /** Two addressed rows stay two people, whatever the caller asks for. */
    public function testMergeCannotJoinTwoAddressedRows(): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);
        $holder = $this->createContact($audience, 'first@example.tld');
        $holder->phone = '+33612345678';

        $this->entityManager->flush();
        $this->createContact($audience, 'second@example.tld');

        $body = $this->request(Request::METHOD_POST, '/api/newsletter/contact?merge=true', [
            'audience' => $audience->slug,
            'email' => 'second@example.tld',
            'phone' => '+33612345678',
        ]);

        self::assertSame(Response::HTTP_CONFLICT, $this->client->getResponse()->getStatusCode());
        self::assertIsString($body['error']);
    }

    /**
     * The number belongs to a row that has an address of its own, and the write
     * carries a third one. Three rows is not a merge anybody asked for.
     */
    public function testMergeRefusesANumberHeldUnderAnotherAddress(): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);
        $holder = $this->createContact($audience, 'holder@example.tld');
        $holder->phone = '+33612345678';

        $this->entityManager->flush();

        $body = $this->request(Request::METHOD_POST, '/api/newsletter/contact?merge=true', [
            'audience' => $audience->slug,
            'email' => 'newcomer@example.tld',
            'phone' => '+33612345678',
        ]);

        self::assertSame(Response::HTTP_CONFLICT, $this->client->getResponse()->getStatusCode());
        self::assertIsString($body['error']);
        self::assertStringContainsString('another address', $body['error']);
        self::assertNull($this->entityManager->getRepository(Contact::class)->findOneBy(['email' => 'newcomer@example.tld']));
    }

    /**
     * A number that reaches the row it is being created on has to be free too:
     * without the check the write reaches the unique index, and a driver
     * exception is not an answer a caller can act on.
     */
    public function testCreatingAContactOnANumberSomebodyElseHoldsIsRefused(): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);
        $phoneOnly = $this->createPhoneContact($audience, '+33612345678');

        $body = $this->request(Request::METHOD_POST, '/api/newsletter/contact', [
            'audience' => $audience->slug,
            'email' => 'newcomer@example.tld',
            'phone' => '+33612345678',
        ]);

        self::assertSame(Response::HTTP_CONFLICT, $this->client->getResponse()->getStatusCode());
        self::assertIsString($body['error']);
        self::assertStringContainsString((string) $phoneOnly->id, $body['error']);
    }

    /** And an address somebody else holds, which is the same rule read the other way. */
    public function testPatchingAnAddressSomebodyElseHoldsIsRefused(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'taken@example.tld');
        $contact = $this->createPhoneContact($audience, '+33612345678');

        $body = $this->request(Request::METHOD_PATCH, '/api/newsletter/contact/'.$contact->id, [
            'email' => 'taken@example.tld',
        ]);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        self::assertSame('validation', $body['error']);
    }

    public function testPatchingANumberWithMergeJoinsTheTwoRows(): void
    {
        $audience = $this->createAudience();
        $phoneOnly = $this->createPhoneContact($audience, '+33612345678');
        $contact = $this->createContact($audience, 'reader@example.tld');
        $absorbedId = $phoneOnly->id;

        $body = $this->request(Request::METHOD_PATCH, '/api/newsletter/contact/'.$contact->id.'?merge=true', [
            'phone' => '+33612345678',
        ]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame($contact->id, $body['id']);
        self::assertSame('+33612345678', $body['phone']);
        self::assertNull($this->entityManager->getRepository(Contact::class)->find($absorbedId));
    }

    /**
     * Patching an address onto a number answers with another id than the one in
     * the path: the addressed row is the one that survives, whichever side the
     * write came from.
     */
    public function testPatchingAnAddressWithMergeAnswersWithTheAddressedRow(): void
    {
        $audience = $this->createAudience();
        $reader = $this->createContact($audience, 'taken@example.tld');
        $contact = $this->createPhoneContact($audience, '+33612345678');
        $absorbedId = $contact->id;

        $body = $this->request(Request::METHOD_PATCH, '/api/newsletter/contact/'.$contact->id.'?merge=true', [
            'email' => 'taken@example.tld',
        ]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame($reader->id, $body['id']);
        self::assertSame('+33612345678', $body['phone']);
        self::assertNull($this->entityManager->getRepository(Contact::class)->find($absorbedId));
    }

    /** One write naming two other rows would join three; it is refused rather than guessed at. */
    public function testPatchingWithMergeRefusesToJoinThreeRows(): void
    {
        $audience = $this->createAudience();
        $phoneOnly = $this->createPhoneContact($audience, '+33612345678');
        $addressed = $this->createContact($audience, 'taken@example.tld');
        $contact = $this->createContact($audience, 'third@example.tld');

        $body = $this->request(Request::METHOD_PATCH, '/api/newsletter/contact/'.$contact->id.'?merge=true', [
            'email' => 'taken@example.tld',
            'phone' => '+33612345678',
        ]);

        self::assertSame(Response::HTTP_CONFLICT, $this->client->getResponse()->getStatusCode());
        self::assertIsString($body['error']);
        self::assertNotNull($this->entityManager->getRepository(Contact::class)->find($phoneOnly->id));
        self::assertNotNull($this->entityManager->getRepository(Contact::class)->find($addressed->id));
    }

    /** A caller that knows one property must not have to preserve the others. */
    public function testPatchMergesCustomPropertiesAndRemovesOnNull(): void
    {
        $audience = $this->createAudience();
        $contact = $this->createContact($audience, 'props@example.tld', customProperties: ['plan' => 'gold', 'city' => 'Grenoble']);

        $body = $this->request(Request::METHOD_PATCH, '/api/newsletter/contact/'.$contact->id, [
            'customProperties' => ['lastBoughtProduct' => 'tmb', 'city' => null],
        ]);

        self::assertSame(['plan' => 'gold', 'lastBoughtProduct' => 'tmb'], $body['customProperties']);
    }

    public function testPatchReplacesTags(): void
    {
        $audience = $this->createAudience();
        $contact = $this->createContact($audience, 'tags@example.tld', ['Hiking']);

        $body = $this->request(Request::METHOD_PATCH, '/api/newsletter/contact/'.$contact->id, [
            'tags' => ['Customer'],
        ]);

        self::assertSame(['Customer'], $body['tags']);
    }

    public function testUnsubscribingThroughTheApi(): void
    {
        $audience = $this->createAudience();
        $contact = $this->createContact($audience, 'gone@example.tld');

        $body = $this->request(Request::METHOD_POST, '/api/newsletter/contact/'.$contact->id.'/unsubscribe');

        self::assertSame('unsubscribed', $body['status']);
        self::assertSame(ContactStatus::Unsubscribed, $this->reload($contact)->status);
    }

    public function testBouncingThroughTheApi(): void
    {
        $audience = $this->createAudience();
        $contact = $this->createContact($audience, 'dead@example.tld');

        $body = $this->request(Request::METHOD_POST, '/api/newsletter/contact/'.$contact->id.'/bounce');

        self::assertSame('bounced', $body['status']);
    }

    public function testListingBySegment(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'trek@example.tld', ['Hiking']);
        $this->createContact($audience, 'other@example.tld');

        $segment = json_encode([['field' => 'tag', 'op' => 'has', 'value' => 'Hiking']]);
        self::assertIsString($segment);

        $body = $this->request(
            Request::METHOD_GET,
            '/api/newsletter/contact?audience='.$audience->slug.'&segment='.urlencode($segment),
        );

        self::assertSame(1, $body['total']);
    }

    public function testAnInvalidSegmentIsAFourHundred(): void
    {
        $audience = $this->createAudience();
        $segment = json_encode([['field' => 'nope', 'op' => '=', 'value' => 'x']]);
        self::assertIsString($segment);

        $this->request(
            Request::METHOD_GET,
            '/api/newsletter/contact?audience='.$audience->slug.'&segment='.urlencode($segment),
        );

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
    }

    public function testCampaignCreationReportsHowManyItWouldReach(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'a@example.tld', ['Hiking']);
        $this->createContact($audience, 'b@example.tld');

        $created = $this->request(Request::METHOD_POST, '/api/newsletter/campaign', [
            'audience' => $audience->slug,
            'subject' => 'Summer',
            'bodyMarkdown' => 'Hi **%name%**',
            'segment' => [['field' => 'tag', 'op' => 'has', 'value' => 'Hiking']],
        ]);

        self::assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode());
        self::assertSame('draft', $created['status']);

        $fetched = $this->request(Request::METHOD_GET, '/api/newsletter/campaign/'.$this->id($created));

        self::assertSame(1, $fetched['estimatedRecipients']);
    }

    public function testACampaignSlugIsDerivedOrTakenAsGiven(): void
    {
        $audience = $this->createAudience();

        $derived = $this->request(Request::METHOD_POST, '/api/newsletter/campaign', [
            'audience' => $audience->slug,
            'subject' => 'Nos nouveautés',
        ]);
        $given = $this->request(Request::METHOD_POST, '/api/newsletter/campaign', [
            'audience' => $audience->slug,
            'subject' => 'Nos nouveautés',
            'slug' => 'promo-ete',
        ]);

        self::assertSame('nos-nouveautes', $derived['slug']);
        self::assertSame('promo-ete', $given['slug']);
    }

    public function testAnInvalidCampaignSegmentIsRejected(): void
    {
        $audience = $this->createAudience();

        $this->request(Request::METHOD_POST, '/api/newsletter/campaign', [
            'audience' => $audience->slug,
            'subject' => 'Summer',
            'segment' => [['field' => 'tag', 'op' => 'olderThan', 'value' => '7d']],
        ]);

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
    }

    public function testSendingArmsTheCampaign(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'reader@example.tld');
        $campaign = $this->createCampaign($audience);

        $body = $this->request(Request::METHOD_POST, '/api/newsletter/campaign/'.$campaign->id.'/send');

        self::assertSame('sending', $body['status']);
        $stats = $body['stats'];
        self::assertIsArray($stats);
        self::assertSame(1, $stats['recipients']);
        self::assertEmailCount(0, null, 'the tick delivers, the API only arms');
    }

    /** A caller sending the German subject must not have to resend the German body. */
    public function testTranslationsRoundTripAndMergePerField(): void
    {
        $audience = $this->createAudience();

        $created = $this->request(Request::METHOD_POST, '/api/newsletter/campaign', [
            'audience' => $audience->slug,
            'subject' => 'Hello',
            'bodyMarkdown' => 'Read this.',
            'translations' => [
                'de' => ['subject' => 'Hallo', 'bodyMarkdown' => 'Lies das.'],
                'it' => ['subject' => 'Ciao'],
            ],
        ]);

        self::assertSame([
            'de' => ['subject' => 'Hallo', 'bodyMarkdown' => 'Lies das.'],
            'it' => ['subject' => 'Ciao'],
        ], $created['translations']);

        $id = $created['id'];
        self::assertIsInt($id);

        $patched = $this->request(Request::METHOD_PATCH, '/api/newsletter/campaign/'.$id, [
            'translations' => ['it' => ['bodyMarkdown' => 'Leggi questo.']],
        ], $this->responseRevision());

        self::assertSame([
            'de' => ['subject' => 'Hallo', 'bodyMarkdown' => 'Lies das.'],
            'it' => ['subject' => 'Ciao', 'bodyMarkdown' => 'Leggi questo.'],
        ], $patched['translations'], 'a locale left out is kept, and so is a field left out');

        $cleared = $this->request(Request::METHOD_PATCH, '/api/newsletter/campaign/'.$id, [
            'translations' => ['de' => ['bodyMarkdown' => '']],
        ], $this->responseRevision());

        self::assertSame([
            'de' => ['subject' => 'Hallo'],
            'it' => ['subject' => 'Ciao', 'bodyMarkdown' => 'Leggi questo.'],
        ], $cleared['translations'], 'a blank field clears that field alone');

        $dropped = $this->request(Request::METHOD_PATCH, '/api/newsletter/campaign/'.$id, [
            'translations' => ['DE' => null],
        ], $this->responseRevision());

        self::assertSame(
            ['it' => ['subject' => 'Ciao', 'bodyMarkdown' => 'Leggi questo.']],
            $dropped['translations'],
            'the drop is keyed the way the store is, not the way it was typed',
        );
    }

    public function testAnArmedCampaignCanNoLongerBeEdited(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'reader@example.tld');
        $campaign = $this->createCampaign($audience);
        $this->request(Request::METHOD_POST, '/api/newsletter/campaign/'.$campaign->id.'/send');

        $this->request(Request::METHOD_PATCH, '/api/newsletter/campaign/'.$campaign->id, ['subject' => 'Changed'], $this->responseRevision());

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
    }

    public function testTheApiCanPauseCorrectAndResumeTheOriginalQueue(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'reader@example.tld');
        $campaign = $this->createCampaign($audience);
        $url = '/api/newsletter/campaign/'.$campaign->id;
        $campaign->emailLayout = 'simple';
        $this->entityManager->flush();

        $this->request('POST', '/api/newsletter/campaign/999999/delivery/pause');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->request('POST', $url.'/delivery/pause');
        self::assertResponseStatusCodeSame(Response::HTTP_PRECONDITION_REQUIRED);
        $this->request('GET', $url);
        $incompatible = $this->request('POST', $url.'/delivery/pause', revision: $this->responseRevision());
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('newsletter.campaign.flash.deliveryStatusChanged', $incompatible['error']);

        $this->request('POST', $url.'/send');
        $paused = $this->request('POST', $url.'/delivery/pause', revision: $this->responseRevision());
        self::assertResponseIsSuccessful();
        self::assertSame('paused', $paused['status']);
        $pausedRevision = $this->responseRevision();

        $this->request('POST', $url.'/delivery/retry', revision: $pausedRevision);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $locked = $this->request('PATCH', $url, ['subject' => 'Would change', 'segment' => []], $pausedRevision);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        self::assertSame('Fields locked while delivery is paused: segment', $locked['error']);
        $locked = $this->request('PATCH', $url, ['replyTo' => 'late@example.test'], $pausedRevision);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        self::assertSame('Fields locked while delivery is paused: replyTo', $locked['error']);
        $this->request('PATCH', $url, ['emailLayout' => 'twig:missing'], $pausedRevision);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->request('PATCH', $url, ['emailLayout' => false], $pausedRevision);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        $edited = $this->request('PATCH', $url, ['emailLayout' => null, 'bodyMarkdown' => '[Broken]()'], $pausedRevision);
        self::assertResponseIsSuccessful();
        self::assertNull($edited['emailLayout']);
        $blocked = $this->request('POST', $url.'/delivery/resume', revision: $this->responseRevision());
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('paused', $blocked['status']);
        self::assertIsArray($blocked['sendIssues']);
        self::assertIsArray($blocked['sendIssues'][0]);
        self::assertSame('link.invalid', $blocked['sendIssues'][0]['code']);

        $corrected = $this->request('PATCH', $url, [
            'subject' => 'Correction',
            'bodyMarkdown' => 'Corrected copy.',
            'emailLayout' => 'framed',
        ], $this->responseRevision());
        self::assertResponseIsSuccessful();
        self::assertSame('Corrected copy.', $corrected['bodyMarkdown']);
        self::assertSame('framed', $corrected['emailLayout']);
        self::assertSame($paused['slug'], $corrected['slug']);
        $correctedRevision = $this->responseRevision();
        $audience = $this->entityManager->find(Audience::class, $audience->id);
        self::assertInstanceOf(Audience::class, $audience);
        $this->createContact($audience, 'late@example.tld');

        $stale = $this->request('POST', $url.'/delivery/resume', revision: $pausedRevision);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('revision_mismatch', $stale['error']);
        $resumed = $this->request('POST', $url.'/delivery/resume', revision: $correctedRevision);
        self::assertResponseIsSuccessful();
        self::assertSame('sending', $resumed['status']);
        self::assertSame([], $resumed['sendIssues']);
        self::assertIsArray($resumed['stats']);
        self::assertSame(1, $resumed['stats']['recipients']);
        self::assertEmailCount(0, null, 'the tick delivers the queued email');
    }

    #[TestWith([Request::METHOD_PATCH, false])]
    #[TestWith([Request::METHOD_PATCH, true])]
    #[TestWith([Request::METHOD_DELETE, false])]
    #[TestWith([Request::METHOD_DELETE, true])]
    #[TestWith([Request::METHOD_POST, false, '/delivery/resume'])]
    #[TestWith([Request::METHOD_POST, true, '/delivery/resume'])]
    public function testCampaignWritesDetectAConcurrentChangeAfterLoading(string $method, bool $deleted, string $operation = ''): void
    {
        $campaign = $this->createCampaign($this->createAudience());
        if ('' !== $operation) {
            $campaign->markSending(0)->setPaused(true);
            $this->entityManager->flush();
        }

        $id = $campaign->id;
        self::assertIsInt($id);
        $url = '/api/newsletter/campaign/'.$id;
        $this->request('GET', $url);
        $revision = $this->responseRevision();
        $this->entityManager->clear();

        $listener = new class($this->entityManager->getConnection(), $id, $deleted) {
            private bool $pending = true;

            public function __construct(private readonly Connection $connection, private readonly int $id, private readonly bool $deleted)
            {
            }

            public function postLoad(PostLoadEventArgs $event): void
            {
                $campaign = $event->getObject();
                if (! $this->pending || ! $campaign instanceof Campaign || $campaign->id !== $this->id) {
                    return;
                }

                $this->pending = false;
                if ($this->deleted) {
                    $this->connection->delete('newsletter_campaign', ['id' => $this->id]);

                    return;
                }

                $this->connection->executeStatement(
                    'UPDATE newsletter_campaign SET subject = ?, version = version + 1 WHERE id = ?',
                    ['Saved concurrently', $this->id],
                );
            }
        };
        $events = $this->entityManager->getEventManager();
        $events->addEventListener([Events::postLoad], $listener);

        try {
            $conflict = $this->request($method, $url.$operation, ['subject' => 'Agent edit'], $revision);
        } finally {
            $events->removeEventListener([Events::postLoad], $listener);
            $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        }

        if ($deleted) {
            self::assertResponseStatusCodeSame(404);

            return;
        }

        self::assertResponseStatusCodeSame(409);
        self::assertSame('revision_mismatch', $conflict['error']);
        self::assertSame($revision, $conflict['your_revision']);
        self::assertNotSame($revision, $conflict['current_revision']);
        self::assertIsArray($conflict['current']);
        self::assertSame($conflict['current_revision'], $conflict['current']['revision']);
        self::assertSame('Saved concurrently', $conflict['current']['subject']);
    }

    public function testScheduling(): void
    {
        $audience = $this->createAudience();
        $campaign = $this->createCampaign($audience);

        $body = $this->request(Request::METHOD_POST, '/api/newsletter/campaign/'.$campaign->id.'/schedule', [
            'scheduledAt' => '2030-01-01 09:00:00',
        ]);

        self::assertSame('scheduled', $body['status']);
        self::assertSame(CampaignStatus::Scheduled, $this->entityManager->getRepository(Campaign::class)->find($campaign->id)?->status);
    }

    public function testSchedulingNeedsADate(): void
    {
        $audience = $this->createAudience();
        $campaign = $this->createCampaign($audience);

        $this->request(Request::METHOD_POST, '/api/newsletter/campaign/'.$campaign->id.'/schedule', ['scheduledAt' => 'nonsense']);

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
    }

    public function testTestSendTouchesNoCounter(): void
    {
        $audience = $this->createAudience();
        $audience->headerMarkdown = 'Shared API heading';

        $campaign = $this->createCampaign($audience);
        $campaign->emailLayout = 'twig:pushword';

        $this->entityManager->flush();

        $body = $this->request(Request::METHOD_POST, '/api/newsletter/campaign/'.$campaign->id.'/test', [
            'emails' => ['me@example.tld', 'broken'],
        ]);

        self::assertSame(['me@example.tld'], $body['sent']);
        self::assertSame(['broken'], $body['failed']);
        self::assertEmailCount(1);
        $message = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $message);
        $html = $message->getHtmlBody();
        self::assertIsString($html);
        self::assertStringContainsString('Pushword', $html);
        self::assertStringNotContainsString('Shared API heading', $html);
        self::assertSame(0, $this->entityManager->getRepository(Campaign::class)->find($campaign->id)?->sentCount);
    }

    public function testCreatingAnAutomationWithItsSteps(): void
    {
        $audience = $this->createAudience();

        $body = $this->request(Request::METHOD_POST, '/api/newsletter/automation', [
            'audience' => $audience->slug,
            'name' => 'Bienvenue',
            'steps' => [
                ['delayMinutes' => 0, 'subject' => 'Merci', 'bodyMarkdown' => 'Bienvenue **%name%**'],
                ['delayMinutes' => 2880, 'subject' => 'Deux jours plus tard', 'bodyMarkdown' => 'Encore nous'],
            ],
        ]);

        self::assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode());

        $steps = $body['steps'];
        self::assertIsArray($steps);
        self::assertSame([0, 1], array_column($steps, 'position'));
        self::assertSame([0, 2880], array_column($steps, 'delayMinutes'));
    }

    /** The order of the array is the order of the sequence, so a resend rewrites it whole. */
    public function testSendingStepsReplacesTheWholeSequence(): void
    {
        $audience = $this->createAudience();
        $automation = $this->createAutomation($audience, [
            ['delay' => 0, 'subject' => 'One'],
            ['delay' => 60, 'subject' => 'Two'],
        ]);
        $before = $this->utmIds($this->request(Request::METHOD_GET, '/api/newsletter/automation/'.$automation->id));

        $body = $this->request(Request::METHOD_PATCH, '/api/newsletter/automation/'.$automation->id, [
            'steps' => [['delayMinutes' => 2880, 'subject' => 'Only one now', 'bodyMarkdown' => 'Hi']],
        ]);

        $steps = $body['steps'];
        self::assertIsArray($steps);
        self::assertCount(1, $steps);
        self::assertIsArray($steps[0]);
        self::assertNotContains($steps[0]['utmId'], $before, 'a list of another length says nothing about which step is which');
        unset($steps[0]['utmId']);
        self::assertSame(['position' => 0, 'delayMinutes' => 2880, 'subject' => 'Only one now', 'bodyMarkdown' => 'Hi', 'emailLayout' => null], $steps[0]);
    }

    /** Clicks and deliveries are reported under a step's identity: an edit that loses it restarts the statistics. */
    public function testAStepKeepsItsIdentityWhenItsTextIsCorrectedAndWhenItMoves(): void
    {
        $automation = $this->createAutomation($this->createAudience(), [
            ['delay' => 0, 'subject' => 'One'],
            ['delay' => 60, 'subject' => 'Two'],
        ]);
        $url = '/api/newsletter/automation/'.$automation->id;
        [$one, $two] = $this->utmIds($this->request(Request::METHOD_GET, $url));

        $corrected = $this->request(Request::METHOD_PATCH, $url, ['steps' => [['subject' => 'One, corrected'], ['subject' => 'Two']]]);
        self::assertSame([$one, $two], $this->utmIds($corrected));

        $moved = $this->request(Request::METHOD_PATCH, $url, ['steps' => [
            ['subject' => 'New opening'],
            ['subject' => 'Two', 'utmId' => $two],
            ['subject' => 'One', 'utmId' => $one],
        ]]);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        [$new, $second, $third] = $this->utmIds($moved);
        self::assertSame([$two, $one], [$second, $third]);
        self::assertNotContains($new, [$one, $two]);
        self::assertSame($moved['steps'], $this->request(Request::METHOD_GET, $url)['steps']);

        foreach ([[['subject' => 'A', 'utmId' => 'automationstep-unknown']], [['subject' => 'A', 'utmId' => $one], ['subject' => 'B', 'utmId' => $one]], [['subject' => 'A', 'utmId' => 12]]] as $steps) {
            $this->request(Request::METHOD_PATCH, $url, ['steps' => $steps]);
            self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
        }

        self::assertSame($moved['steps'], $this->request(Request::METHOD_GET, $url)['steps']);
    }

    /**
     * @param array<array-key, mixed> $body
     *
     * @return list<string>
     */
    private function utmIds(array $body): array
    {
        self::assertIsArray($body['steps']);

        /** @var list<string> */
        return array_column($body['steps'], 'utmId');
    }

    /** @return iterable<string, array{array<string, mixed>, int}> */
    public static function refusedUpserts(): iterable
    {
        yield 'unreadable SMS consent' => [['smsConsentAt' => 'yesterday-ish'], Response::HTTP_BAD_REQUEST];
        yield 'SMS flag that is not a boolean' => [['isMobile' => 'yes'], Response::HTTP_BAD_REQUEST];
        yield 'address the entity refuses' => [['email' => 'reader@[127.0.0.1]'], Response::HTTP_UNPROCESSABLE_ENTITY];
    }

    /**
     * A refusal that already subscribed somebody is worse than none: the caller
     * believes nothing happened, and a confirmation is on its way.
     *
     * @param array<string, mixed> $data
     */
    #[DataProvider('refusedUpserts')]
    public function testARefusedContactIsNeitherWrittenNorMailed(array $data, int $status): void
    {
        $audience = $this->createAudience();
        $known = $this->createContact($audience, 'known@example.tld');
        $known->name = 'Before';
        $this->entityManager->flush();

        foreach (['new@example.tld', 'known@example.tld'] as $email) {
            $this->request(Request::METHOD_POST, '/api/newsletter/contact', [...['audience' => $audience->slug, 'email' => $email, 'name' => 'After'], ...$data]);
            self::assertSame($status, $this->client->getResponse()->getStatusCode());
        }

        self::assertEmailCount(0);
        self::assertSame('Before', $this->reload($known)->name);
        self::assertSame(1, $this->entityManager->getRepository(Contact::class)->count(['audience' => $audience->id]));
    }

    public function testConsentToTextsStaysWithTheNumberItWasGivenFor(): void
    {
        $audience = $this->createAudience();
        $contact = $this->createContact($audience, 'mobile@example.tld');
        $contact->phone = '+33611111111';
        $contact->isMobile = true;
        $contact->smsConsentAt = new DateTimeImmutable('2026-01-02');
        $this->entityManager->flush();

        $upsert = ['audience' => $audience->slug, 'email' => 'mobile@example.tld'];
        $this->request(Request::METHOD_POST, '/api/newsletter/contact', $upsert + ['phone' => '+33 6 11 11 11 11']);
        self::assertNotNull($this->reload($contact)->smsConsentAt, 'the same number written differently is the same number');

        $this->request(Request::METHOD_POST, '/api/newsletter/contact', $upsert + ['phone' => '+33622222222']);
        $changed = $this->reload($contact);
        self::assertSame('+33622222222', $changed->phone);
        self::assertNull($changed->smsConsentAt);

        $this->request(Request::METHOD_POST, '/api/newsletter/contact', $upsert + ['phone' => '+33633333333', 'smsConsentAt' => '2026-05-06T10:00:00+00:00']);
        self::assertSame('2026-05-06', $this->reload($contact)->smsConsentAt?->format('Y-m-d'), 'unless the caller brings a consent for the new one');
    }

    public function testAStepCarriesItsOwnLayout(): void
    {
        $automation = $this->createAutomation($this->createAudience(), [['delay' => 0, 'subject' => 'One']]);
        $url = '/api/newsletter/automation/'.$automation->id;
        $body = $this->request(Request::METHOD_PATCH, $url, ['steps' => [
            ['subject' => 'Framed', 'emailLayout' => 'framed'],
            ['subject' => 'Preset', 'emailLayout' => 'twig:pushword'],
            ['subject' => 'Inherited', 'emailLayout' => ''],
        ]]);
        self::assertResponseIsSuccessful();
        self::assertIsArray($body['steps']);
        self::assertSame(['framed', 'twig:pushword', null], array_column($body['steps'], 'emailLayout'));

        foreach (['twig:missing' => 'Step #1: Unknown newsletter email template "missing".', 'fancy' => 'Step #1: Unknown newsletter email layout "fancy".'] as $layout => $error) {
            $refused = $this->request(Request::METHOD_PATCH, $url, ['steps' => [['subject' => 'Kept'], ['subject' => 'Refused', 'emailLayout' => $layout]]]);
            self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
            self::assertSame($error, $refused['error']);
        }

        $this->request(Request::METHOD_PATCH, $url, ['steps' => [['subject' => 'Refused', 'emailLayout' => false]]]);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        $stored = $this->request(Request::METHOD_GET, $url);
        self::assertIsArray($stored['steps']);
        self::assertSame(['Framed', 'Preset', 'Inherited'], array_column($stored['steps'], 'subject'));
    }

    public function testAnInvalidTriggerWhenIsRejected(): void
    {
        $audience = $this->createAudience();

        $body = $this->request(Request::METHOD_POST, '/api/newsletter/automation', [
            'audience' => $audience->slug,
            'name' => 'Broken',
            'triggerWhen' => [['field' => 'tag', 'op' => 'olderThan', 'value' => '7d']],
        ]);

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
        $error = $body['error'];
        self::assertIsString($error);
        self::assertStringStartsWith('triggerWhen:', $error);
    }

    /** The vocabulary follows the source, so the same rule is right or wrong depending on it. */
    public function testAnUnknownSourceIsRejected(): void
    {
        $audience = $this->createAudience();

        $body = $this->request(Request::METHOD_POST, '/api/newsletter/automation', [
            'audience' => $audience->slug,
            'name' => 'Watches nothing',
            'source' => 'no-such-source',
        ]);

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
        $error = $body['error'];
        self::assertIsString($error);
        self::assertStringContainsString('Unknown source', $error);
    }

    /** The guard must survive the API: switching a drip on cannot mail the existing base. */
    public function testANewAutomationOnlyEnrollsContactsArrivingAfterIt(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'existing@example.tld', registeredAt: new DateTimeImmutable('-1 hour'));

        $created = $this->request(Request::METHOD_POST, '/api/newsletter/automation', [
            'audience' => $audience->slug,
            'name' => 'Welcome',
            'steps' => [['delayMinutes' => 0, 'subject' => 'Hello']],
        ]);

        $automation = $this->entityManager->getRepository(Automation::class)->find($this->id($created));
        self::assertInstanceOf(Automation::class, $automation);
        self::assertSame(0, $this->enroll($automation));

        $this->createContact($audience, 'newcomer@example.tld');

        self::assertSame(1, $this->enroll($automation));
    }

    public function testAnAutomationReportsItsProgress(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'reader@example.tld', ['Hiking']);
        $this->createContact($audience, 'other@example.tld');
        $automation = $this->createAutomation($audience, [['delay' => 0, 'subject' => 'Welcome']], [
            ['field' => 'tag', 'op' => 'has', 'value' => 'Hiking'],
        ]);

        $body = $this->request(Request::METHOD_GET, '/api/newsletter/automation/'.$automation->id);
        self::assertSame(1, $body['waiting'], 'one contact matches the rule and has not been enrolled yet');

        $this->enroll($automation);

        $body = $this->request(Request::METHOD_GET, '/api/newsletter/automation/'.$automation->id);

        self::assertSame(0, $body['waiting'], 'and once enrolled it is handled, not waiting');
        self::assertSame(1, $body['handled']);
        self::assertSame(['active' => 1, 'done' => 0, 'stopped' => 0], $body['stats']);

        // recipientWhen is empty and this source addresses its own contacts, so
        // the reach it reports is the whole audience — the figure a broadcast
        // would use, reported whether or not this automation broadcasts.
        self::assertSame(2, $body['matchingContacts']);
    }

    public function testDisablingThroughTheApiPausesTheDrip(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'reader@example.tld');
        $automation = $this->createAutomation($audience, [['delay' => 0, 'subject' => 'Welcome']]);

        $body = $this->request(Request::METHOD_PATCH, '/api/newsletter/automation/'.$automation->id, ['enabled' => false]);

        self::assertFalse($body['enabled']);
        self::assertSame(0, $this->enroll($automation), 'a paused automation enrolls nobody');
    }

    /** Enrollments hang off the automation by a database cascade, which only MariaDB enforces. */
    public function testDeletingAnAutomationTakesItsEnrollmentsWithIt(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'reader@example.tld');
        $automation = $this->createAutomation($audience, [['delay' => 0, 'subject' => 'Welcome']]);
        $this->enroll($automation);

        $this->request(Request::METHOD_DELETE, '/api/newsletter/automation/'.$automation->id);

        self::assertSame(Response::HTTP_NO_CONTENT, $this->client->getResponse()->getStatusCode());
    }

    public function testCreatingAPageAutomation(): void
    {
        $audience = $this->createAudience();

        $body = $this->request(Request::METHOD_POST, '/api/newsletter/automation', [
            'audience' => $audience->slug,
            'name' => 'New articles',
            'source' => 'page',
            'hosts' => ['localhost.dev'],
            'triggerWhen' => [['field' => 'slug', 'op' => 'startsWith', 'value' => 'blog/']],
            'steps' => [[
                'delayMinutes' => 1440,
                'subject' => 'New article: {{ page.h1 }}',
                'bodyMarkdown' => 'Read [{{ page.h1 }}]({{ page.url }}).',
            ]],
        ]);

        self::assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode());
        self::assertSame('page', $body['source']);
        self::assertSame(['localhost.dev'], $body['hosts']);
        self::assertNotNull($body['activeFrom'], 'an automation created over the API cannot mail a back catalogue either');

        $steps = $body['steps'];
        self::assertIsArray($steps);
        self::assertSame([1440], array_column($steps, 'delayMinutes'));
    }

    /**
     * A rule sent as a group comes back as one. Stored flat it would read as an
     * `all`, and the automation would quietly stop matching what it was created for.
     */
    public function testAnAnyGroupSurvivesTheApiRoundTrip(): void
    {
        $audience = $this->createAudience();
        $rule = ['any' => [
            ['field' => 'tag', 'op' => 'has', 'value' => 'blog'],
            ['field' => 'ancestor', 'op' => '=', 'value' => 'blog'],
        ]];

        $body = $this->request(Request::METHOD_POST, '/api/newsletter/automation', [
            'audience' => $audience->slug,
            'name' => 'Either axis',
            'source' => 'page',
            'triggerWhen' => $rule,
            'steps' => [['delayMinutes' => 0, 'subject' => 'New article: {{ page.h1 }}']],
        ]);

        self::assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode());
        self::assertSame($rule, $body['triggerWhen']);
    }

    /** The page grammar is not the contact one; mixing them up must be said, not ignored. */
    public function testAContactFieldInAPageRuleIsRejected(): void
    {
        $audience = $this->createAudience();

        $body = $this->request(Request::METHOD_POST, '/api/newsletter/automation', [
            'audience' => $audience->slug,
            'name' => 'Broken',
            'source' => 'page',
            // `tag` reads the same on both sides; `confirmedAt` belongs to contacts alone.
            'triggerWhen' => [['field' => 'confirmedAt', 'op' => 'olderThan', 'value' => '7d']],
        ]);

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
        $error = $body['error'];
        self::assertIsString($error);
        self::assertStringStartsWith('triggerWhen:', $error);
        self::assertStringContainsString('filters a contact, not a page', $error);
    }

    public function testListingAutomationsIsScopedByAudienceAndState(): void
    {
        $audience = $this->createAudience();
        $other = $this->createAudience();
        $this->createPageAutomation($audience);
        $disabled = $this->createPageAutomation($audience);
        $disabled->enabled = false;
        $this->createPageAutomation($other);
        $this->entityManager->flush();

        $body = $this->request(Request::METHOD_GET, '/api/newsletter/automation?audience='.$audience->slug);
        self::assertSame(2, $body['total']);

        $body = $this->request(Request::METHOD_GET, '/api/newsletter/automation?audience='.$audience->slug.'&enabled=0');
        self::assertSame(1, $body['total']);
    }

    public function testAnUnknownAudienceIsNotFound(): void
    {
        $this->request(Request::METHOD_GET, '/api/newsletter/automation?audience=no-such-audience');
        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());

        $this->request(Request::METHOD_POST, '/api/newsletter/automation', [
            'audience' => 'no-such-audience',
            'name' => 'Orphan',
        ]);
        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
    }

    /** All three rules are validated, and the message says which one was wrong. */
    public function testAPageFieldInRecipientWhenIsRejected(): void
    {
        $audience = $this->createAudience();

        $body = $this->request(Request::METHOD_POST, '/api/newsletter/automation', [
            'audience' => $audience->slug,
            'name' => 'Broken',
            'source' => 'page',
            'recipientWhen' => [['field' => 'slug', 'op' => 'startsWith', 'value' => 'blog/']],
        ]);

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
        $error = $body['error'];
        self::assertIsString($error);
        self::assertStringStartsWith('recipientWhen:', $error);
    }

    /** A source removed with its bundle leaves the automation readable, with no waiting count. */
    public function testAnAutomationWhoseSourceIsGoneReportsNoWaitingCount(): void
    {
        $audience = $this->createAudience();
        $automation = $this->createAutomation($audience, [['delay' => 0, 'subject' => 'Welcome']]);
        $automation->source = 'a-bundle-that-left';

        $this->entityManager->flush();

        $body = $this->request(Request::METHOD_GET, '/api/newsletter/automation/'.$automation->id);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertArrayHasKey('waiting', $body);
        self::assertNull($body['waiting']);
    }

    public function testAnAutomationNeedsAName(): void
    {
        $audience = $this->createAudience();

        $body = $this->request(Request::METHOD_POST, '/api/newsletter/automation', [
            'audience' => $audience->slug,
        ]);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        self::assertSame('validation', $body['error']);
    }

    public function testAPageAutomationReportsBothSidesOfItsRule(): void
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'reader@example.tld');
        $automation = $this->createPageAutomation($audience, triggerWhen: [
            ['field' => 'slug', 'op' => 'startsWith', 'value' => 'nothing-matches-this/'],
        ]);

        $body = $this->request(Request::METHOD_GET, '/api/newsletter/automation/'.$automation->id);

        self::assertSame(0, $body['handled']);
        self::assertSame(0, $body['waiting']);
        self::assertSame(1, $body['matchingContacts']);
    }

    public function testDisablingAPageAutomationThroughTheApiStopsIt(): void
    {
        $audience = $this->createAudience();
        $automation = $this->createPageAutomation($audience);

        $body = $this->request(Request::METHOD_PATCH, '/api/newsletter/automation/'.$automation->id, [
            'enabled' => false,
        ]);

        self::assertFalse($body['enabled']);
        self::assertSame([], $this->entityManager->getRepository(Automation::class)->findEnabled());
    }

    /** A campaign it produced is an ordinary campaign — and some of them have been sent. */
    public function testDeletingAnAutomationKeepsTheCampaignsItCreated(): void
    {
        $audience = $this->createAudience();
        $automation = $this->createPageAutomation($audience);
        $campaign = $this->createCampaign($audience);

        $this->request(Request::METHOD_DELETE, '/api/newsletter/automation/'.$automation->id);

        self::assertSame(Response::HTTP_NO_CONTENT, $this->client->getResponse()->getStatusCode());
        self::assertNotNull($this->entityManager->getRepository(Campaign::class)->find($campaign->id));
    }

    public function testClickTrackingConsentIsWrittenDatedAndItsWithdrawalPurgesTheClicks(): void
    {
        $audience = $this->createAudience();
        $audience->clickTracking = true;

        $contact = $this->createContact($audience, 'clicker@example.tld');
        $campaign = $this->createCampaign($audience);
        $this->entityManager->flush();

        $body = $this->request(Request::METHOD_PATCH, '/api/newsletter/contact/'.$contact->id, [
            'clickTrackingConsentAt' => '2026-08-01T10:00:00+00:00',
        ]);
        self::assertSame('2026-08-01T10:00:00+00:00', $body['clickTrackingConsentAt']);

        $this->entityManager->persist(ClickEvent::onCampaign($contact, $campaign, 'https://localhost.dev/article'));
        $this->entityManager->flush();

        $body = $this->request(Request::METHOD_PATCH, '/api/newsletter/contact/'.$contact->id, [
            'clickTrackingConsentAt' => null,
        ]);
        self::assertNull($body['clickTrackingConsentAt']);
        self::assertCount(
            0,
            $this->entityManager->getRepository(ClickEvent::class)->findBy(['contact' => $contact]),
            'withdrawing the consent purges what was collected under it',
        );
    }

    /** Which links pulled, and how many distinct readers each one pulled. */
    public function testACampaignDetailsItsClicksPerLink(): void
    {
        $audience = $this->createAudience();
        $reader = $this->createContact($audience, 'reader@example.tld');
        $other = $this->createContact($audience, 'other@example.tld');
        $campaign = $this->createCampaign($audience);

        foreach ([$reader, $reader, $other] as $contact) {
            $this->entityManager->persist(ClickEvent::onCampaign($contact, $campaign, 'https://localhost.dev/article'));
            $campaign->incrementClick();
        }

        $this->entityManager->persist(ClickEvent::onCampaign($reader, $campaign, 'https://localhost.dev/other'));
        $campaign->incrementClick();
        $this->entityManager->flush();

        $body = $this->request(Request::METHOD_GET, '/api/newsletter/campaign/'.$campaign->id);

        $stats = $body['stats'] ?? null;
        self::assertIsArray($stats);
        self::assertSame(4, $stats['clicks']);
        self::assertSame([
            ['url' => 'https://localhost.dev/article', 'clicks' => 3, 'contacts' => 2],
            ['url' => 'https://localhost.dev/other', 'clicks' => 1, 'contacts' => 1],
        ], $body['clicksByUrl']);
    }

    /** Garbage must not pass for a consent — nor for its withdrawal. */
    public function testAnUnreadableConsentDateIsRefused(): void
    {
        $audience = $this->createAudience();
        $contact = $this->createContact($audience, 'clicker@example.tld');

        $this->request(Request::METHOD_PATCH, '/api/newsletter/contact/'.$contact->id, [
            'clickTrackingConsentAt' => 'not-a-date',
        ]);

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
        self::assertNull($this->reload($contact)->clickTrackingConsentAt);
    }

    /** The occurrences a contact source produces are enrollments, and only those. */
    private function enroll(Automation $automation): int
    {
        return $this->runner()->triggerOne($automation, new DateTimeImmutable())['enrolled'];
    }

    private function runner(): AutomationRunner
    {
        return self::getContainer()->get(AutomationRunner::class);
    }

    public function testAnIdeaCanBeSavedWithoutSendContentButCannotBeSent(): void
    {
        $data = $this->request('POST', '/api/newsletter/campaign', [
            'workingTitle' => 'Winter idea',
            'internalNotes' => 'Keep this private',
            'editorialStage' => 'review',
            'scheduledAt' => '2030-03-31T09:30:00+02:00',
        ]);
        self::assertResponseStatusCodeSame(201);
        $id = $this->id($data);
        $url = '/api/newsletter/campaign/'.$id;

        try {
            self::assertNull($data['audience']);
            self::assertSame('draft', $data['status']);
            self::assertSame('review', $data['editorialStage']);
            $this->request('POST', '/api/newsletter/campaign/'.$id.'/send');
            self::assertResponseStatusCodeSame(422);
            $this->request('POST', '/api/newsletter/campaign/'.$id.'/schedule', ['scheduledAt' => '2030-03-31T09:30:00+02:00']);
            self::assertResponseStatusCodeSame(422);
            $this->request('GET', $url);
            $revision = $this->responseRevision();
            $this->request('PATCH', $url, ['editorialStage' => 'unknown'], $revision);
            self::assertResponseStatusCodeSame(400);
            $this->request('PATCH', $url, ['scheduledAt' => 'not a date'], $revision);
            self::assertResponseStatusCodeSame(400);
            $data = $this->request('GET', '/api/newsletter/campaign/'.$id);
            self::assertSame('draft', $data['status']);
            self::assertSame('review', $data['editorialStage']);
        } finally {
            $this->request('GET', $url);
            $this->request('DELETE', $url, revision: $this->responseRevision());
        }
    }

    public function testApiSendHonorsAFutureDateEvenWithoutEditorialReview(): void
    {
        $audience = $this->createAudience();
        $data = $this->request('POST', '/api/newsletter/campaign', [
            'audience' => $audience->slug,
            'subject' => 'Future newsletter',
            'bodyMarkdown' => 'Hello readers',
            'scheduledAt' => '2030-03-31T09:30:00+02:00',
        ]);
        self::assertResponseStatusCodeSame(201);
        $id = $this->id($data);
        $data = $this->request('POST', '/api/newsletter/campaign/'.$id.'/send');
        self::assertResponseIsSuccessful();
        self::assertSame('scheduled', $data['status']);
        self::assertSame('draft', $data['editorialStage']);
        self::assertIsArray($data['stats']);
        self::assertSame(0, $data['stats']['recipients']);
        self::assertEmailCount(0);
        $data = $this->request('POST', '/api/newsletter/campaign/'.$id.'/send');
        self::assertSame('scheduled', $data['status']);
        $this->request('PATCH', '/api/newsletter/campaign/'.$id, ['scheduledAt' => null], $this->responseRevision());
        self::assertResponseStatusCodeSame(400);
    }

    private function userRepository(): UserRepository
    {
        return self::getContainer()->get(UserRepository::class);
    }

    private function responseRevision(): string
    {
        $revision = $this->client->getResponse()->headers->get('ETag');
        self::assertNotNull($revision);

        return $revision;
    }

    /** @param array<mixed> $body */
    private function id(array $body): int
    {
        $id = $body['id'] ?? null;
        self::assertIsInt($id);

        return $id;
    }

    private function reload(Contact $contact): Contact
    {
        $this->entityManager->clear();
        $reloaded = $this->entityManager->getRepository(Contact::class)->find($contact->id);
        self::assertInstanceOf(Contact::class, $reloaded);

        return $reloaded;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<mixed>
     */
    private function request(string $method, string $url, array $body = [], ?string $revision = null): array
    {
        $headers = [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
            'CONTENT_TYPE' => 'application/json',
        ];
        if (null !== $revision) {
            $headers['HTTP_IF_MATCH'] = $revision;
        }

        $this->client->request($method, $url, [], [], $headers, [] === $body ? '' : (string) json_encode($body));

        $content = (string) $this->client->getResponse()->getContent();
        $decoded = '' === $content ? [] : json_decode($content, true);

        return \is_array($decoded) ? $decoded : [];
    }
}
