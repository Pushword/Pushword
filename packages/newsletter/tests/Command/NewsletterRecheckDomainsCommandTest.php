<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Command;

use PHPUnit\Framework\Attributes\Group;
use Pushword\Newsletter\Entity\CampaignRecipient;
use Pushword\Newsletter\Entity\Contact;
use Pushword\Newsletter\Entity\ContactEvent;
use Pushword\Newsletter\Entity\DeliveryMessage;
use Pushword\Newsletter\Enum\ContactStatus;
use Pushword\Newsletter\Enum\ContactTransition;
use Pushword\Newsletter\Enum\RecipientState;
use Pushword\Newsletter\Service\BounceSignature;
use Pushword\Newsletter\Service\CampaignSender;
use Pushword\Newsletter\Service\MailDomainResolver;
use Pushword\Newsletter\Tests\AbstractNewsletterTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mailer\Transport\Transports;

#[Group('integration')]
final class NewsletterRecheckDomainsCommandTest extends AbstractNewsletterTestCase
{
    public function testARefusalIsTemporaryUntilBothResolversConfirmItLater(): void
    {
        $transport = self::createStub(TransportInterface::class);
        $transport->method('send')->willThrowException(new UnexpectedResponseException(
            'Expected response code "250/251/252" but got code "450", with message "450 4.1.2 <reader@missing.test>: Recipient address rejected: Domain not found".',
            450,
        ));
        self::getContainer()->set(TransportInterface::class, new Transports(['default' => $transport]));
        $audience = $this->createAudience();
        $contact = $this->createContact($audience, 'reader@missing.test');
        $campaign = $this->createCampaign($audience);
        $sender = self::getContainer()->get(CampaignSender::class);
        $sender->arm($campaign);
        self::assertSame(0, $sender->drain($campaign, 1));
        self::assertSame(1, $campaign->failedCount);
        self::assertTrue($contact->isMailable());

        $http = new MockHttpClient(static fn (): JsonMockResponse => new JsonMockResponse([
            'Status' => 3, 'TC' => false, 'Question' => [['name' => 'missing.test.', 'type' => 15]],
            'Authority' => [['type' => 6]],
        ]));
        self::getContainer()->set(MailDomainResolver::class, new MailDomainResolver($http));
        self::assertSame(0, $this->runCheck()['marked']);
        self::assertSame(0, $http->getRequestsCount());

        $this->entityManager->getConnection()->executeStatement(
            'UPDATE newsletter_delivery_message SET attempted_at = ? WHERE campaign_id = ?',
            [date('Y-m-d H:i:s', time() - 86460), $campaign->id],
        );
        $preview = $this->runCheck(true);
        self::assertSame(1, $preview['marked']);
        self::assertTrue($preview['dryRun']);
        $this->entityManager->refresh($contact);
        self::assertTrue($contact->isMailable());
        self::assertSame([], $this->entityManager->getRepository(ContactEvent::class)->findFor($contact));

        $result = $this->runCheck();
        self::assertSame(1, $result['marked']);
        self::assertSame(1, $result['nonexistent']);
        $this->entityManager->refresh($contact);
        self::assertSame(ContactStatus::Bounced, $contact->status);
        self::assertNotNull($contact->bouncedAt);
        self::assertSame(0, $sender->arm($this->createCampaign($audience)));
        self::assertSame(0, $this->runCheck()['marked']);
        self::assertSame(4, $http->getRequestsCount());

        $events = $this->entityManager->getRepository(ContactEvent::class)->findFor($contact);
        self::assertCount(1, $events);
        self::assertSame(ContactTransition::Bounce, $events[0]->transition);
        self::assertSame('smtp-domain', $events[0]->source);
        self::assertSame($campaign, $events[0]->message?->campaign);
        $recipient = $this->entityManager->getRepository(CampaignRecipient::class)->findOneBy(['campaign' => $campaign]);
        self::assertSame(RecipientState::Failed, $recipient?->state);
        self::assertStringContainsString('Domain not found', (string) $recipient->error);
    }

    public function testTheSameDomainIsCheckedOnceAndOnlyInconclusiveResultsAreRetried(): void
    {
        $audience = $this->createAudience();
        $first = $this->refusal($this->createContact($audience, 'one@missing.test'));
        $second = $this->refusal($this->createContact($audience, 'two@missing.test'), '450 4.1.2 — Domain not found');
        $recovered = $this->refusal($this->createContact($audience, 'reader@back.test'));
        $third = $this->refusal($this->createContact($audience, 'three@missing.test'));
        $untouched = $this->createContact($audience, 'other@missing.test');

        $http = new MockHttpClient(static fn (string $method, string $url): JsonMockResponse => self::dnsResponse($url, true));
        self::getContainer()->set(MailDomainResolver::class, new MailDomainResolver($http));
        $result = $this->runCheck();
        self::assertSame(3, $result['uncertain']);
        self::assertSame(1, $result['routable']);
        self::assertSame(0, $result['marked']);
        self::assertSame(6, $http->getRequestsCount());
        $this->entityManager->refresh($recovered);
        self::assertNotNull($recovered->domainCheckedAt);
        self::assertNull($first->domainCheckedAt);
        self::assertTrue($first->contact->isMailable());

        $http->setResponseFactory(static fn (string $method, string $url): JsonMockResponse => self::dnsResponse($url, false));
        $result = $this->runCheck();
        self::assertSame(3, $result['noRoute']);
        self::assertSame(3, $result['marked']);
        self::assertSame(0, $result['routable']);
        self::assertSame(12, $http->getRequestsCount());
        self::assertFalse($first->contact->isMailable());
        self::assertFalse($second->contact->isMailable());
        self::assertFalse($third->contact->isMailable());
        self::assertTrue($recovered->contact->isMailable());
        self::assertTrue($untouched->isMailable());
    }

