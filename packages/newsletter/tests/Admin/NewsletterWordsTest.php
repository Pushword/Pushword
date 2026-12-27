<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Admin;

use App\Entity\User;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Newsletter\Entity\Campaign;
use Pushword\Newsletter\Entity\CampaignRecipient;
use Pushword\Newsletter\Enum\RecipientState;
use Pushword\Newsletter\Tests\AbstractNewsletterTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\Exception\TransportException;

/** What an action answers reads in the language of the editor, like the button that ran it. */
#[Group('integration')]
final class NewsletterWordsTest extends AbstractNewsletterTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $editor = new User();
        $editor->email = 'newsletter-words@example.tld';
        $editor->locale = 'fr';
        $editor->setRoles(['ROLE_EDITOR']);

        $this->entityManager->persist($editor);
        $this->entityManager->flush();
        $this->client->loginUser($editor);
    }

    protected function tearDown(): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->delete($connection->quoteIdentifier('user'), ['email' => 'newsletter-words@example.tld']);

        parent::tearDown();
    }

    public function testCountingASegmentAnswersInWords(): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);
        $this->createContact($audience, 'one@example.tld', tags: ['mail']);
        $this->createContact($audience, 'two@example.tld', tags: ['both']);
        $this->createPhoneContact($audience, '0612345678')->setTags(['both']);
        $campaigns = [];
        foreach (['none', 'mail', 'both'] as $tag) {
            $campaigns[$tag] = $this->createCampaign($audience, [['field' => 'tag', 'op' => 'has', 'value' => $tag]]);
        }

        $refused = $this->createCampaign($audience, [['field' => 'nope', 'op' => '=', 'value' => 'x']]);

        self::assertStringContainsString('Aucun contact inscrit ne correspond à ce segment.', $this->flashOf($this->segmentUrl($campaigns['none'])));
        self::assertStringContainsString('1 contact inscrit correspond à ce segment.', $this->flashOf($this->segmentUrl($campaigns['mail'])));
        self::assertStringContainsString('2 contacts inscrits correspondent à ce segment, joignables par email : 1.', $this->flashOf($this->segmentUrl($campaigns['both'])));
        self::assertStringContainsString('Condition 1 : le champ « nope » n’existe pas.', $this->flashOf($this->segmentUrl($refused)));
    }

    public function testPreviewingATriggerAnswersInWords(): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);
        $automation = $this->createAutomation($audience, []);
        $automation->activeFrom = new DateTimeImmutable('+1 year');

        $this->entityManager->flush();
        $url = '/admin/newsletter/automation/'.$automation->id.'/preview-trigger';

        self::assertStringContainsString('Aucun événement en attente.', $this->flashOf($url));

        $this->entityManager->getConnection()->update('newsletter_automation', ['source' => 'gone'], ['id' => $automation->id]);
        $this->entityManager->clear();
        self::assertStringContainsString('Aucun déclencheur ne s’appelle « gone ». Déclencheurs possibles : contact, page', $this->flashOf($url));
    }

    public function testPreviewingADripSaysWhoReceivesTheSequence(): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);
        $automation = $this->createAutomation($audience, []);
        $this->createContact($audience, 'one@example.tld');

        $url = '/admin/newsletter/automation/'.$automation->id.'/preview-trigger';

        self::assertStringContainsString('1 événement en attente. Chaque contact concerné reçoit la séquence.', $this->flashOf($url));
    }

    public function testSendingSaysHowManyAreQueued(): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);
        $this->createContact($audience, 'one@example.tld');
        $this->createContact($audience, 'two@example.tld');
        $campaign = $this->createCampaign($audience);

        $detail = $this->client->request(Request::METHOD_GET, '/admin/newsletter/campaign/'.$campaign->id);
        $this->client->submit($detail->filter('form[action$="/send"]')->form());

        self::assertStringContainsString('2 destinataires en file d’attente, un mail toutes les 30 s.', $this->client->followRedirect()->filter('#flash-messages')->text());
    }

    /** Flashes are printed raw, so what was typed in a rule must come back escaped. */
    public function testARefusedRuleIsQuotedAsText(): void
    {
        $campaign = $this->createCampaign($this->createAudience(), [['field' => '<em>x</em>', 'op' => '=', 'value' => 'y']]);

        self::assertStringContainsString('« <em>x</em> »', $this->flashOf($this->segmentUrl($campaign)));
    }

    public function testTheDeliveriesNameTheirStatesInTheListAndInItsFilter(): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);
        $campaign = $this->createCampaign($audience, subject: 'Delivered');
        $recipient = new CampaignRecipient($campaign, $this->createContact($audience, 'skipped@example.tld'));
        $recipient->markSkipped();

        $this->entityManager->persist($recipient);
        $this->entityManager->flush();

        $list = $this->client->request(Request::METHOD_GET, '/admin/newsletter/campaign-recipient?query=skipped@example.tld');
        self::assertResponseIsSuccessful();
        self::assertSame('Exclu', $list->filter('td[data-column="state"] .badge')->text());

        foreach (['campaign-recipient', 'automation-delivery'] as $screen) {
            $filters = $this->client->request(Request::METHOD_GET, '/admin/newsletter/'.$screen.'/render-filters');
            self::assertResponseIsSuccessful();
            $choices = $filters->filter('select[name="filters[state][value]"] option:not([value=""])');
            self::assertContains('Rejeté', $choices->extract(['_text']), $screen);
            self::assertContains(RecipientState::Bounced->value, $choices->extract(['value']), $screen);
        }

        $detail = $this->client->request(Request::METHOD_GET, '/admin/newsletter/campaign/'.$campaign->id);
        self::assertStringContainsString('Brouillon', $detail->filter('.content-body, main')->text());
    }

    public function testARefusedMergeSaysWhy(): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);
        $one = $this->createContact($audience, 'one@example.tld');
        $other = $this->createContact($audience, 'other@example.tld');

        $phoneOnly = $this->createPhoneContact($audience, '0612345678');

        // The number of another row is refused, with the form that joins the two.
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/newsletter/contact/'.$one->id.'/edit');
        $crawler = $this->client->submit($crawler->filter('form[name="Contact"]')->form(['Contact[phone]' => '0612345678']));
        $offer = $crawler->filter('form[action*="/merge"]')->form();
        self::assertSame((string) $phoneOnly->id, $offer->getValues()['with']);
        $this->client->request(Request::METHOD_POST, $offer->getUri(), ['with' => $other->id] + $offer->getPhpValues());

        self::assertStringContainsString('Pour fusionner deux contacts, un seul des deux doit avoir une adresse email.', $this->client->followRedirect()->filter('#flash-messages')->text());
    }

    public function testAnOptInWithTheNumberOfAnotherContactSaysWhatToDo(): void
    {
        $audience = $this->createAudience(requireDoubleOptIn: false);
        $this->createPhoneContact($audience, '0612345678');

        self::assertStringContainsString(
            'Un autre contact de cette liste utilise déjà ce numéro. Fusionnez les deux, ou changez-le.',
            $this->optIn(['audience' => $audience->id, 'email' => 'new@example.tld', 'phone' => '06 12 34 56 78']),
        );
    }

    /** The reason of the transport is text, whatever it holds. */
    public function testAConfirmationMailThatCannotLeaveSaysWhy(): void
    {
        $audience = $this->createAudience();
        $this->client->getContainer()->get(EventDispatcherInterface::class)->addListener(
            MessageEvent::class,
            static fn (): never => throw new TransportException('<b>Refused</b>'),
        );

        self::assertStringContainsString(
            '<b>Refused</b>',
            $this->optIn(['audience' => $audience->id, 'email' => 'new@example.tld']),
        );
        self::assertSelectorNotExists('#flash-messages .alert b');
    }

    /** @param array<string, int|string|null> $values */
    private function optIn(array $values): string
    {
        $form = $this->client->request(Request::METHOD_GET, '/admin/newsletter/contact/opt-in')->filter('form[method=post]')->form();
        $this->client->request(Request::METHOD_POST, $form->getUri(), $values + $form->getPhpValues());

        return $this->client->followRedirect()->filter('#flash-messages')->text();
    }

    private function segmentUrl(Campaign $campaign): string
    {
        return '/admin/newsletter/campaign/'.$campaign->id.'/preview-segment';
    }

    /** All the messages of the page: a flat file changed by another test adds its own. */
    private function flashOf(string $url): string
    {
        $this->client->request(Request::METHOD_GET, $url);
        self::assertResponseRedirects();

        return $this->client->followRedirect()->filter('#flash-messages')->text();
    }
}
