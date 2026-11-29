<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Newsletter\Entity\Audience;
use Pushword\Newsletter\Entity\Contact;
use Pushword\Newsletter\Enum\ContactStatus;
use Pushword\Newsletter\Enum\ContactTransition;
use Pushword\Newsletter\Repository\ContactEventRepository;
use Pushword\Newsletter\Repository\ContactRepository;
use Pushword\Newsletter\Tests\AbstractNewsletterTestCase;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mailer\Transport\Transports;
use Symfony\Component\Mime\Email;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

#[Group('integration')]
final class SubscribeFlowTest extends AbstractNewsletterTestCase
{
    use MailerAssertionsTrait;

    public function testSubscribingCreatesAPendingContactAndMailsTheConfirmation(): void
    {
        $audience = $this->createAudience();

        $this->post($audience->slug, ['email' => 'new@example.tld', 'name' => 'Robin']);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $contact = $this->find('new@example.tld');
        self::assertSame(ContactStatus::Pending, $contact->status);
        self::assertSame('Robin', $contact->name);
        self::assertSame('localhost', $contact->optinHost);

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        $text = (string) $email->getTextBody();
        self::assertStringContainsString('/newsletter/confirm/'.$contact->token, $text);
        self::assertStringContainsString($this->translate('newsletter.confirm.body', 'en'), $text, 'the text part reads like a mail, not a bare link');
        self::assertStringContainsString($this->translate('newsletter.confirm.ignore', 'en'), $text);
    }

    /**
     * A transport refusing the mailbox — a typo in the address, mostly — must
     * answer the visitor rather than crash: no 500, and no pending contact a
     * confirmation never reached.
     */
    public function testARefusedRecipientGetsAnAnswerAndLeavesNothingBehind(): void
    {
        $audience = $this->createAudience();
        $transport = self::createStub(TransportInterface::class);
        $transport->method('send')->willThrowException(new TransportException('550 5.1.1 Recipient address rejected'));
        self::getContainer()->set(TransportInterface::class, new Transports(['default' => $transport]));

        $this->post($audience->slug, ['email' => 'typo@rejected.tld']);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString(
            $this->translate('newsletter.subscribe.sendFailed'),
            (string) $this->client->getResponse()->getContent(),
        );
        self::assertNull($this->repository()->findOneByEmail($audience, 'typo@rejected.tld'));
    }

    public function testAConfirmationTransportAtCapacityAsksTheVisitorToRetry(): void
    {
        $audience = $this->createAudience();
        $limiter = new RateLimiterFactory(['id' => 'smtp', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute'], new InMemoryStorage());
        $limiter->create()->consume();
        $transport = new NullTransport()->setRateLimiterFactory($limiter);
        self::getContainer()->set(TransportInterface::class, new Transports(['default' => $transport]));

        $this->post($audience->slug, ['email' => 'retry@example.tld']);

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        self::assertGreaterThan(0, (int) $this->client->getResponse()->headers->get('Retry-After'));
        self::assertNull($this->repository()->findOneByEmail($audience, 'retry@example.tld'));
    }

    /** The alert answers in the locale the form sent, not the live host's. */
    public function testTheAlertAndTheMailSpeakTheLocaleTheFormSent(): void
    {
        $audience = $this->createAudience();

        $this->post($audience->slug, ['email' => 'francois@example.tld', 'locale' => 'fr']);

        self::assertStringContainsString(
            $this->translate('newsletter.subscribe.pending', 'fr'),
            (string) $this->client->getResponse()->getContent(),
        );
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertStringContainsString($this->translate('newsletter.confirm.body', 'fr'), (string) $email->getTextBody());
    }

    public function testConfirmingSubscribes(): void
    {
        $audience = $this->createAudience();
        $this->post($audience->slug, ['email' => 'confirm@example.tld']);
        $contact = $this->find('confirm@example.tld');

        $this->client->request(Request::METHOD_GET, '/newsletter/confirm/'.$contact->token);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $confirmed = $this->find('confirm@example.tld');
        self::assertSame(ContactStatus::Subscribed, $confirmed->status);
        self::assertNotNull($confirmed->confirmedAt);
    }

    public function testAnAudienceWithoutDoubleOptInSubscribesImmediately(): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);

        $this->post($audience->slug, ['email' => 'direct@example.tld']);

        self::assertSame(ContactStatus::Subscribed, $this->find('direct@example.tld')->status);
        self::assertEmailCount(0);
    }