    public function testUnrelatedErrorsAndSupersededRefusalsNeverTriggerDns(): void
    {
        $audience = $this->createAudience();
        foreach ([
            '450 4.7.1 Domain not found',
            '450 4.1.2 Greylisted',
            '550 5.1.2 Domain not found',
            '450 4.1.2 Sender address rejected: Domain not found',
            '450 4.1.2 <other@missing.test>: Recipient address rejected: Domain not found',
        ] as $index => $error) {
            $this->refusal($this->createContact($audience, 'unrelated'.$index.'@missing.test'), $error);
        }

        $changed = $this->refusal($this->createContact($audience, 'old@missing.test'));
        $changed->contact->email = 'new@missing.test';
        $this->refusal($this->createContact($audience, 'gone@missing.test'))->contact->unsubscribe();
        $returned = $this->refusal($this->createContact($audience, 'back@missing.test'));
        $this->entityManager->persist(ContactEvent::resubscribed($returned->contact, 'admin', null, null));
        $delivered = $this->refusal($this->createContact($audience, 'delivered@missing.test'));
        $later = new DeliveryMessage($delivered->contact, false);
        $later->accept('accepted');
        $this->entityManager->persist($later);
        $this->entityManager->flush();

        $http = new MockHttpClient();
        self::getContainer()->set(MailDomainResolver::class, new MailDomainResolver($http));
        self::assertSame(0, $this->runCheck()['marked']);
        self::assertSame(0, $http->getRequestsCount());
        self::assertTrue($changed->contact->isMailable());
        self::assertTrue($returned->contact->isMailable());
        self::assertTrue($delivered->contact->isMailable());
    }

    public function testAnAddressCorrectedDuringTheLookupIsProtected(): void
    {
        $audience = $this->createAudience();
        $this->refusal($this->createContact($audience, 'unrelated@missing.test'), '450 4.1.2 Sender address rejected: Domain not found');
        $message = $this->refusal($this->createContact($audience, 'before@missing.test'));
        $next = $this->refusal($this->createContact($audience, 'after@missing.test'));
        $http = new MockHttpClient(function () use ($message): JsonMockResponse {
            $this->entityManager->getConnection()->update('newsletter_contact', ['email' => 'corrected@example.test'], ['id' => $message->contact->id]);

            return new JsonMockResponse([
                'Status' => 3, 'TC' => false, 'Question' => [['name' => 'missing.test.', 'type' => 15]], 'Authority' => [['type' => 6]],
            ]);
        });
        self::getContainer()->set(MailDomainResolver::class, new MailDomainResolver($http));
        self::assertSame(1, $this->runCheck()['marked']);
        self::assertSame(ContactStatus::Bounced, $next->contact->status);
        self::assertSame(2, $http->getRequestsCount());
        $this->entityManager->refresh($message->contact);
        self::assertTrue($message->contact->isMailable());
        self::assertSame('corrected@example.test', $message->contact->email);
    }

    public function testConcurrentRunsAreReportedAndTheTextPreviewIsExplicit(): void
    {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester(new Application(self::$kernel)->find('pw:newsletter:recheck-domains'));
        $lock = self::getContainer()->get(LockFactory::class)->createLock('pushword_newsletter_recheck_domains');
        self::assertTrue($lock->acquire());

        try {
            $tester->execute(['--format' => 'agent']);
            $tester->assertCommandIsSuccessful();
            self::assertStringContainsString('"result":"blocked"', $tester->getDisplay());
            $tester->execute(['--format' => 'text']);
            self::assertStringContainsString('Another domain check is running', $tester->getDisplay());
        } finally {
            $lock->release();
        }

        $tester->execute(['--dry-run' => true, '--format' => 'text']);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('0 contact(s) would be marked as bounced', $tester->getDisplay());
    }

    private static function dnsResponse(string $url, bool $disagree): JsonMockResponse
    {
        $back = str_contains($url, 'back.test');
        $reply = [
            'Status' => 0, 'TC' => false,
            'Question' => [['name' => $back ? 'back.test' : 'missing.test', 'type' => (int) substr(strrchr($url, '=') ?: '', 1)]],
            'Authority' => [['type' => 6]],
        ];
        if ($back || ($disagree && str_contains($url, 'cloudflare'))) {
            $reply['Answer'] = [['type' => 15, 'data' => '0 mail.test.']];
        }

        return new JsonMockResponse($reply);
    }

    private function refusal(Contact $contact, string $error = '450 4.1.2 Domain not found'): DeliveryMessage
    {
        $campaign = $this->createCampaign($contact->audience);
        $recipient = new CampaignRecipient($campaign, $contact)->markFailed($error);
        $message = new DeliveryMessage($contact, false, $campaign);
        self::assertNotNull($contact->email);
        $message->identify(self::getContainer()->get(BounceSignature::class)->messageId($contact->email, 'sender@example.test'));
        $message->fail(UnexpectedResponseException::class);
        $this->entityManager->persist($recipient);
        $this->entityManager->persist($message);
        $this->entityManager->flush();
        $this->entityManager->getConnection()->update('newsletter_delivery_message', ['attempted_at' => '2025-01-01 00:00:00'], ['id' => $message->id]);

        return $message;
    }

    /** @return array<mixed> */
    private function runCheck(bool $dryRun = false): array
    {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester(new Application(self::$kernel)->find('pw:newsletter:recheck-domains'));
        $tester->execute(['--format' => 'agent', '--dry-run' => $dryRun]);
        $tester->assertCommandIsSuccessful();

        $result = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        self::assertSame('pw:newsletter:recheck-domains', $result['tool']);
        self::assertSame('done', $result['result']);

        return $result;
    }
}
