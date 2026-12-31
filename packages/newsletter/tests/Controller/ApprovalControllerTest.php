<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Site\SiteConfig;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Newsletter\Entity\Campaign;
use Pushword\Newsletter\Entity\CampaignRecipient;
use Pushword\Newsletter\Service\ApprovalToken;
use Pushword\Newsletter\Tests\AbstractNewsletterTestCase;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;

#[Group('integration')]
final class ApprovalControllerTest extends AbstractNewsletterTestCase
{
    /** Mail scanners open every link they see, some of them in a real browser. */
    public function testOpeningTheLinkSendsNothing(): void
    {
        $campaign = $this->campaign();

        $this->client->request(Request::METHOD_GET, $this->url($campaign), server: ['HTTP_SEC_FETCH_USER' => '?1']);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'It will go to one subscriber.');
        self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertTrue($this->reloaded($campaign)->isDraft());
    }

    public function testThePageSpeaksTheLanguageOfTheSiteNotOfTheBrowser(): void
    {
        $campaign = $this->campaign();
        new ReflectionProperty(SiteConfig::class, 'locale')
            ->setValue(self::getContainer()->get(SiteRegistry::class)->get('localhost.dev'), 'fr');

        $this->client->request(Request::METHOD_GET, $this->url($campaign), server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);

        self::assertSelectorExists('html[lang="fr"]');
        self::assertSelectorTextContains('button[name="delete"]', 'Supprimer');
    }

    public function testTheButtonSendsItOnce(): void
    {
        $campaign = $this->campaign();
        $url = $this->url($campaign);

        $this->client->request(Request::METHOD_GET, $url);
        $this->client->submitForm('Send now');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', '“News” is being sent to one subscriber.');
        self::assertTrue($this->reloaded($campaign)->isSending());

        foreach ([Request::METHOD_GET, Request::METHOD_POST] as $method) {
            $this->client->request($method, $url);

            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', 'Already approved');
        }

        self::assertCount(1, $this->entityManager->getRepository(CampaignRecipient::class)->findBy(['campaign' => $campaign->id]));
    }

    /** Both clicks read the draft before either has sent it. */
    public function testTwoClicksAtOnceSendItOnce(): void
    {
        $campaign = $this->campaign();
        $url = $this->url($campaign);
        $this->entityManager->getConnection()->executeStatement(
            "UPDATE newsletter_campaign SET version = version + 1, status = 'sending' WHERE id = :id",
            ['id' => $campaign->id],
        );
        self::assertTrue($campaign->isDraft(), 'this request read it first');

        $this->client->request(Request::METHOD_POST, $url);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Already approved');
        self::assertCount(0, self::getContainer()->get(EntityManagerInterface::class)->getRepository(CampaignRecipient::class)->findBy(['campaign' => $campaign->id]));
    }

    public function testTheDraftCanBeDeletedInstead(): void
    {
        $campaign = $this->campaign();
        $url = $this->url($campaign);

        $this->client->request(Request::METHOD_GET, $url);
        $this->client->submitForm('Delete this draft');

        self::assertSelectorTextContains('main', '“News” will not be sent.');
        $this->entityManager->clear();
        self::assertNull($this->entityManager->find(Campaign::class, $campaign->id));

        $this->client->request(Request::METHOD_GET, $url);
        self::assertResponseStatusCodeSame(404);
    }

    /** The link approves what the preview showed, and nothing else. */
    public function testAnEditAfterThePreviewDisablesTheLink(): void
    {
        $campaign = $this->campaign();
        $url = $this->url($campaign);
        $campaign->bodyMarkdown = 'Something nobody previewed.';
        $this->entityManager->flush();

        foreach ([Request::METHOD_GET, Request::METHOD_POST] as $method) {
            $this->client->request($method, $url);
            self::assertResponseStatusCodeSame(409);
            self::assertSelectorTextContains('h1', 'This draft has changed');
        }

        self::assertTrue($this->reloaded($campaign)->isDraft());
    }

    public function testAForgedLinkFindsNothing(): void
    {
        $campaign = $this->campaign();
        $url = $this->url($campaign);
        $forged = substr($url, 0, -1).(str_ends_with($url, '0') ? '1' : '0');

        $this->client->request(Request::METHOD_POST, $forged);

        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextContains('h1', 'This link no longer works');
        self::assertTrue($this->reloaded($campaign)->isDraft());
    }

    public function testANewsletterThatCannotBeSentSaysWhy(): void
    {
        $campaign = $this->campaign(body: '');

        $this->client->request(Request::METHOD_POST, $this->url($campaign));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'Write the message.');
        self::assertTrue($this->reloaded($campaign)->isDraft());
    }

    private function campaign(string $body = 'Hello'): Campaign
    {
        $audience = $this->createAudience();
        $this->createContact($audience, 'reader@example.tld');
        $campaign = $this->createCampaign($audience, subject: 'News');
        $campaign->bodyMarkdown = $body;
        $this->entityManager->flush();

        return $campaign;
    }

    private function url(Campaign $campaign): string
    {
        return '/newsletter/approve/'.self::getContainer()->get(ApprovalToken::class)->issue($campaign);
    }

    private function reloaded(Campaign $campaign): Campaign
    {
        $this->entityManager->clear();

        return $this->entityManager->find(Campaign::class, $campaign->id) ?? self::fail('The campaign is gone.');
    }
}