    /**
     * A pending contact asking again gets the link again — but not immediately.
     * The address ceiling stands between one confirmation and the next, and the
     * answer is the one a first submission gets: the mail to click is already
     * in that inbox, so there is nothing else to say.
     */
    public function testResubmittingWhilePendingIsHeldByTheAddressCeiling(): void
    {
        $audience = $this->createAudience();
        $this->post($audience->slug, ['email' => 'again@example.tld']);
        self::assertEmailCount(1);

        $this->post($audience->slug, ['email' => 'again@example.tld']);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertEmailCount(0, null, 'the confirmation already sent is the one to click');
        self::assertStringContainsString(
            $this->translate('newsletter.subscribe.pending'),
            (string) $this->client->getResponse()->getContent(),
        );
        self::assertCount(1, $this->entityManager->getRepository(Contact::class)->findBy(['email' => 'again@example.tld']));
    }

    /** Once the window is over, somebody the mail never reached can ask for it again. */
    public function testTheConfirmationGoesOutAgainOnceTheWindowIsOver(): void
    {
        $audience = $this->createAudience();
        $this->post($audience->slug, ['email' => 'lost@example.tld']);

        $this->expireAddressWindow('lost@example.tld', $audience);
        $this->post($audience->slug, ['email' => 'lost@example.tld']);

        self::assertEmailCount(1);
        self::assertSame(ContactStatus::Pending, $this->find('lost@example.tld')->status);
    }

    /**
     * The per-IP ceiling cannot see a list-bombing spread over a botnet — every
     * request comes from somewhere new. The day ceiling belongs to the mailbox
     * being aimed at, so waiting each window out buys nothing.
     */
    public function testAnAddressIsCappedForTheDayHoweverLongTheWaitBetweenTries(): void
    {
        $audience = $this->createAudience();

        // Five confirmations go out, each one after a quiet window.
        for ($try = 1; $try <= 5; ++$try) {
            $this->expireAddressWindow('bombed@example.tld', $audience);
            $this->post($audience->slug, ['email' => 'bombed@example.tld']);
            self::assertEmailCount(1, null, 'confirmation '.$try.' of the day');
        }

        $this->expireAddressWindow('bombed@example.tld', $audience);
        $this->post($audience->slug, ['email' => 'bombed@example.tld']);

        self::assertEmailCount(0, null, 'the day holds even with every window waited out');
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    /** The ceiling is the address's, on this list — a sibling list is untouched by it. */
    public function testTheAddressCeilingIsScopedToOneAudience(): void
    {
        $letter = $this->createAudience();
        $promos = $this->createAudience();
        $this->post($letter->slug, ['email' => 'both@example.tld']);

        $this->post($promos->slug, ['email' => 'both@example.tld']);

        self::assertEmailCount(1);
        self::assertSame(ContactStatus::Pending, $this->findIn($promos, 'both@example.tld')->status);
    }

    /** Age the address window out, the way ten quiet minutes would. */
    private function expireAddressWindow(string $email, Audience $audience): void
    {
        self::getContainer()->get('cache.app')->deleteItem(
            'pushword_newsletter_confirm_'.md5($email.'|'.$audience->slug)
        );
    }

    /** An address already on the list must not receive a fresh confirmation ask. */
    public function testResubmittingWhenAlreadySubscribedSendsNothing(): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);
        $this->post($audience->slug, ['email' => 'known@example.tld']);

        $this->post($audience->slug, ['email' => 'known@example.tld', 'name' => 'Updated']);

        self::assertEmailCount(0);
        self::assertSame('Updated', $this->find('known@example.tld')->name);
    }

    public function testOnlyDeclaredInterestsAreAttached(): void
    {
        $audience = $this->createAudience(interests: ['Hiking', 'Camping']);

        $this->post($audience->slug, [
            'email' => 'tagged@example.tld',
            'interests' => ['Hiking', 'NotDeclared'],
        ]);

        self::assertSame(['Hiking'], $this->find('tagged@example.tld')->getTagList());
    }

    public function testOneSubmissionCanOpenSeveralSubscriptions(): void
    {
        $letter = $this->createAudience(requireDoubleOptIn: false);
        $promos = $this->createAudience(requireDoubleOptIn: false);
        $untouched = $this->createAudience(requireDoubleOptIn: false);

        $this->client->request(Request::METHOD_POST, '/newsletter/subscribe', [
            'audiences' => [$letter->slug, $promos->slug],
            'email' => 'several@example.tld',
            '_token' => $this->csrfToken($letter->slug),
        ]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame(ContactStatus::Subscribed, $this->findIn($letter, 'several@example.tld')->status);
        self::assertSame(ContactStatus::Subscribed, $this->findIn($promos, 'several@example.tld')->status);
        self::assertNull($this->repository()->findOneByEmail($untouched, 'several@example.tld'), 'an unticked list stays unticked');
    }

    /** Each list confirms for itself — and one link left to click is what the page must say. */
    public function testEachListNeedingAConfirmationAsksForItsOwn(): void
    {
        $direct = $this->createAudience(requireDoubleOptIn: false);
        $confirmed = $this->createAudience();

        $this->client->request(Request::METHOD_POST, '/newsletter/subscribe', [
            'audiences' => [$direct->slug, $confirmed->slug],
            'email' => 'mixed@example.tld',
            '_token' => $this->csrfToken($direct->slug),
        ]);

        self::assertEmailCount(1);
        self::assertStringContainsString(
            $this->translate('newsletter.subscribe.pending'),
            (string) $this->client->getResponse()->getContent(),
        );
        self::assertSame(ContactStatus::Subscribed, $this->findIn($direct, 'mixed@example.tld')->status);
        self::assertSame(ContactStatus::Pending, $this->findIn($confirmed, 'mixed@example.tld')->status);
    }

    /** Half a subscription is not what anyone ticked. */
    public function testAnUnknownSlugInTheListFailsTheWholeSubmission(): void
    {
        $known = $this->createAudience(requireDoubleOptIn: false);

        $this->client->request(Request::METHOD_POST, '/newsletter/subscribe', [
            'audiences' => [$known->slug, 'does-not-exist'],
            'email' => 'partial@example.tld',
            '_token' => $this->csrfToken($known->slug),
        ]);

        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        self::assertNull($this->repository()->findOneByEmail($known, 'partial@example.tld'));
    }

    public function testUntickingEverythingAsksAgainRatherThanSubscribing(): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);

        $this->client->request(Request::METHOD_POST, '/newsletter/subscribe', [
            'email' => 'nothing@example.tld',
            '_token' => $this->csrfToken($audience->slug),
        ]);

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString(
            $this->translate('newsletter.subscribe.noAudience'),
            (string) $this->client->getResponse()->getContent(),
        );
    }

    /**
     * The alert is the whole response body, so its `context` is the only thing
     * telling a reader success from failure. Both branches are spelled out as
     * complete class strings in the template — a class built by concatenation
     * would never be emitted by Tailwind — so both are asserted here.
     */
    public function testTheAlertLooksDifferentWhenItSucceededAndWhenItFailed(): void
    {
        $audience = $this->createAudience();

        $this->post($audience->slug, ['email' => 'reader@example.tld']);
        $success = (string) $this->client->getResponse()->getContent();

        $this->post($audience->slug, ['email' => 'not-an-email']);
        $error = (string) $this->client->getResponse()->getContent();

        self::assertStringContainsString('bg-green-100', $success);
        self::assertStringNotContainsString('bg-red-100', $success);
        self::assertStringContainsString('bg-red-100', $error);
        self::assertStringNotContainsString('bg-green-100', $error);
    }

    public function testAFilledHoneypotLooksLikeSuccessAndWritesNothing(): void
    {
        $audience = $this->createAudience();

        $this->post($audience->slug, ['email' => 'bot@example.tld', 'website' => 'http://spam.example']);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertNull($this->repository()->findOneByEmail($audience, 'bot@example.tld'));
        self::assertEmailCount(0);
    }

    public function testAnInvalidEmailIsRejected(): void
    {
        $audience = $this->createAudience();

        $this->post($audience->slug, ['email' => 'not-an-email']);

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
        self::assertEmailCount(0);
    }

    public function testAnUnknownAudienceIsNotFound(): void
    {
        $audience = $this->createAudience();

        $this->post('does-not-exist', ['email' => 'nobody@example.tld'], tokenFrom: $audience->slug);

        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
    }

    /**
     * The test config declares this origin for conversation forms only: a site
     * that already said where its forms are posted from does not say it twice.
     */
    public function testAnOriginTrustedForConversationsMayPostTheSubscription(): void
    {
        $this->client->request(Request::METHOD_OPTIONS, '/newsletter/subscribe', server: ['HTTP_ORIGIN' => 'https://static.localhost.dev']);

        $response = $this->client->getResponse();
        self::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        self::assertSame('https://static.localhost.dev', $response->headers->get('Access-Control-Allow-Origin'));
        self::assertSame('true', $response->headers->get('Access-Control-Allow-Credentials'));
    }

    /** Origins match exactly: one merely starting like a trusted origin gets no CORS header. */
    public function testAnUnknownOriginGetsNoCorsHeader(): void
    {
        $this->client->request(Request::METHOD_OPTIONS, '/newsletter/subscribe', server: ['HTTP_ORIGIN' => 'https://static.localhost.dev.evil.tld']);

        $response = $this->client->getResponse();
        self::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        self::assertNull($response->headers->get('Access-Control-Allow-Origin'));
    }

    public function testTheRateLimitStopsBulkSubmissions(): void
    {
        $audience = $this->createAudience();

        for ($i = 0; $i < 10; ++$i) {
            $this->post($audience->slug, ['email' => 'flood'.$i.'@example.tld']);
            self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        }

        $this->post($audience->slug, ['email' => 'flood10@example.tld']);

        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $this->client->getResponse()->getStatusCode());
        self::assertGreaterThan(0, (int) $this->client->getResponse()->headers->get('Retry-After'));
        self::assertNull($this->repository()->findOneByEmail($audience, 'flood10@example.tld'));
    }

    public function testAnInFlightConfirmationDoesNotTriggerASendFromAnotherNetwork(): void
    {
        $audience = $this->createAudience();
        $email = 'in-flight@example.tld';
        $key = 'pushword_newsletter_confirm_'.md5($email.'|'.$audience->slug);
        $lock = self::getContainer()->get(LockFactory::class)->createLock($key);
        self::assertTrue($lock->acquire());

        try {
            $this->post($audience->slug, ['email' => $email]);

            self::assertResponseIsSuccessful();
            self::assertEmailCount(0);
            self::assertNull($this->repository()->findOneByEmail($audience, $email));
        } finally {
            $lock->release();
        }

        $this->post($audience->slug, ['email' => $email]);
        self::assertEmailCount(1);
    }

    public function testTheRateLimitCountsAnIpv6NetworkAsOneClient(): void
    {
        $audience = $this->createAudience();

        for ($i = 0; $i <= 10; ++$i) {
            $this->client->setServerParameter('REMOTE_ADDR', '2001:db8:7:4::'.dechex($i + 1));
            $this->post($audience->slug, ['email' => 'network-flood'.$i.'@example.tld']);
        }

        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $this->client->getResponse()->getStatusCode());
        self::assertNull($this->repository()->findOneByEmail($audience, 'network-flood10@example.tld'));
    }

    /** Clicking the link in the mail is the whole opt-out: nothing left to confirm. */
    public function testAClickUnsubscribesOnTheSpot(): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);
        $token = $this->createContact($audience, 'leaving@example.tld')->token;

        $this->click('/newsletter/unsubscribe/'.$token);

        self::assertStringContainsString(
            $this->translate('newsletter.unsubscribed.title'),
            (string) $this->client->getResponse()->getContent(),
        );

        $left = $this->find('leaving@example.tld');
        self::assertSame(ContactStatus::Unsubscribed, $left->status);
        self::assertNotNull($left->unsubscribedAt);

        // The ledger has to say a person did this through their own token link,
        // and not an editor or an API client — it is the whole difference
        // between an opt-out and a removal.
        $ledger = self::getContainer()->get(ContactEventRepository::class)->findFor($left);
        self::assertCount(1, $ledger, 'the fixture subscribes on the entity, so the click is the only act recorded');
        self::assertSame(ContactTransition::Unsubscribe, $ledger[0]->transition);
        self::assertSame('link', $ledger[0]->source);
    }

    /**
     * A fetch reports no gesture, and opts nobody out — whether it asks plainly
     * or sets the headers a navigation carries.
     *
     * @param array<string, string> $headers
     */
    #[DataProvider('gesturelessFetchProvider')]
    public function testAFetchWithoutAGestureOnlyGetsThePage(array $headers): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);
        $token = $this->createContact($audience, 'scanned@example.tld')->token;

        $this->client->request(Request::METHOD_GET, '/newsletter/unsubscribe/'.$token, server: $headers);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('<form method="post"', (string) $this->client->getResponse()->getContent());
        self::assertSame(ContactStatus::Subscribed, $this->find('scanned@example.tld')->status);

        $this->client->request(Request::METHOD_POST, '/newsletter/unsubscribe/'.$token);

        self::assertSame(ContactStatus::Unsubscribed, $this->find('scanned@example.tld')->status);
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function gesturelessFetchProvider(): iterable
    {
        yield 'a plain fetch' => [[]];

        // Not a real browser — Chromium sends all four of these, `Sec-Fetch-User`
        // included, even for a scripted navigation. This pins which header the
        // guard reads, so nobody widens it to "any Sec-Fetch header will do".
        yield 'a fetch dressed as a navigation' => [[
            'HTTP_SEC_FETCH_SITE' => 'none',
            'HTTP_SEC_FETCH_MODE' => 'navigate',
            'HTTP_SEC_FETCH_DEST' => 'document',
        ]];
    }

    /**
     * Leaving costs one click, so coming back costs one too: the token reached
     * them by mail, which is the proof a confirmation would ask for again.
     */
    public function testTheUndoPutsThemBackWithNoConfirmationMail(): void
    {
        $audience = $this->createAudience();
        $token = $this->createContact($audience, 'oops@example.tld')->token;

        $this->click('/newsletter/unsubscribe/'.$token);
        self::assertStringContainsString(
            $this->translate('newsletter.unsubscribed.undo'),
            (string) $this->client->getResponse()->getContent(),
        );

        $this->client->request(Request::METHOD_POST, '/newsletter/unsubscribe/'.$token.'/undo');

        self::assertStringContainsString(
            $this->translate('newsletter.resubscribed.title'),
            (string) $this->client->getResponse()->getContent(),
        );

        $back = $this->find('oops@example.tld');
        self::assertSame(ContactStatus::Subscribed, $back->status);
        self::assertNull($back->unsubscribedAt);
        self::assertEmailCount(0);
    }

    /**
     * A token exists from the moment somebody subscribes, so a contact still
     * waiting on their double opt-in holds one. It must not be a way around the
     * confirmation they were sent: undoing an opt-out they never made would
     * promote them without anyone answering that mail.
     */
    public function testTheUndoCannotConfirmAContactStillPending(): void
    {
        $audience = $this->createAudience();
        $contact = $this->createContact($audience, 'waiting@example.tld', subscribed: false);

        $this->client->request(Request::METHOD_POST, '/newsletter/unsubscribe/'.$contact->token.'/undo');

        self::assertSame(ContactStatus::Pending, $this->find('waiting@example.tld')->status);
    }

    /** Once gone, there is nothing left to confirm — and the other lists stay one click away. */
    public function testAFetchOfAnAlreadyLeftAddressStillGetsTheOtherLists(): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);
        $sibling = $this->createAudience(requireDoubleOptIn: false);
        $token = $this->createContact($audience, 'back@example.tld')->token;
        $this->createContact($sibling, 'back@example.tld');

        $this->click('/newsletter/unsubscribe/'.$token);
        $this->client->request(Request::METHOD_GET, '/newsletter/unsubscribe/'.$token);

        self::assertStringContainsString('value="'.$sibling->slug.'"', (string) $this->client->getResponse()->getContent());
    }

    /**
     * Leaving one list must not leave the others — the one-click POST comes from
     * the mailbox provider and speaks for one audience only. The others are
     * offered on the page, and only those sharing the audience's host.
     */
    public function testUnsubscribingOffersTheOtherListsOfTheSameHostWithoutTouchingThem(): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);
        $sameHost = $this->createAudience(requireDoubleOptIn: false);
        $otherHost = $this->createAudience(requireDoubleOptIn: false, mainHost: 'elsewhere.dev');
        $notConfirmed = $this->createAudience();

        $token = $this->createContact($audience, 'multi@example.tld')->token;
        $this->createContact($sameHost, 'multi@example.tld');
        $this->createContact($otherHost, 'multi@example.tld');
        $this->createContact($notConfirmed, 'multi@example.tld', subscribed: false);

        $this->client->request(Request::METHOD_POST, '/newsletter/unsubscribe/'.$token);

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('value="'.$sameHost->slug.'"', $html);
        self::assertStringNotContainsString($otherHost->slug, $html, 'another host is another brand');
        self::assertStringNotContainsString($notConfirmed->slug, $html, 'a pending contact is on no list yet');
        self::assertSame(ContactStatus::Subscribed, $this->findIn($sameHost, 'multi@example.tld')->status);
    }

    public function testLeavingTheOtherListsActsOnlyOnWhatWasTicked(): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);
        $ticked = $this->createAudience(requireDoubleOptIn: false);
        $untouched = $this->createAudience(requireDoubleOptIn: false);

        $token = $this->createContact($audience, 'picky@example.tld')->token;
        $this->createContact($ticked, 'picky@example.tld');
        $this->createContact($untouched, 'picky@example.tld');

        $this->client->request(
            Request::METHOD_POST,
            '/newsletter/unsubscribe/'.$token.'/others',
            ['audiences' => [$ticked->slug]],
        );

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame(ContactStatus::Unsubscribed, $this->findIn($ticked, 'picky@example.tld')->status);
        self::assertSame(ContactStatus::Subscribed, $this->findIn($untouched, 'picky@example.tld')->status);
    }

    public function testLeavingEverythingStopsEveryListOfTheHost(): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);
        $first = $this->createAudience(requireDoubleOptIn: false);
        $second = $this->createAudience(requireDoubleOptIn: false);
        $elsewhere = $this->createAudience(requireDoubleOptIn: false, mainHost: 'elsewhere.dev');

        $token = $this->createContact($audience, 'gone@example.tld')->token;
        $this->createContact($first, 'gone@example.tld');
        $this->createContact($second, 'gone@example.tld');
        $this->createContact($elsewhere, 'gone@example.tld');

        $this->client->request(Request::METHOD_POST, '/newsletter/unsubscribe/'.$token.'/others', ['all' => '1']);

        self::assertSame(ContactStatus::Unsubscribed, $this->findIn($first, 'gone@example.tld')->status);
        self::assertSame(ContactStatus::Unsubscribed, $this->findIn($second, 'gone@example.tld')->status);
        self::assertSame(ContactStatus::Subscribed, $this->findIn($elsewhere, 'gone@example.tld')->status);
    }

    /**
     * The submitted slugs pick from what the token may touch, they never widen
     * it: a list of another host stays out of reach even when asked for by name.
     */
    public function testAForeignSlugIsIgnoredEvenWhenSubmitted(): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);
        $elsewhere = $this->createAudience(requireDoubleOptIn: false, mainHost: 'elsewhere.dev');

        $token = $this->createContact($audience, 'reaching@example.tld')->token;
        $this->createContact($elsewhere, 'reaching@example.tld');

        $this->client->request(
            Request::METHOD_POST,
            '/newsletter/unsubscribe/'.$token.'/others',
            ['audiences' => [$elsewhere->slug]],
        );

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame(ContactStatus::Subscribed, $this->findIn($elsewhere, 'reaching@example.tld')->status);
    }

    /** The same list ticked twice is one subscription, hence one confirmation to click. */
    public function testTheSameListSubmittedTwiceSubscribesOnce(): void
    {
        $audience = $this->createAudience();

        $this->client->request(Request::METHOD_POST, '/newsletter/subscribe', [
            'audiences' => [$audience->slug, $audience->slug],
            'email' => 'twice@example.tld',
            '_token' => $this->csrfToken($audience->slug),
        ]);

        self::assertEmailCount(1);
        self::assertCount(1, $this->entityManager->getRepository(Contact::class)->findBy(['email' => 'twice@example.tld']));
    }

    /**
     * The host serving these pages is the audience's, the only one its links are
     * built from — a French list reached from an English site would otherwise
     * answer in French to everyone.
     */
    public function testThesePagesSpeakTheContactsLocaleAndNotTheHosts(): void
    {
        $audience = $this->createAudience();
        $contact = $this->createContact($audience, 'francois@example.tld', subscribed: false, locale: 'fr');

        $this->client->request(Request::METHOD_GET, '/newsletter/confirm/'.$contact->token);

        self::assertStringContainsString(
            $this->translate('newsletter.confirmed.title', 'fr'),
            (string) $this->client->getResponse()->getContent(),
        );

        $this->click('/newsletter/unsubscribe/'.$contact->token);

        self::assertStringContainsString(
            $this->translate('newsletter.unsubscribed.title', 'fr'),
            (string) $this->client->getResponse()->getContent(),
        );
    }

    public function testAnUnknownTokenIsNotFound(): void
    {
        $token = str_repeat('a', 64);

        $this->client->request(Request::METHOD_GET, '/newsletter/confirm/'.$token);
        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());

        $this->client->request(Request::METHOD_GET, '/newsletter/unsubscribe/'.$token);
        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());

        $this->client->request(Request::METHOD_POST, '/newsletter/unsubscribe/'.$token.'/others');
        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());

        $this->client->request(Request::METHOD_POST, '/newsletter/unsubscribe/'.$token.'/undo');
        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
    }

    /** A navigation a browser attributes to a real gesture, which is what a click is. */
    private function click(string $uri): void
    {
        $this->client->request(Request::METHOD_GET, $uri, server: ['HTTP_SEC_FETCH_USER' => '?1']);
    }

    /** @param array<string, mixed> $parameters */
    private function post(string $audienceSlug, array $parameters, ?string $tokenFrom = null): void
    {
        // A rejected slug still has to carry a token, so the list under test and
        // the list that opens the session are named apart.
        $token = $this->csrfToken($tokenFrom ?? $audienceSlug);

        $this->client->request(Request::METHOD_POST, '/newsletter/subscribe', ['audience' => $audienceSlug, '_token' => $token] + $parameters);
    }

    private function findIn(Audience $audience, string $email): Contact
    {
        $contact = $this->repository()->findOneByEmail($audience, $email);
        self::assertInstanceOf(Contact::class, $contact);

        return $contact;
    }

    private function find(string $email): Contact
    {
        $contact = $this->entityManager->getRepository(Contact::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(Contact::class, $contact);

        return $contact;
    }

    private function repository(): ContactRepository
    {
        return self::getContainer()->get(ContactRepository::class);
    }

    private function translate(string $key, ?string $locale = null): string
    {
        return self::getContainer()->get('translator')->trans($key, [], null, $locale);
    }
}
