<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Admin;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Admin\Tests\AbstractAdminTestClass;
use Pushword\Core\Entity\Page;
use Pushword\Core\Entity\User;
use Pushword\Newsletter\Admin\AudienceCrudController;
use Pushword\Newsletter\Entity\Audience;
use Pushword\Newsletter\Entity\Automation;
use Pushword\Newsletter\Entity\AutomationStep;
use Pushword\Newsletter\Entity\Campaign;
use Pushword\Newsletter\Entity\CampaignRecipient;
use Pushword\Newsletter\Entity\ClickEvent;
use Pushword\Newsletter\Entity\Contact;
use Pushword\Newsletter\Entity\EmailBlock;
use Pushword\Newsletter\Enum\CampaignStatus;
use Pushword\Newsletter\Service\CampaignSender;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Mime\Email;
use Twig\Environment;

#[Group('integration')]
final class NewsletterAdminTest extends AbstractAdminTestClass
{
    /** @return iterable<string, array{string, string}> */
    public static function newsletterCreationForms(): iterable
    {
        yield 'campaign' => ['campaign', 'Campaign'];
        yield 'block' => ['block', 'EmailBlock'];
        yield 'automation' => ['automation', 'Automation'];
        yield 'audience' => ['audience', 'Audience'];
    }

    #[DataProvider('newsletterCreationForms')]
    public function testTheSaveShortcutUsesTheStandardCreateAction(string $section, string $entity): void
    {
        $client = $this->loginUser();
        $client->request(Request::METHOD_GET, '/admin/newsletter/'.$section.'/new');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form#new-'.$entity.'-form[data-pw-ctrl-s-native=".action-saveAndReturn"]');
        self::assertSelectorExists('button.action-saveAndReturn[type="submit"][form="new-'.$entity.'-form"]');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function personalizationForms(): iterable
    {
        yield 'new campaign' => ['campaign', false];
        yield 'saved campaign' => ['campaign', true];
        yield 'new block' => ['block', false];
        yield 'saved block' => ['block', true];
    }

    #[DataProvider('personalizationForms')]
    public function testCompositionFormsExplainOnlyTheirSupportedVariables(string $section, bool $saved): void
    {
        $client = $this->loginUser();
        $suffix = 'new';
        if ($saved) {
            $entity = 'campaign' === $section ? $this->campaign($this->seed(), 'Personalized campaign') : new EmailBlock();
            if ($entity instanceof EmailBlock) {
                $entity->name = 'Personalized block';
                $this->entityManager()->persist($entity);
            }

            $this->entityManager()->flush();
            $suffix = $entity->id.'/edit';
        }

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/'.$section.'/'.$suffix);
        self::assertResponseIsSuccessful();
        $help = $crawler->filter('.pw-newsletter-variables');
        self::assertCount(1, $help);
        self::assertSame(['%name%', '%email%', '%firstName%', '%firstName|there%'], $help->filter('dt code')->each(static fn (Crawler $node): string => $node->text()));
        self::assertStringContainsString('when the email is sent', $help->text());
        self::assertCount(0, $help->filter('[data-pw-variable-source]'));
        self::assertStringNotContainsString('newsletter.personalization.', $help->text());
        if ('campaign' === $section) {
            self::assertSelectorExists('[data-pw-editor-widget="editorjs_Campaign_bodyMarkdown"]');
            self::assertSelectorExists('[data-preview-url="/admin/newsletter/campaign-preview"] iframe[sandbox="allow-same-origin"][srcdoc=""]');
            self::assertSelectorExists('script[type="module"][src^="/bundles/pushwordnewsletter/campaign-review.js?"]');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function personalizationSources(): iterable
    {
        yield 'contact' => ['contact'];
        yield 'page' => ['page'];
    }

    #[DataProvider('personalizationSources')]
    public function testAutomationHelpInitiallyMatchesItsSavedTriggerSource(string $source): void
    {
        $client = $this->loginUser();
        $automation = new Automation();
        $automation->name = 'Variable help';
        $automation->audience = $this->seed();
        $automation->source = $source;

        $step = new AutomationStep();
        $step->subject = 'Hello %name%';

        $automation->addStep($step);
        $this->entityManager()->persist($automation);
        $this->entityManager()->flush();
        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/automation/'.$automation->id.'/edit');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('details[open] [data-step-subject]'));
        $help = $crawler->filter('[data-pw-mail-variables]');
        self::assertCount(1, $help);
        self::assertCount(1, $help->filter('[data-pw-variable-source="'.$source.'"]:not([hidden])'));
        self::assertCount(1, $help->filter('[data-pw-variable-source][hidden]'));
        self::assertCount(4, $help->filter('.pw-newsletter-variables-content > dl dt code'));
        self::assertSame(['{{ contact.name }}', '{{ contact.email }}'], $help->filter('[data-pw-variable-source="contact"] dt code')->each(static fn (Crawler $node): string => $node->text()));
        self::assertSame(['{{ page.h1 }}', '{{ page.excerpt }}', '{{ page.chapeau }}', '{{ page.mainContent }}', '{{ page.url }}', '{{ page.mainImage }}'], $help->filter('[data-pw-variable-source="page"] dt code')->each(static fn (Crawler $node): string => $node->text()));
        self::assertStringNotContainsString('newsletter.personalization.', $help->text());
    }

    /** @return iterable<string, array{string, string}> */
    public static function personalizationLocales(): iterable
    {
        yield 'English' => ['en', '%firstName|there%'];
        yield 'French' => ['fr', '%firstName|à vous%'];
        yield 'German' => ['de', '%firstName|zusammen%'];
        yield 'Italian' => ['it', '%firstName|a tutti%'];
        yield 'Dutch' => ['nl', '%firstName|allemaal%'];
    }

    #[DataProvider('personalizationLocales')]
    public function testVariableHelpIsTranslated(string $locale, string $fallback): void
    {
        self::bootKernel();
        $translator = self::getContainer()->get('translator');
        $originalLocale = $translator->getLocale();
        $translator->setLocale($locale);

        try {
            $html = self::getContainer()->get(Environment::class)->render('@PushwordNewsletter/admin/_personalization_help.html.twig', ['usage' => 'automation', 'source' => 'page']);
            $help = new Crawler($html);
            self::assertCount(1, $help);
            self::assertSame(['%name%', '%email%', '%firstName%', $fallback], $help->filter('.pw-newsletter-variables-content > dl dt code')->each(static fn (Crawler $node): string => $node->text()));
            self::assertStringNotContainsString('newsletter.personalization.', $help->text());
        } finally {
            $translator->setLocale($originalLocale);
        }
    }

    public function testSecondaryCampaignActionsStillSaveAndContinueEditing(): void
    {
        $client = $this->loginUser();
        $campaign = $this->campaign($this->seed(), 'Campaign actions');
        $this->entityManager()->flush();
        $id = $campaign->id;
        $url = '/admin/newsletter/campaign/'.$id.'/edit';
        $crawler = $client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        $secondary = $crawler->filter('.pw-newsletter-more-actions');
        self::assertCount(1, $secondary->selectLink('Duplicate as draft'));
        self::assertCount(1, $secondary->selectLink('Count audience'));
        self::assertCount(1, $secondary->selectButton('Send'));
        self::assertCount(1, $secondary->selectLink('Send test'));
        $form = $secondary->selectButton('Save and continue editing')->form();
        $form['Campaign[workingTitle]'] = 'Updated working title';
        $client->submit($form);
        self::assertResponseRedirects($url);
        $this->entityManager()->clear();
        $stored = $this->entityManager()->find(Campaign::class, $id);
        self::assertNotNull($stored);
        self::assertSame('Updated working title', $stored->workingTitle);
        self::assertTrue($stored->isDraft());
        self::assertEmailCount(0);
    }

    public function testInitialEmptyCampaignOffersOneCreateAction(): void
    {
        $client = $this->loginUser();
        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.pw-newsletter-empty a.btn-primary'));
        self::assertCount(1, $crawler->filter('.content-header')->selectLink('Calendar'));
        self::assertCount(0, $crawler->filter('.content-header .action-new, .action-filters-button, .pw-newsletter-status'));

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign?filters[status][comparison]=%3D&filters[status][value]=sent');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.action-filters-button'));
    }

    public function testDuplicationOpensAnUnsavedDraftAndSavingLeavesTheOriginalIntact(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();
        $original = $this->campaign($audience, 'Sent campaign to copy');
        $original->preheader = 'Original preview';
        $original->bodyMarkdown = 'Hello **%firstName|there%**.';
        $original->emailLayout = 'framed';
        $original->translations = ['fr' => ['subject' => 'Bonjour']];
        $original->schedule(new DateTimeImmutable('-1 day'))->markSending(4)->incrementSent()->markSent();
        $identity = $original->getUtmId();
        $em = $this->entityManager();
        $em->flush();

        $before = $em->getRepository(Campaign::class)->count(['audience' => $audience]);

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/'.$original->id);
        self::assertResponseIsSuccessful();
        $preview = new Crawler($crawler->filter('.pw-campaign-preview iframe')->attr('srcdoc') ?? '');
        self::assertStringContainsString('Hello Alex.', $preview->filter('body')->text());
        $crawler = $client->click($crawler->selectLink('Duplicate as draft')->link());
        self::assertResponseIsSuccessful();
        self::assertSame($before, $em->getRepository(Campaign::class)->count(['audience' => $audience]));
        $form = $crawler->selectButton('Save draft')->form();
        $values = $form->getValues();
        self::assertSame('Sent campaign to copy', $values['Campaign[subject]']);
        self::assertSame('', $values['Campaign[scheduledAt]']);
        self::assertSame('framed', $values['Campaign[emailLayout]']);
        $form['Campaign[subject]'] = 'A new draft';
        $client->submit($form);
        self::assertResponseRedirects('http://localhost/admin/newsletter/campaign');

        $crawler = $client->followRedirect();
        $crawler = $client->click($crawler->selectLink('Create newsletter')->link());
        self::assertResponseIsSuccessful();
        self::assertSame('', $crawler->filter('#Campaign_subject')->attr('value') ?? '');

        $em->clear();
        $copy = $em->getRepository(Campaign::class)->findOneBy(['subject' => 'A new draft']);
        self::assertInstanceOf(Campaign::class, $copy);
        self::assertTrue($copy->isDraft());
        self::assertNull($copy->scheduledAt);
        self::assertSame(0, $copy->recipientCount);
        self::assertSame('Original preview', $copy->preheader);
        self::assertSame('Bonjour', $copy->contentFor('fr')['subject']);
        self::assertNotSame($identity, $copy->getUtmId());
        $savedOriginal = $em->find(Campaign::class, $original->id);
        self::assertInstanceOf(Campaign::class, $savedOriginal);
        self::assertSame('sent', $savedOriginal->getStatusLabel());
        self::assertSame(1, $savedOriginal->sentCount);
        self::assertSame('Sent campaign to copy', $savedOriginal->subject);
    }

    /** The newsletter screens bring their own assets; the rest of the admin does not pay for them. */
    public function testNewsletterAssetsLoadOnlyOnNewsletterScreens(): void
    {
        $client = $this->loginUser();
        $assets = 'link[href^="/bundles/pushwordnewsletter/admin.css"], script[type="module"][src^="/bundles/pushwordnewsletter/admin.js"]';

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/audience');
        self::assertCount(2, $crawler->filter($assets));

        $crawler = $client->request(Request::METHOD_GET, '/admin/page');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter($assets));
    }

    public function testReferenceHelpKeepsDeliveryConsequencesAndEmptyTargetState(): void
    {
        $crawler = $this->loginUser()->request(Request::METHOD_GET, '/admin/newsletter/campaign/new');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-pw-help-summary] input[name="Campaign[scheduledAt]"]'));
        self::assertCount(1, $crawler->filter('[data-pw-help-summary] input[name="Campaign[transactional]"]'));
        self::assertCount(1, $crawler->filter('[data-pw-help] textarea[name="Campaign[segmentAsJson]"]'));
        self::assertStringNotContainsString('Without conditions, every subscriber in the selected audience receives this newsletter.', $crawler->filter('.form-fieldset-help')->text(''));
    }

    /** @return iterable<string, array{string, int, int}> */
    public static function referenceHelpScreens(): iterable
    {
        yield 'audience' => ['/admin/newsletter/audience/new', 9, 4];
        yield 'automation' => ['/admin/newsletter/automation/new', 8, 1];
        yield 'campaign' => ['/admin/newsletter/campaign/new', 8, 3];
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function emptyValueConsequences(): iterable
    {
        yield 'audience analytics' => ['/admin/newsletter/audience/new', 'Audience[utmSource]', 'newsletterHelpUtmSource'];
        yield 'campaign cadence' => ['/admin/newsletter/campaign/new', 'Campaign[rateSeconds]', 'newsletterHelpCadence'];
    }

    #[DataProvider('emptyValueConsequences')]
    public function testEmptyValueConsequencesRemainVisible(string $url, string $field, string $summaryKey): void
    {
        $crawler = $this->loginUser()->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        $summary = self::getContainer()->get('translator')->trans($summaryKey);
        self::assertCount(1, $crawler->filter('[data-pw-help-summary="'.$summary.'"] [name="'.$field.'"]')->first());
    }

    #[DataProvider('referenceHelpScreens')]
    public function testReferenceHelpIsOptedInOnEveryNewsletterForm(string $url, int $popovers, int $summaries): void
    {
        $crawler = $this->loginUser()->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        self::assertSame([$popovers, $summaries], [\count($crawler->filter('[data-pw-help]')), \count($crawler->filter('[data-pw-help-summary]'))]);
    }

    public function testAudienceActionsRemainAvailableInOneMenu(): void
    {
        $client = $this->loginUser();
        $this->seed();
        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/audience');
        self::assertResponseIsSuccessful();

        $rows = $crawler->filter('.datagrid tbody tr[data-id]');
        self::assertGreaterThan(0, $rows->count());
        self::assertCount($rows->count(), $rows->filter('.actions-as-dropdown .dropdown-toggle'));
        self::assertCount($rows->count(), $rows->filter('.actions-as-dropdown [data-action-name="emailDesign"]'));
    }

    /** The database cascade would take the contacts and their consent ledger with the audience. */
    public function testAnAudienceWithContactsCannotBeDeletedAloneNorInABatch(): void
    {
        $client = $this->loginUser();
        $full = $this->seed();
        $this->phoneContact($full);
        $empty = $this->createAudience('Empty list');

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/audience');
        $delete = static fn (Audience $audience): string => 'tr[data-id="'.$audience->id.'"] .actions-as-dropdown [data-action-name="delete"]';
        self::assertCount(0, $crawler->filter($delete($full)));
        self::assertCount(1, $crawler->filter($delete($empty)));

        $token = $this->csrfToken($client, 'ea-delete-'.AudienceCrudController::class);
        $client->request(Request::METHOD_POST, '/admin/newsletter/audience/'.$full->id.'/delete', ['token' => $token]);
        self::assertResponseRedirects();
        $client->followRedirect();
        self::assertSelectorTextContains('.alert-danger', 'consent records would be lost');
        self::assertNotNull($this->entityManager()->find(Audience::class, $full->id));

        $client->request(Request::METHOD_POST, '/admin/newsletter/audience/batch-delete', [
            'batchActionName' => 'batchDelete',
            'entityFqcn' => Audience::class,
            'batchActionCsrfToken' => $this->csrfToken($client, 'ea-batch-action-batchDelete-'.Audience::class),
            'batchActionEntityIds' => [(string) $full->id, (string) $empty->id],
        ]);
        self::assertResponseRedirects();
        $this->entityManager()->clear();
        self::assertNotNull($this->entityManager()->find(Audience::class, $full->id));
        self::assertNull($this->entityManager()->find(Audience::class, $empty->id));
    }

    public function testAudienceIndexShowsContactTotalsIncludingEmptyLists(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();
        $empty = $this->createAudience('Empty list');
        $this->phoneContact($audience);

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/audience');
        self::assertResponseIsSuccessful();
        self::assertSame('Contacts', $crawler->filter('th[data-column="contactCount"]')->text());
        self::assertSame('2', $crawler->filter('tr[data-id="'.$audience->id.'"] td[data-column="contactCount"]')->text());
        self::assertSame('0', $crawler->filter('tr[data-id="'.$empty->id.'"] td[data-column="contactCount"]')->text());

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/audience/'.$audience->id.'/edit');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[name="Audience[contactCount]"]'));
    }

    private ?int $audienceId = null;

    /** @var list<int> */
    private array $extraAudienceIds = [];

    /** @var list<int|null> child first: the parent cannot go while it is one */
    private array $sectionPageIds = [];

    protected function tearDown(): void
    {
        if ($this->client instanceof KernelBrowser) {
            $connection = $this->entityManager()->getConnection();

            $pageIds = array_filter($this->sectionPageIds, static fn (?int $pageId): bool => null !== $pageId);

            foreach ($pageIds as $pageId) {
                $connection->executeStatement('DELETE FROM page WHERE id = :id', ['id' => $pageId]);
            }

            $audienceIds = array_filter(
                [$this->audienceId, ...$this->extraAudienceIds],
                static fn (?int $audienceId): bool => null !== $audienceId,
            );

            foreach ($audienceIds as $audienceId) {
                foreach ([
                    // SQLite does not enforce the `ON DELETE CASCADE` the schema
                    // declares, so the ledger is cleared by hand and first.
                    'DELETE FROM newsletter_click_event WHERE contact_id IN (SELECT id FROM newsletter_contact WHERE audience_id = :id)',
                    'DELETE FROM newsletter_campaign_recipient WHERE campaign_id IN (SELECT id FROM newsletter_campaign WHERE audience_id = :id)',
                    'DELETE FROM newsletter_trigger_log WHERE automation_id IN (SELECT id FROM newsletter_automation WHERE audience_id = :id)',
                    'DELETE FROM newsletter_automation_step WHERE automation_id IN (SELECT id FROM newsletter_automation WHERE audience_id = :id)',
                    'DELETE FROM newsletter_automation WHERE audience_id = :id',
                    'DELETE FROM newsletter_campaign WHERE audience_id = :id',
                    'DELETE FROM newsletter_contact WHERE audience_id = :id',
                    'DELETE FROM newsletter_audience WHERE id = :id',
                ] as $sql) {
                    $connection->executeStatement($sql, ['id' => $audienceId]);
                }
            }
        }

        $this->extraAudienceIds = [];
        $this->sectionPageIds = [];

        parent::tearDown();
    }

    public function testAuthorizedCampaignContentCannotBeChangedThroughTheForm(): void
    {
        $client = $this->loginUser();
        $campaign = $this->campaign($this->seed(), 'Frozen subject');
        $campaign->schedule(new DateTimeImmutable('+1 day'));
        $this->entityManager()->flush();
        $id = $campaign->id;
        $url = '/admin/newsletter/campaign/'.$id.'/edit';
        $crawler = $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="Campaign[subject]"][disabled]');
        self::assertSelectorExists('input[name="Campaign[preheader]"][disabled]');
        $form = $crawler->selectButton('Save changes')->form();
        $values = $form->getPhpValues();
        self::assertIsArray($values['Campaign']);
        $values['Campaign']['subject'] = 'Tampered after authorization';
        $values['Campaign']['bodyMarkdown'] = 'Tampered body';
        $client->request('POST', $url, $values);
        self::assertResponseRedirects();
        $this->entityManager()->clear();
        $stored = $this->entityManager()->find(Campaign::class, $id);
        self::assertNotNull($stored);
        self::assertSame('Frozen subject', $stored->subject);
        self::assertSame('Body', $stored->bodyMarkdown);
    }

    /** @return iterable<string, array{CampaignStatus}> */
    public static function lockedCampaignStatuses(): iterable
    {
        yield 'scheduled' => [CampaignStatus::Scheduled];
        yield 'sending' => [CampaignStatus::Sending];
        yield 'sent' => [CampaignStatus::Sent];
    }

    #[DataProvider('lockedCampaignStatuses')]
    public function testLockedCampaignEditShowsSavedEmail(CampaignStatus $status): void
    {
        $client = $this->loginUser();
        $campaign = $this->campaign($this->seed(), 'Saved newsletter');
        $campaign->bodyMarkdown = 'A **readable** paragraph.';
        match ($status) {
            CampaignStatus::Scheduled => $campaign->schedule(new DateTimeImmutable('+1 day')),
            CampaignStatus::Sending => $campaign->markSending(1),
            CampaignStatus::Sent => $campaign->markSending(1)->markSent(),
            CampaignStatus::Draft, CampaignStatus::Paused => throw new LogicException('Expected a locked campaign status.'),
        };
        $this->entityManager()->flush();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/'.$campaign->id.'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-pw-editor-widget], [data-preview-url]');
        self::assertSelectorExists('[data-pw-email-preview] iframe[sandbox=""][title="Email preview"]');
        self::assertSelectorExists('.pw-newsletter-source:not([open])');
        self::assertSame($campaign->bodyMarkdown, $crawler->filter('.pw-newsletter-source pre')->text(null, false));

        $preview = new Crawler($crawler->filter('[data-pw-email-preview] iframe')->attr('srcdoc') ?? '');
        self::assertStringContainsString('<strong>readable</strong>', $preview->html());
        self::assertEmailCount(0);
    }

    public function testLockedCampaignEditShowsSourceWhenPreviewFails(): void
    {
        $client = $this->loginUser();
        $campaign = $this->campaign($this->seed(), 'Saved newsletter')->markSent();
        $campaign->bodyMarkdown = "```newsletter-block\n<b>Invalid block</b>\n```";
        $this->entityManager()->flush();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/'.$campaign->id.'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-pw-editor-widget], [data-pw-email-preview]');
        self::assertSelectorExists('.pw-newsletter-source[open]');
        self::assertSelectorNotExists('.pw-newsletter-source pre b');
        self::assertSame($campaign->bodyMarkdown, $crawler->filter('.pw-newsletter-source pre')->text(null, false));
    }

    #[DataProvider('emptyCampaignBodies')]
    public function testLockedCampaignEditShowsAnEmptyMessageWhenThereIsNoBody(string $body): void
    {
        $client = $this->loginUser();
        $campaign = $this->campaign($this->seed(), 'Empty newsletter')->markSent();
        $campaign->bodyMarkdown = $body;
        $this->entityManager()->flush();

        $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/'.$campaign->id.'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-pw-editor-widget], [data-pw-email-preview], .pw-newsletter-source');
        self::assertSelectorTextContains('.pw-newsletter-composer', 'This email has no content yet');
    }

    public function testEveryIndexRenders(): void
    {
        $client = $this->loginUser();
        $this->seed();

        foreach (['audience', 'contact', 'campaign', 'campaigns', 'block', 'campaign-recipient', 'automation', 'automation-delivery'] as $section) {
            $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/'.$section);
            self::assertSame(200, $client->getResponse()->getStatusCode(), $section.' index');
            self::assertCount(7, $crawler->filter('.pw-newsletter-nav a'));
            $viewport = $crawler->filter('meta[name="viewport"]')->attr('content') ?? '';
            self::assertStringNotContainsString('user-scalable=no', $viewport);
            self::assertStringNotContainsString('maximum-scale=1', $viewport);
            $activeSection = match ($section) {
                'campaigns', 'campaign-recipient' => 'campaign',
                default => $section,
            };
            self::assertStringEndsWith(
                '/admin/newsletter/'.$activeSection,
                $crawler->filter('.pw-newsletter-nav a[aria-current="page"]')->attr('href') ?? '',
            );
        }
    }

    public function testStatisticsFiltersHaveMatchingLabels(): void
    {
        $client = $this->loginUser();
        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/statistics');
        self::assertResponseIsSuccessful();
        foreach (['from', 'to', 'audience', 'clickScope', 'basis', 'window', 'groupBy'] as $field) {
            $id = 'statistics-'.$field;
            self::assertCount(1, $crawler->filter('#'.$id));
            self::assertCount(1, $crawler->filter('label[for="'.$id.'"]'));
        }
    }

    public function testReportOptionsOpenWhenAValueIsAppliedOrNeedsCorrection(): void
    {
        $client = $this->loginUser();
        $url = '/admin/newsletter/statistics';

        $crawler = $client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('details:not([open]) #statistics-window'));

        $crawler = $client->request(Request::METHOD_GET, $url.'?window=7');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('details[open] #statistics-window option[value="7"][selected]'));

        $crawler = $client->request(Request::METHOD_GET, $url.'?basis=invalid');
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        self::assertCount(1, $crawler->filter('details[open] #statistics-basis[aria-invalid="true"][aria-describedby="statistics-basis-error"]'));
        self::assertCount(1, $crawler->filter('[role="alert"] a[href="#statistics-basis"]'));
    }

    public function testContactIdentityIsCompactAndKeepsPhoneOnlyContactsVisible(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();
        $phone = $this->phoneContact($audience);
        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/contact');
        self::assertResponseIsSuccessful();
        $identities = $crawler->filter('.pw-newsletter-contact-identity');
        self::assertStringContainsString('admin-contact@example.tld', implode(' ', $identities->each(static fn (Crawler $identity): string => $identity->text())));
        self::assertStringContainsString('0612345678', $crawler->filter('article')->text());
        self::assertCount(0, $crawler->filter('td[data-column="phone"], td[data-column="tags"], td[data-column="locale"]'));

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/contact/'.$phone->id);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('0612345678', $crawler->filter('h1')->text());
        self::assertStringNotContainsString('Null', $crawler->filter('article')->text());
        self::assertStringContainsString('Subscribed', $crawler->filter('article')->text());
        $addressed = $this->entityManager()->getRepository(Contact::class)->findOneBy(['email' => 'admin-contact@example.tld', 'audience' => $audience->id]);
        self::assertInstanceOf(Contact::class, $addressed);
        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/contact/'.$addressed->id);
        self::assertSame('Subscribed', $crawler->filter('table tbody .badge')->first()->text());
        self::assertCount(1, $crawler->filter('.pw-newsletter-contact-actions form[action$="/unsubscribe"] input[name="_token"]'));
        self::assertCount(1, $crawler->filter('.page-actions > a.action-edit'));
        self::assertCount(0, $crawler->filter('.page-actions > form[action$="/unsubscribe"]'));
    }

    public function testWritingFormsHaveTranslatedGuidanceAndOneCreationPath(): void
    {
        $client = $this->loginUser();
        $this->seed();
        foreach (['audience', 'campaign', 'automation'] as $section) {
            $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/'.$section.'/new');
            self::assertResponseIsSuccessful();
            self::assertDoesNotMatchRegularExpression('/\bnewsletter\.[a-z][a-zA-Z.]+/', $crawler->filter('article')->text());
            self::assertCount(0, $crawler->filter('button[value="saveAndAddAnother"]'));
            if (\in_array($section, ['campaign', 'automation'], true)) {
                $id = 'newsletter-'.$section.'-audience-label';
                self::assertSame($id, $crawler->filter('select[name="'.ucfirst($section).'[audience]"]')->attr('aria-labelledby'));
                self::assertCount(1, $crawler->filter('label#'.$id));
            }
        }
    }

    public function testEmailDesignCanBePreviewedWithoutSavingAndThenSaved(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();
        $audienceId = $audience->id;
        $url = '/admin/newsletter/audience/'.$audienceId.'/email-design';
        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/audience');
        self::assertCount(1, $crawler->filter('a[href$="'.$url.'"]'));

        $crawler = $client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        self::assertSame('', $crawler->filter('iframe')->attr('sandbox'));
        self::assertSame('mobile', $crawler->filter('[data-pw-email-preview]')->attr('data-viewport'));
        self::assertSame('true', $crawler->filter('[data-preview-width="mobile"]')->attr('aria-pressed'));
        self::assertSame('false', $crawler->filter('[data-preview-width="desktop"]')->attr('aria-pressed'));
        $form = $crawler->filter('form[name="email_design"]')->form();
        $form['email_design[emailLayout]'] = 'framed';
        $form['email_design[headerMarkdown]'] = '## Our brand';
        $form['email_design[footerMarkdown]'] = 'Our signature';
        $form['email_design[sampleBody]'] = 'Hello **%name%**.';
        $values = $form->getPhpValues();
        $values['preview'] = '1';
        $client->request(Request::METHOD_POST, $url, $values);
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertIsString($data['html']);
        $preview = new Crawler($data['html']);
        self::assertCount(2, $preview->filter('table[role="presentation"]'));
        self::assertStringContainsString('Our brand', $preview->filter('body')->text());
        self::assertStringContainsString('Our signature', $preview->filter('body')->text());
        self::assertStringContainsString('Hello Alex.', $preview->filter('body')->text());
        self::assertEmailCount(0);

        $this->entityManager()->clear();
        $stored = $this->entityManager()->find(Audience::class, $audienceId);
        self::assertInstanceOf(Audience::class, $stored);
        self::assertFalse($stored->emailWrapped);
        self::assertSame(Audience::DEFAULT_EMAIL_HEADER, $stored->headerMarkdown);
        self::assertSame(Audience::DEFAULT_EMAIL_FOOTER, $stored->footerMarkdown);

        unset($values['preview']);
        $client->request(Request::METHOD_POST, $url, $values);
        self::assertResponseRedirects($url);
        $this->entityManager()->clear();
        $stored = $this->entityManager()->find(Audience::class, $audienceId);
        self::assertInstanceOf(Audience::class, $stored);
        self::assertTrue($stored->emailWrapped);
        self::assertSame('## Our brand', $stored->headerMarkdown);
        self::assertSame('Our signature', $stored->footerMarkdown);

        $crawler = $client->request(Request::METHOD_GET, $url);
        $form = $crawler->filter('form[name="email_design"]')->form();
        $form['email_design[emailLayout]'] = 'simple';
        $client->submit($form);
        self::assertResponseRedirects($url);
        $this->entityManager()->clear();
        $stored = $this->entityManager()->find(Audience::class, $audienceId);
        self::assertInstanceOf(Audience::class, $stored);
        self::assertFalse($stored->emailWrapped);
        self::assertSame('## Our brand', $stored->headerMarkdown);

        $crawler = $client->request(Request::METHOD_GET, $url);
        $form = $crawler->filter('form[name="email_design"]')->form();
        $form['email_design[headerMarkdown]'] = '';
        $form['email_design[footerMarkdown]'] = '';
        $client->submit($form);
        self::assertResponseRedirects($url);
        $this->entityManager()->clear();
        $stored = $this->entityManager()->find(Audience::class, $audienceId);
        self::assertInstanceOf(Audience::class, $stored);
        self::assertSame('', $stored->headerMarkdown);
        self::assertSame('', $stored->footerMarkdown);
    }

    public function testEmailDesignIsNotAPublicPreviewEndpoint(): void
    {
        $client = self::createClient();
        $client->request(Request::METHOD_POST, '/admin/newsletter/audience/1/email-design', ['preview' => '1']);
        self::assertResponseRedirects('/login');
    }

    /** @return iterable<string, array{string}> */
    public static function twigPresets(): iterable
    {
        yield 'classic' => ['pushword'];
        yield 'letter' => ['pushword_letter'];
        yield 'bulletin' => ['pushword_bulletin'];
    }

    #[DataProvider('twigPresets')]
    public function testATwigPresetCanBePreviewedAndSavedAndRejectsAnUnregisteredTemplate(string $preset): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();
        $id = $audience->id;
        $url = '/admin/newsletter/audience/'.$id.'/email-design';
        $crawler = $client->request(Request::METHOD_GET, $url);
        $form = $crawler->filter('form[name="email_design"]')->form();
        $form['email_design[emailLayout]'] = 'twig:'.$preset;
        $form['email_design[headerMarkdown]'] = 'Retained header';
        $form['email_design[sampleBody]'] = 'Live content';
        $values = $form->getPhpValues();
        $client->request(Request::METHOD_POST, $url, [...$values, 'preview' => '1']);
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertIsString($data['html']);
        self::assertStringContainsString('Pushword', $data['html']);
        self::assertStringContainsString('Live content', $data['html']);
        self::assertStringNotContainsString('Retained header', $data['html']);
        self::assertEmailCount(0);
        $this->entityManager()->clear();
        $stored = $this->entityManager()->find(Audience::class, $id);
        self::assertInstanceOf(Audience::class, $stored);
        self::assertNull($stored->emailTemplate);

        $client->request(Request::METHOD_POST, $url, $values);
        self::assertResponseRedirects($url);
        $this->entityManager()->clear();
        $stored = $this->entityManager()->find(Audience::class, $id);
        self::assertInstanceOf(Audience::class, $stored);
        self::assertSame($preset, $stored->emailTemplate);
        self::assertSame('Retained header', $stored->headerMarkdown);
        $crawler = $client->request(Request::METHOD_GET, $url);
        self::assertCount(1, $crawler->filter('input[value="twig:'.$preset.'"]:checked'));
        self::assertCount(1, $crawler->filter('[data-email-editable][hidden]'));

        $form = $crawler->filter('form[name="email_design"]')->form();
        $values = $form->getPhpValues();
        self::assertIsArray($values['email_design']);
        $values['email_design']['emailLayout'] = 'twig:unregistered';
        $client->request(Request::METHOD_POST, $url, [...$values, 'preview' => '1']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $client->request(Request::METHOD_POST, $url, $values);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->entityManager()->clear();
        $stored = $this->entityManager()->find(Audience::class, $id);
        self::assertInstanceOf(Audience::class, $stored);
        self::assertSame($preset, $stored->emailTemplate);

        $crawler = $client->request(Request::METHOD_GET, $url);
        $form = $crawler->filter('form[name="email_design"]')->form();
        $form['email_design[emailLayout]'] = 'framed';
        $client->submit($form);
        self::assertResponseRedirects($url);
        $this->entityManager()->clear();
        $stored = $this->entityManager()->find(Audience::class, $id);
        self::assertInstanceOf(Audience::class, $stored);
        self::assertNull($stored->emailTemplate);
        self::assertTrue($stored->emailWrapped);
        self::assertSame('Retained header', $stored->headerMarkdown);
    }

    public function testEmailDesignRejectsAnInvalidTokenForPreviewAndSave(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();
        $url = '/admin/newsletter/audience/'.$audience->id.'/email-design';
        $crawler = $client->request(Request::METHOD_GET, $url);
        $form = $crawler->filter('form[name="email_design"]')->form();
        $form['email_design[headerMarkdown]'] = 'Not saved';
        $form['email_design[_token]'] = 'invalid';
        $values = $form->getPhpValues();
        $values['preview'] = '1';
        $client->request(Request::METHOD_POST, $url, $values);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        unset($values['preview']);
        $client->request(Request::METHOD_POST, $url, $values);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->entityManager()->clear();
        $stored = $this->entityManager()->find(Audience::class, $audience->id);
        self::assertInstanceOf(Audience::class, $stored);
        self::assertSame(Audience::DEFAULT_EMAIL_HEADER, $stored->headerMarkdown);
    }

    public function testAutomationRowsShowTheirStatusAndActualStepCount(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        foreach ([0, 2] as $stepCount) {
            $automation = new Automation();
            $automation->audience = $audience;
            $automation->name = 'Sequence '.$stepCount;
            $automation->enabled = 0 !== $stepCount;

            for ($position = 0; $position < $stepCount; ++$position) {
                $step = new AutomationStep();
                $step->position = $position;
                $step->subject = 'Email '.$position;
                $automation->addStep($step);
            }

            $this->entityManager()->persist($automation);
        }

        $this->entityManager()->flush();
        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/automation', [
            'query' => 'Sequence',
            'filters' => ['audience' => ['comparison' => '=', 'value' => $audience->id]],
        ]);

        foreach ([0 => 'Paused', 2 => 'Active'] as $stepCount => $status) {
            $row = $crawler->filter('tr')->reduce(static fn (Crawler $row): bool => str_contains($row->text(), 'Sequence '.$stepCount));
            self::assertCount(1, $row);
            self::assertSame((string) $stepCount, $row->filter('td.field-integer')->text());
            self::assertSame($status, $row->filter('td[data-column="enabled"]')->text());
            self::assertSame('Contact event', $row->filter('td[data-column="source"]')->text());
        }

        $crawler = $client->click($crawler->filter('.pw-newsletter-status')->selectLink('Paused')->link());
        self::assertResponseIsSuccessful();
        self::assertSame('Paused', $crawler->filter('.pw-newsletter-status [aria-current="page"]')->text());
        self::assertSelectorTextContains('.datagrid tbody', 'Sequence 0');
        self::assertSelectorTextNotContains('.datagrid tbody', 'Sequence 2');
        self::assertStringContainsString('query=Sequence', $client->getRequest()->getUri());
        self::assertSame(['comparison' => '=', 'value' => (string) $audience->id], $client->getRequest()->query->all('filters')['audience']);

        $client->click($crawler->filter('.pw-newsletter-status')->selectLink('All')->link());
        self::assertSelectorTextContains('.datagrid tbody', 'Sequence 0');
        self::assertSelectorTextContains('.datagrid tbody', 'Sequence 2');
    }

    public function testAnEmptySearchCanBeClearedWithoutLeavingTheNewsletterList(): void
    {
        $client = $this->loginUser();
        $this->seed();
        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/automation?query=unmatched-automation');

        self::assertCount(0, $crawler->filter('.pw-newsletter-empty'));
        $clearLink = $crawler->filter('.pw-empty-state a')->link();
        self::assertStringNotContainsString('query=', $clearLink->getUri());
        $client->click($clearLink);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.pw-newsletter-nav a[aria-current="page"][href$="/automation"]');
        self::assertSelectorExists('.pw-newsletter-empty');
    }

    public function testAutomationsAreFilteredByASourceGoingByItsTranslatedName(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();
        $automations = [];
        foreach (['contact', 'page'] as $source) {
            $automations[$source] = new Automation();
            $automations[$source]->name = 'Filtered '.$source;
            $automations[$source]->audience = $audience;
            $automations[$source]->source = $source;
            $this->entityManager()->persist($automations[$source]);
        }

        $this->entityManager()->flush();

        $filters = $client->request(Request::METHOD_GET, '/admin/newsletter/automation/render-filters');
        self::assertResponseIsSuccessful();
        $choices = $filters->filter('select[name="filters[source][value]"] option:not([value=""])');
        self::assertContains('Contact event', $choices->extract(['_text']));
        self::assertContains('Page publication', $choices->extract(['_text']));

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/automation?filters[source][comparison]=%3D&filters[source][value]=page');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('tr[data-id="'.$automations['page']->id.'"]'));
        self::assertCount(0, $crawler->filter('tr[data-id="'.$automations['contact']->id.'"]'));
    }

    public function testTheCampaignListLeadsToReviewBeforeSending(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();
        $campaign = $this->campaign($audience, 'Review this draft');
        $scheduled = $this->campaign($audience, 'Already scheduled')->schedule(new DateTimeImmutable('+1 day'));
        $sent = $this->campaign($audience, 'Already sent')->markSending(2)->markSent();
        $this->entityManager()->flush();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign');
        foreach ([$scheduled, $sent] as $otherCampaign) {
            $row = $crawler->filter('tr[data-id="'.$otherCampaign->id.'"]');
            self::assertSame('Review campaign', $row->filter('a.action-detail')->text());
        }

        $sentRow = $crawler->filter('tr[data-id="'.$sent->id.'"]');
        self::assertCount(1, $sentRow->filter('.dropdown-menu [data-action-name="recipients"]'));

        $crawler = $client->click($crawler->filter('.pw-newsletter-status')->selectLink('Drafts')->link());
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('tr[data-id="'.$scheduled->id.'"]'));
        $row = $crawler->filter('tr[data-id="'.$campaign->id.'"]');
        self::assertSame('Review and send', $row->filter('a.action-detail')->text());
        $edit = $row->filter('a.action-edit');
        self::assertSame('Edit', $edit->attr('aria-label'));
        self::assertSame('', $edit->text());
        self::assertSame('/admin/newsletter/campaign/'.$campaign->id.'/edit', parse_url($edit->link()->getUri(), \PHP_URL_PATH));
        self::assertCount(1, $row->filter('td.actions [data-bs-toggle="dropdown"][aria-label="Actions for row '.$campaign->id.'"]'));
        $delete = $row->filter('.dropdown-menu [data-action-name="delete"][data-action-confirmation="true"]');
        self::assertSame('/admin/newsletter/campaign/'.$campaign->id.'/delete', parse_url($delete->attr('formaction') ?? '', \PHP_URL_PATH));
        self::assertCount(0, $row->filter('.dropdown-menu [data-action-name="recipients"]'));
        // Only pinning can post from the row. Sending still requires the review page.
        $forms = $row->filter('form[method="post"]');
        self::assertCount(1, $forms);
        self::assertSame('/admin/list-pin/admin_newsletter_campaign_index/'.$campaign->id, parse_url($forms->attr('action') ?? '', \PHP_URL_PATH));

        $client->click($row->filter('a.action-detail')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[action*="/send"]');
        self::assertSelectorNotExists('form[action*="/schedule"]');
    }

    public function testCampaignReviewRendersTheEmailAndKeepsSourceCollapsed(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();
        $audience->headerMarkdown = 'Audience header';

        $campaign = $this->campaign($audience, 'Review <this> draft');
        $campaign->bodyMarkdown = "Hello **%name%**.\\\n<https://example.com/hiking>\n\n<script>alert('source')</script>";
        $campaign->emailLayout = 'framed';
        $this->entityManager()->flush();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/'.$campaign->id);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Review <this> draft', $crawler->filter('h1')->text());
        self::assertSame('Draft', $crawler->filter('.pw-campaign-status')->text());
        self::assertCount(0, $crawler->filter('.pw-campaign-preheader, [data-campaign-results], .field-group'));
        self::assertCount(1, $crawler->filter('[data-campaign-source]:not([open])'));
        self::assertCount(1, $crawler->filter('.pw-campaign-preview iframe[sandbox="allow-same-origin"]'));
        self::assertCount(1, $crawler->filter('[data-preview-width="desktop"][aria-pressed="true"]'));
        self::assertCount(1, $crawler->filter('.page-actions button[data-bs-toggle="dropdown"][aria-label="More actions"]'));
        self::assertSame($campaign->bodyMarkdown, $crawler->filter('[data-campaign-source] pre')->text(null, false));
        self::assertCount(0, $crawler->filter('[data-campaign-source] script'));

        $preview = new Crawler($crawler->filter('.pw-campaign-preview iframe')->attr('srcdoc') ?? '');
        self::assertSame('Alex', $preview->filter('strong')->text());
        self::assertCount(1, $preview->filter('a[href="https://example.com/hiking"]'));
        self::assertStringContainsString('Audience header', $preview->filter('body')->text());
        self::assertCount(2, $preview->filter('table[role="presentation"]'));
        self::assertCount(1, $preview->filter('a[href$="/#unsubscribe"]'));
        self::assertStringContainsString('Admin test', $crawler->filter('.pw-campaign-summary')->text());
        self::assertEmailCount(0);
    }

    public function testCampaignReviewShowsDeliveryResultsAndTransactionalDesign(): void
    {
        $client = $this->loginUser();
        $campaign = $this->campaign($this->seed(), 'Sent campaign');
        $campaign->preheader = 'A short preview line';
        $campaign->transactional = true;
        $campaign->markSending(2)->markSent();
        $this->entityManager()->flush();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/'.$campaign->id);
        self::assertResponseIsSuccessful();
        self::assertSame('Sent', $crawler->filter('.pw-campaign-status')->text());
        self::assertSame('A short preview line', $crawler->filter('.pw-campaign-preheader')->text());
        self::assertCount(6, $crawler->filter('[data-campaign-results] dl > div'));
        self::assertSame('2', $crawler->filter('[data-campaign-results] dd')->first()->text());
        $preview = new Crawler($crawler->filter('iframe')->attr('srcdoc') ?? '');
        self::assertCount(0, $preview->filter('a[href$="/#unsubscribe"]'));
        self::assertCount(0, $crawler->filter('form[action$="/send"], form[action$="/schedule"]'));
        self::assertEmailCount(0);
    }

    public function testCampaignReviewWithoutAnAudienceCanStillBeEdited(): void
    {
        $client = $this->loginUser();
        $campaign = $this->campaign($this->seed(), 'Choose an audience');
        $campaign->audience = null;
        $this->entityManager()->flush();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/'.$campaign->id);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('iframe'));
        self::assertCount(1, $crawler->filter('.page-actions a.action-edit'));
        self::assertCount(1, $crawler->filter('.pw-campaign-empty a.action-edit'));
        self::assertCount(0, $crawler->filter('.pw-campaign-audience-help, .pw-campaign-summary'));
        self::assertStringContainsString('Choose an audience', $crawler->filter('.pw-campaign-message')->text());

        $this->entityManager()->getConnection()->executeStatement('DELETE FROM newsletter_campaign WHERE id = :id', ['id' => $campaign->id]);
    }

    #[DataProvider('emptyCampaignBodies')]
    public function testEmptyCampaignReviewExplainsHowToAddContent(string $body): void
    {
        $client = $this->loginUser();
        $campaign = $this->campaign($this->seed(), 'Write your message');
        $campaign->bodyMarkdown = $body;
        $this->entityManager()->flush();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/'.$campaign->id);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('iframe, [data-preview-width], [data-campaign-source]'));
        self::assertSame('This email has no content yet', $crawler->filter('#campaign-empty-title')->text());
        self::assertCount(1, $crawler->filter('.pw-campaign-empty a.action-edit[href$="/'.$campaign->id.'/edit"]'));
        self::assertStringContainsString('Admin test', $crawler->filter('.pw-campaign-summary')->text());
        self::assertEmailCount(0);
    }

    /** @return iterable<string, array{string}> */
    public static function emptyCampaignBodies(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace' => [" \n\t "];
    }

    public function testDetailPagesTellRulesAndTranslationsInWords(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();
        $campaign = $this->campaign($audience, 'Told in words');
        $campaign->segment = [['field' => 'tag', 'op' => 'has', 'value' => 'Hiking']];
        $campaign->translations = ['de' => ['subject' => 'Hallo <b>alle</b>', 'preheader' => 'Kurz', 'bodyMarkdown' => '**Lies das.**'], 'es' => ['subject' => 'Hola']];

        $automation = new Automation();
        $automation->name = 'Told in words';
        $automation->audience = $audience;
        $automation->triggerWhen = [['field' => 'createdAt', 'op' => 'olderThan', 'value' => '2d']];
        $automation->stopWhen = [['field' => 'forgotten', 'op' => 'has', 'value' => 'x']];
        $this->entityManager()->persist($automation);
        $this->entityManager()->flush();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/'.$campaign->id);
        self::assertResponseIsSuccessful();
        $summary = $crawler->filter('.pw-campaign-summary')->text();
        self::assertStringContainsString('Tags include “Hiking”', $summary);
        self::assertStringContainsString('de Hallo <b>alle</b> Kurz', $summary);
        self::assertStringContainsString('es Hola', $summary);
        self::assertStringNotContainsString('"field"', $summary);
        self::assertCount(1, $crawler->filter('.pw-campaign-summary details pre:contains("**Lies das.**")'));

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/automation/'.$automation->id);
        self::assertResponseIsSuccessful();
        $main = $crawler->filter('#main')->text();
        self::assertStringContainsString('Sign-up date goes back more than 2 days', $main);
        self::assertStringContainsString('"field": "forgotten"', $main, 'a rule nothing reads any more is shown as stored');

        $this->entityManager()->getConnection()->executeStatement('DELETE FROM newsletter_campaign WHERE id = :id', ['id' => $campaign->id]);
        $this->entityManager()->getConnection()->executeStatement('DELETE FROM newsletter_automation WHERE id = :id', ['id' => $automation->id]);
    }

    public function testCampaignReviewKeepsScheduledRecipientsAndAudienceDesignVisible(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();
        $audience->transactional = true;

        $campaign = $this->campaign($audience, 'Scheduled for hikers');
        $campaign->segment = [['field' => 'tag', 'op' => 'has', 'value' => 'Hiking']];
        $campaign->schedule(new DateTimeImmutable('+1 day'));
        $this->entityManager()->flush();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/'.$campaign->id);
        self::assertResponseIsSuccessful();
        self::assertSame('Scheduled', $crawler->filter('.pw-campaign-status')->text());
        self::assertStringContainsString('Scheduled for', $crawler->filter('.pw-campaign-summary')->text());
        self::assertStringContainsString('Filtered contacts', $crawler->filter('.pw-campaign-audience-help')->text());
        self::assertStringContainsString('Hiking', $crawler->filter('[data-campaign-settings]')->text());
        self::assertCount(0, $crawler->filter('[data-campaign-results]'));
        self::assertCount(1, $crawler->filter('form[action$="/cancel-schedule"]'));
        $preview = new Crawler($crawler->filter('iframe')->attr('srcdoc') ?? '');
        self::assertCount(0, $preview->filter('a[href$="/#unsubscribe"]'));
    }

    public function testAnAutomationSequenceCanBeCreatedAndReopened(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();
        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/automation/new');
        $prototype = $crawler->filter('[data-prototype]')->attr('data-prototype') ?? '';
        self::assertStringContainsString('data-pw-editor-widget="editorjs_Automation_steps___stepsname___bodyMarkdown"', $prototype);
        self::assertStringContainsString('data-pw-editorjs-config=', $prototype);
        self::assertStringContainsString('class: window.PushwordNewsletterBlock', $prototype);
        self::assertStringContainsString('data-pw-mail-variables', $prototype);
        self::assertStringContainsString('%firstName|there%', $prototype);
        self::assertCount(1, $crawler->filter('script[src*="/bundles/pushwordnewsletter/blocks/blocks.js"]'));
        self::assertSame('Add an email', $crawler->filter('.field-collection-add-button')->text());
        $triggerBody = $crawler->filter('input[name="Automation[activeFrom]"]')->closest('.form-fieldset-body');
        self::assertNotNull($triggerBody);
        self::assertStringNotContainsString('collapse', $triggerBody->attr('class') ?? '');
        $advancedBody = $crawler->filter('input[name="Automation[transactional]"]')->closest('.form-fieldset-body');
        self::assertNotNull($advancedBody);
        $advancedClasses = $advancedBody->attr('class') ?? '';
        self::assertStringContainsString('collapse', $advancedClasses);
        self::assertStringNotContainsString('show', $advancedClasses);

        $values = $crawler->filter('form[name="Automation"]')->form()->getPhpValues();
        self::assertIsArray($values['Automation']);
        $values['Automation']['name'] = 'Editable sequence';
        $values['Automation']['audience'] = (string) $audience->id;
        $values['Automation']['steps'] = [
            ['sequenceNumber' => 1, 'delayMinutes' => 0, 'subject' => 'Welcome', 'bodyMarkdown' => 'Hello!'],
            ['sequenceNumber' => 2, 'delayMinutes' => 1440, 'subject' => 'One day later', 'bodyMarkdown' => 'Some news.', 'emailLayout' => 'personal'],
        ];
        $values['Automation']['hosts'] = ['localhost.dev'];
        $client->request(Request::METHOD_POST, '/admin/newsletter/automation/new', $values);
        self::assertResponseRedirects();

        $automation = $this->entityManager()->getRepository(Automation::class)->findOneBy(['name' => 'Editable sequence']);
        self::assertInstanceOf(Automation::class, $automation);
        self::assertSame(2, $automation->countSteps());
        self::assertSame(1440, $automation->getStep(1)?->delayMinutes);
        self::assertSame([null, 'personal'], [$automation->getStep(0)?->emailLayout, $automation->getStep(1)->emailLayout]);
        self::assertSame(['localhost.dev'], $automation->hosts);

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/automation/'.$automation->id.'/edit');
        self::assertSame(['Welcome', 'One day later'], $crawler->filter('details:not([open]) > summary [data-step-subject]')->each(static fn (Crawler $node): string => $node->text()));
        self::assertSame(['1', '2'], $crawler->filter('summary [data-step-number]')->each(static fn (Crawler $node): string => $node->text()));
        self::assertCount(1, $crawler->filter('[data-pw-automation-recipients] #Automation_audience[aria-labelledby="newsletter-automation-audience-label"]'));
        self::assertCount(1, $crawler->filter('label#newsletter-automation-audience-label'));
        self::assertCount(2, $crawler->filter('input[id$="_subject"][required]'));
        self::assertCount(1, $crawler->filter('.page-actions > button.action-saveAndReturn'));
        foreach (['saveAndContinue', 'previewTrigger', 'history'] as $action) {
            self::assertCount(1, $crawler->filter('.page-actions .dropdown-menu [data-action-name="'.$action.'"]'));
        }

        self::assertCount(2, $crawler->filter('[data-pw-mail-variables]'));
        self::assertSame('Welcome', $crawler->filter('input[name="Automation[steps][0][subject]"]')->attr('value'));
        self::assertCount(1, $crawler->filter('[data-preview-step="0"]'));
        self::assertCount(1, $crawler->filter('[data-preview-step="1"]'));
        self::assertCount(1, $crawler->filter('#Automation_steps_0_bodyMarkdown-preview'));
        self::assertCount(1, $crawler->filter('#Automation_steps_1_bodyMarkdown-preview'));
        foreach ([0, 1] as $index) {
            $panel = $crawler->filter('[data-preview-step="'.$index.'"]');
            self::assertCount(1, $panel->filter('[data-design-panel="preview"][aria-controls="Automation_steps_'.$index.'_bodyMarkdown-preview"]'));
            self::assertCount(1, $panel->filter('.pw-newsletter-design-editor .editorjs-holder'));
            self::assertCount(1, $panel->filter('[data-test-url="/admin/newsletter/automation-test"]'));
            self::assertSame(['', 'personal'][$index], $panel->filter('select[data-preview-layout] option[selected]')->attr('value'));
        }

        self::assertCount(2, $crawler->filter('.pw-newsletter-sequence .editorjs-holder'));
        self::assertCount(1, $crawler->filter('script[src*="/bundles/pushwordnewsletter/blocks/blocks.js"]'));
        $configs = $crawler->filter('.pw-newsletter-sequence [data-pw-editorjs-config]');
        self::assertCount(2, $configs);
        foreach ($configs as $config) {
            self::assertStringContainsString('class: window.PushwordNewsletterBlock', $config->textContent);
        }

        self::assertSame('Hello!', $crawler->filter('#Automation_steps_0_bodyMarkdown')->text());
        self::assertSame('Some news.', $crawler->filter('#Automation_steps_1_bodyMarkdown')->text());
        self::assertSelectorExists('form#edit-Automation-form[data-pw-ctrl-s-native=".action-saveAndContinue"]');
        self::assertSelectorExists('button.action-saveAndContinue[form="edit-Automation-form"]');
    }

    public function testAnInvalidEmailOpensWithItsErrorInTheSequence(): void
    {
        $client = $this->loginUser();
        $automation = new Automation();
        $automation->name = 'Invalid email';
        $automation->audience = $this->seed();
        foreach (['Welcome', 'Follow up'] as $position => $subject) {
            $step = new AutomationStep();
            $step->position = $position;
            $step->subject = $subject;
            $automation->addStep($step);
        }

        $this->entityManager()->persist($automation);
        $this->entityManager()->flush();
        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/automation/'.$automation->id.'/edit');
        $form = $crawler->filter('form[name="Automation"]')->form();
        $form['Automation[steps][1][subject]'] = '';
        $client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('details[open] #Automation_steps_1_subject[aria-invalid="true"]');
        self::assertSelectorExists('details:not([open]) #Automation_steps_0_subject');
    }

    public function testTheAutomationPreviewReflectsTheUnsavedPostalAddressSetting(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();
        $audience->postalAddress = '3 Test Street';
        $this->entityManager()->flush();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/automation/new');
        $prototype = $crawler->filter('[data-prototype]')->attr('data-prototype') ?? '';
        $token = new Crawler($prototype)->filter('[data-preview-token]')->attr('data-preview-token');

        $request = [
            '_preview_step' => '0',
            '_preview_token' => $token,
            'Automation' => [
                'audience' => (string) $audience->id,
                'steps' => [['subject' => 'Welcome', 'bodyMarkdown' => 'Hello!']],
            ],
        ];
        $url = '/admin/newsletter/automation-preview';
        $client->request(Request::METHOD_POST, $url, $request);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('3 Test Street', (string) $client->getResponse()->getContent());

        $request['Automation']['omitPostalAddress'] = '1';
        $client->request(Request::METHOD_POST, $url, $request);
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertIsString($data['html']);
        self::assertStringNotContainsString('3 Test Street', $data['html']);
        self::assertStringContainsString('/#unsubscribe', $data['html']);
        self::assertEmailCount(0);
    }

    public function testTheCampaignIndexShowsItsAudience(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();
        $this->campaign($audience, 'Audience on index');
        $draft = $this->campaign($audience, 'Draft without audience');
        $draft->audience = null;
        $this->entityManager()->flush();

        try {
            $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign');

            self::assertResponseIsSuccessful();
            $audienceLink = $crawler->filter('td.field-association a[href$="/admin/newsletter/audience/'.$audience->id.'"]');
            self::assertCount(1, $audienceLink);
            self::assertSame('Admin test (localhost.dev)', $audienceLink->text());
            self::assertSame('—', $crawler->filter('tr[data-id="'.$draft->id.'"] td[data-column="audience"]')->text());
        } finally {
            $this->entityManager()->getConnection()->delete('newsletter_campaign', ['id' => $draft->id]);
        }
    }

    public function testTheCampaignIndexShowsOnlyTagConditionsUnderItsAudience(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();
        $campaign = $this->campaign($audience, 'Tagged audience');
        $campaign->segment = ['all' => [
            ['field' => 'tag', 'op' => 'has', 'value' => 'Hiking & camping'],
            ['any' => [
                ['field' => 'tag', 'op' => 'hasNot', 'value' => '<partners>'],
                ['field' => 'tag', 'op' => 'has', 'value' => 'VIP'],
            ]],
            ['field' => 'locale', 'op' => '=', 'value' => 'fr'],
        ]];
        $untagged = $this->campaign($audience, 'Locale only');
        $untagged->segment = [['field' => 'locale', 'op' => '=', 'value' => 'fr']];
        $this->entityManager()->flush();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign');

        self::assertResponseIsSuccessful();
        $audienceCell = $crawler->filter('tr[data-id="'.$campaign->id.'"] td[data-column="audience"]');
        $tags = $audienceCell->filter('ul[aria-label="Tags"]');
        self::assertSame(['Hiking & camping', 'Without <partners>', 'VIP'], $tags->filter('li')->each(static fn (Crawler $tag): string => $tag->text()));
        self::assertCount(0, $crawler->filter('tr[data-id="'.$untagged->id.'"] td[data-column="audience"] ul'));
    }

    public function testTheCampaignIndexShowsTheActualOrScheduledSendDate(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();
        $draft = $this->campaign($audience, 'No send date');
        $scheduled = $this->campaign($audience, 'Scheduled send date')
            ->schedule(new DateTimeImmutable('2030-02-03 10:30:00'));
        $sent = $this->campaign($audience, 'Actual send date')
            ->schedule(new DateTimeImmutable('2020-01-02 09:00:00'))
            ->markSent();
        $this->entityManager()->flush();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign');

        self::assertSame(200, $client->getResponse()->getStatusCode());
        foreach ([
            [$draft, '—'],
            [$scheduled, '03/02/2030 10:30'],
            [$sent, $sent->sentAt?->format('d/m/Y H:i')],
        ] as [$campaign, $expectedDate]) {
            self::assertSame(
                $expectedDate,
                $crawler->filter('tr[data-id="'.$campaign->id.'"] td[data-column="sendDate"]')->text(),
            );
        }
    }

    public function testTheCampaignIndexSortsByTheDisplayedSendDate(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();
        $now = new DateTimeImmutable();
        $sent = $this->campaign($audience, 'Date sorting actual')
            ->schedule($now->modify('-2 days'))
            ->markSent();
        $later = $this->campaign($audience, 'Date sorting later')->schedule($now->modify('+1 day'));
        $earlier = $this->campaign($audience, 'Date sorting earlier')->schedule($now->modify('-1 day'));
        $sameDate = $this->campaign($audience, 'Date sorting same')->schedule($now->modify('-1 day'));
        $draft = $this->campaign($audience, 'Date sorting unknown');
        $this->campaign($audience, 'Another campaign');
        $this->entityManager()->flush();

        $ids = static fn (Campaign ...$campaigns): array => array_map(static fn (Campaign $campaign): string => (string) $campaign->id, $campaigns);
        $rows = static fn (Crawler $crawler): array => $crawler->filter('tbody tr[data-id]')->each(static fn (Crawler $row): ?string => $row->attr('data-id'));
        $ascending = $ids($sameDate, $earlier, $sent, $later, $draft);
        $descending = $ids($later, $sent, $sameDate, $earlier, $draft);

        $url = '/admin/newsletter/campaign';
        $search = ['query' => 'Date sorting'];
        $crawler = $client->request(Request::METHOD_GET, $url, $search);
        self::assertSame($ids($draft, $sameDate, $earlier, $later, $sent), $rows($crawler));

        foreach ([$descending, $ascending] as $expectedOrder) {
            $crawler = $client->click($crawler->filter('th[data-column="sendDate"] a')->link());

            self::assertResponseIsSuccessful();
            self::assertSame($expectedOrder, $rows($crawler));
        }

        $crawler = $client->request(Request::METHOD_GET, $url, $search + ['sort' => ['sendDate' => 'asc']]);
        self::assertResponseIsSuccessful();
        self::assertSame($ascending, $rows($crawler));
    }

    /**
     * The switch that sends without a way off the list exists at three levels,
     * and it is worth nothing on a form nobody can reach it from.
     */
    public function testTheTransactionalSwitchIsOnAllThreeForms(): void
    {
        $client = $this->loginUser();
        $this->seed();

        foreach (['audience', 'campaign', 'automation'] as $section) {
            $client->request(Request::METHOD_GET, '/admin/newsletter/'.$section.'/new');

            self::assertMatchesRegularExpression(
                '/name="[^"]*\[transactional\]"/',
                (string) $client->getResponse()->getContent(),
                $section.' form',
            );
        }
    }

    public function testTheCampaignFormOffersItsAudienceAndSegment(): void
    {
        $client = $this->loginUser();
        $this->seed();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/new');

        self::assertSame(200, $client->getResponse()->getStatusCode());
        $html = (string) $client->getResponse()->getContent();
        self::assertMatchesRegularExpression('/name="[^"]*\[subject\]"/', $html);
        self::assertMatchesRegularExpression('/name="[^"]*\[segmentAsJson\]"/', $html);
        self::assertMatchesRegularExpression('/name="[^"]*\[audience\]"/', $html);
        self::assertMatchesRegularExpression('/name="[^"]*\[translationsAsJson\]"/', $html);
        $writingFields = $crawler->filter('[name="Campaign[audience]"], [name="Campaign[subject]"], [name="Campaign[workingTitle]"], [name="Campaign[internalNotes]"]');
        self::assertSame(
            ['Campaign[audience]', 'Campaign[subject]', 'Campaign[workingTitle]', 'Campaign[internalNotes]'],
            $writingFields->each(static fn (Crawler $field): ?string => $field->attr('name')),
        );
        foreach (['subject', 'workingTitle', 'internalNotes'] as $field) {
            self::assertSelectorExists('[name="Campaign['.$field.']"]:not([required])');
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function audienceSelectors(): iterable
    {
        yield 'campaign' => ['/admin/newsletter/campaign/new', 'Campaign[audience]'];
        yield 'automation' => ['/admin/newsletter/automation/new', 'Automation[audience]'];
        yield 'statistics' => ['/admin/newsletter/statistics', 'audience'];
    }

    #[DataProvider('audienceSelectors')]
    public function testAudienceChoicesIdentifyTheBrandAndHost(string $url, string $field): void
    {
        $client = $this->loginUser();
        $french = $this->createAudience('Newsletter');
        $french->fromName = 'Grand Angle';
        $french->mainHost = 'www.grandangle.fr';

        $german = $this->createAudience('Newsletter');
        $german->fromName = 'Grand Angle';
        $german->mainHost = 'grandangle.de';

        $kelifos = $this->createAudience('Newsletter');
        $kelifos->fromName = 'Kelifos';
        $kelifos->mainHost = 'www.kelifos.travel';
        $this->entityManager()->flush();

        $crawler = $client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        foreach ([$french, $german, $kelifos] as $audience) {
            self::assertSame(
                $audience->fromName.' · Newsletter ('.$audience->mainHost.')',
                $crawler->filter('select[name="'.$field.'"] option[value="'.$audience->id.'"]')->text(),
            );
        }
    }

    public function testContactEditAudienceChoicesIdentifyTheBrandAndHost(): void
    {
        $client = $this->loginUser();
        $french = $this->createAudience('Newsletter');
        $french->fromName = 'Grand Angle';
        $french->mainHost = 'www.grandangle.fr';

        $contact = $this->phoneContact($french);

        $german = $this->createAudience('Newsletter');
        $german->fromName = 'Grand Angle';
        $german->mainHost = 'grandangle.de';

        $kelifos = $this->createAudience('Newsletter');
        $kelifos->fromName = 'Kelifos';
        $kelifos->mainHost = 'www.kelifos.travel';
        $this->entityManager()->flush();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/contact/'.$contact->id.'/edit');
        self::assertResponseIsSuccessful();
        foreach ([$french, $german, $kelifos] as $audience) {
            self::assertSame(
                $audience->fromName.' · Newsletter ('.$audience->mainHost.')',
                $crawler->filter('select[name="Contact[audience]"] option[value="'.$audience->id.'"]')->text(),
            );
        }
    }

    public function testACampaignChoosesItsOwnDesignAndCanReturnToTheAudienceDefault(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();
        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/new');
        self::assertStringContainsString('Write the newsletter', $crawler->filter('.form-fieldset')->first()->text());
        self::assertStringContainsString('Design and sender', $crawler->filter('.form-fieldset')->eq(1)->text());
        foreach (['pushword', 'pushword_letter', 'pushword_bulletin'] as $preset) {
            self::assertCount(1, $crawler->filter('select[name="Campaign[emailLayout]"] option[value="twig:'.$preset.'"]'));
        }

        $form = $crawler->filter('form[name="Campaign"]')->form();
        $form['Campaign[subject]'] = 'Own email design';
        $form['Campaign[audience]'] = (string) $audience->id;
        $form['Campaign[emailLayout]'] = 'twig:pushword_letter';
        $client->submit($form);
        self::assertResponseRedirects();
        $campaign = $this->entityManager()->getRepository(Campaign::class)->findOneBy(['subject' => 'Own email design']);
        self::assertInstanceOf(Campaign::class, $campaign);
        $id = $campaign->id;
        self::assertSame('twig:pushword_letter', $campaign->emailLayout);
        $storedAudience = $this->entityManager()->find(Audience::class, $audience->id);
        self::assertInstanceOf(Audience::class, $storedAudience);
        self::assertSame('simple', $storedAudience->emailLayout);

        $url = '/admin/newsletter/campaign/'.$id.'/edit';
        $crawler = $client->request(Request::METHOD_GET, $url);
        self::assertCount(1, $crawler->filter('select[name="Campaign[emailLayout]"] option[value="twig:pushword_letter"][selected]'));
        $form = $crawler->filter('form[name="Campaign"]')->form();
        $values = $form->getPhpValues();
        self::assertIsArray($values['Campaign']);
        $values['Campaign']['emailLayout'] = 'twig:unregistered';
        $client->request(Request::METHOD_POST, $url, $values);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->entityManager()->clear();
        $stored = $this->entityManager()->find(Campaign::class, $id);
        self::assertInstanceOf(Campaign::class, $stored);
        self::assertSame('twig:pushword_letter', $stored->emailLayout);

        $crawler = $client->request(Request::METHOD_GET, $url);
        $form = $crawler->filter('form[name="Campaign"]')->form();
        $form['Campaign[emailLayout]'] = '';
        $client->submit($form);
        self::assertResponseRedirects();
        $this->entityManager()->clear();
        $stored = $this->entityManager()->find(Campaign::class, $id);
        self::assertInstanceOf(Campaign::class, $stored);
        self::assertNull($stored->emailLayout);
    }

    public function testTheCampaignShowsTheInheritedReplyAddressAndCanReplaceIt(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();
        $audience->replyTo = 'audience@example.tld';

        $campaign = $this->campaign($audience, 'Reply address');
        $this->entityManager()->flush();
        $id = $campaign->id;
        $url = '/admin/newsletter/campaign/'.$id;

        $crawler = $client->request(Request::METHOD_GET, $url.'/edit');
        $field = $crawler->filter('input[type="email"][name="Campaign[replyTo]"]:not([required])');
        self::assertSame('audience@example.tld', $field->attr('placeholder'));
        self::assertSame('', $field->attr('value') ?? '');
        $form = $crawler->filter('form[name="Campaign"]')->form();

        $form['Campaign[replyTo]'] = 'not an address';
        $client->submit($form);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $form['Campaign[replyTo]'] = 'Campaign@Example.tld';
        $client->submit($form);
        self::assertResponseRedirects();
        $crawler = $client->request(Request::METHOD_GET, $url.'/edit');
        $field = $crawler->filter('input[name="Campaign[replyTo]"]');
        self::assertSame('campaign@example.tld', $field->attr('value'));
        self::assertSame('audience@example.tld', $field->attr('placeholder'));
        $client->request(Request::METHOD_GET, $url);
        self::assertSelectorTextSame('[data-campaign-reply-to] dd', 'campaign@example.tld');

        $form = $crawler->filter('form[name="Campaign"]')->form();
        $form['Campaign[replyTo]'] = '';
        $client->submit($form);
        self::assertResponseRedirects();
        $this->entityManager()->clear();
        $stored = $this->entityManager()->find(Campaign::class, $id);
        self::assertInstanceOf(Campaign::class, $stored);
        self::assertNull($stored->replyTo);
        $client->request(Request::METHOD_GET, $url);
        self::assertSelectorTextSame('[data-campaign-reply-to] dd', 'audience@example.tld');

        $stored = $this->entityManager()->find(Campaign::class, $id);
        self::assertInstanceOf(Campaign::class, $stored);
        $stored->senderProfile = 'editorial';
        $stored->schedule(new DateTimeImmutable('+1 day'));
        $this->entityManager()->flush();
        $client->request(Request::METHOD_GET, $url.'/edit');
        self::assertSelectorExists('input[name="Campaign[replyTo]"][disabled][placeholder="editor@localhost.dev"]');
    }

    public function testARemovedSenderProfileLeavesTheReplyAddressEditable(): void
    {
        $client = $this->loginUser();
        $campaign = $this->campaign($this->seed(), 'Removed profile');
        $campaign->senderProfile = 'removed';
        $this->entityManager()->flush();
        $url = '/admin/newsletter/campaign/'.$campaign->id;

        $crawler = $client->request(Request::METHOD_GET, $url.'/edit');
        self::assertResponseIsSuccessful();
        self::assertSame('', $crawler->filter('input[name="Campaign[replyTo]"]:not([disabled])')->attr('placeholder') ?? '');
        $client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-campaign-reply-to]');
    }

    public function testTheCampaignTestActionUsesTheSavedCampaignDesign(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();
        $audience->headerMarkdown = 'Audience-only heading';

        $campaign = $this->campaign($audience, 'Preset test email');
        $campaign->emailLayout = 'twig:pushword';
        $campaign->replyTo = 'campaign@example.tld';
        $this->entityManager()->flush();
        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/'.$campaign->id.'/send-test');
        $form = $crawler->filter('form[method="post"]')->form();
        $form['emails'] = 'test@example.tld';
        $client->submit($form);
        self::assertResponseRedirects();
        self::assertEmailCount(1);
        $message = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $message);
        self::assertSame('campaign@example.tld', $message->getReplyTo()[0]->getAddress());
        $html = $message->getHtmlBody();
        self::assertIsString($html);
        self::assertStringContainsString('Pushword', $html);
        self::assertStringNotContainsString('Audience-only heading', $html);
    }

    /** The per-locale bodies edit the way the segment does: JSON, validated before it is stored. */
    public function testACampaignIsWrittenInSeveralLanguages(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/new');
        $form = $crawler->filter('form[name="Campaign"]')->form();
        $form['Campaign[subject]'] = 'Translated';
        $form['Campaign[audience]'] = (string) $audience->id;
        $form['Campaign[translationsAsJson]'] = '{"DE": {"subject": "Hallo", "bodyMarkdown": "Lies das."}}';
        $client->submit($form);

        $campaign = $this->entityManager()->getRepository(Campaign::class)->findOneBy(['subject' => 'Translated']);
        self::assertInstanceOf(Campaign::class, $campaign);
        self::assertSame(['de' => ['subject' => 'Hallo', 'bodyMarkdown' => 'Lies das.']], $campaign->translations);
        self::assertSame('Hallo', $campaign->contentFor('de-CH')['subject']);
    }

    /** Clearing the field takes the translations back, rather than leaving the last ones. */
    public function testEmptyingTheTranslationsClearsThem(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $campaign = $this->campaign($audience, 'Was translated');
        $campaign->translations = ['de' => ['subject' => 'Hallo']];
        $this->entityManager()->flush();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/'.$campaign->id.'/edit');
        $form = $crawler->filter('form[name="Campaign"]')->form();
        $form['Campaign[translationsAsJson]'] = '';
        $client->submit($form);

        $stored = $this->entityManager()->getRepository(Campaign::class)->findOneBy(['subject' => 'Was translated']);
        self::assertInstanceOf(Campaign::class, $stored);
        self::assertSame([], $stored->translations);
    }

    /** Malformed translations come back as a form error, never as a 500 or an empty mail. */
    public function testMalformedTranslationsAreAFormError(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/new');
        $form = $crawler->filter('form[name="Campaign"]')->form();
        $form['Campaign[subject]'] = 'Broken translations';
        $form['Campaign[audience]'] = (string) $audience->id;
        $form['Campaign[translationsAsJson]'] = '{"de": "Hallo"}';
        $client->submit($form);

        self::assertSame(422, $client->getResponse()->getStatusCode());
        self::assertNull($this->entityManager()->getRepository(Campaign::class)->findOneBy(['subject' => 'Broken translations']));
    }

    /** A malformed segment must come back as a form error, never as a 500. */
    public function testAMalformedSegmentIsAFormError(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/new');
        $form = $crawler->filter('form[name="Campaign"]')->form();
        $form['Campaign[subject]'] = 'Broken segment';
        $form['Campaign[audience]'] = (string) $audience->id;
        $form['Campaign[segmentAsJson]'] = '[{"field":"nope","op":"=","value":"x"}]';
        $client->submit($form);

        self::assertSame(422, $client->getResponse()->getStatusCode());
        self::assertStringContainsString('there is no “nope” field', (string) $client->getResponse()->getContent());
    }

    public function testAValidCampaignIsCreatedWithItsSegment(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/new');
        $form = $crawler->filter('form[name="Campaign"]')->form();
        $form['Campaign[subject]'] = 'Good segment';
        $form['Campaign[audience]'] = (string) $audience->id;
        $form['Campaign[segmentAsJson]'] = '[{"field":"tag","op":"has","value":"Hiking"}]';
        $client->submit($form);

        $campaign = $this->entityManager()->getRepository(Campaign::class)->findOneBy(['subject' => 'Good segment']);
        self::assertInstanceOf(Campaign::class, $campaign);
        self::assertSame([['field' => 'tag', 'op' => 'has', 'value' => 'Hiking']], $campaign->segment);
    }

    /** The counters say how many; the ledger says which, and why a mail did not leave. */
    public function testTheLedgerListsWhoTheNewsletterWentTo(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $campaign = $this->campaign($audience, 'Ledger');
        $this->recipient($campaign, 'sent@example.tld')->markSent();
        $this->recipient($campaign, 'failed@example.tld')->markFailed('Mailbox unavailable');
        $campaign->markSending(2);
        $this->entityManager()->flush();

        $client->request(Request::METHOD_GET, $this->ledgerUrl($client, $campaign));

        self::assertSame(200, $client->getResponse()->getStatusCode());
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('sent@example.tld', $html);
        self::assertStringContainsString('failed@example.tld', $html);
        // Why it failed is only ever legible here: `failedCount` sums the rows
        // and loses the transport's answer.
        self::assertStringContainsString('Mailbox unavailable', $html);
    }

    public function testCampaignCanBePausedFromStatisticsEditedAndResumedFromReview(): void
    {
        $client = $this->loginUser();
        $campaign = $this->campaign($this->seed(), 'Before correction');
        $this->recipient($campaign, 'waiting@example.tld');
        $campaign->markSending(1);
        $this->entityManager()->flush();
        $id = $campaign->id;
        $review = '/admin/newsletter/campaign/'.$id;

        $client->request('GET', $review);
        self::assertSelectorExists('form[action$="/pause"]');
        self::assertSelectorNotExists('form[action$="/resume"]');
        $client->request('GET', $review.'/pause');
        self::assertContains($client->getResponse()->getStatusCode(), [Response::HTTP_NOT_FOUND, Response::HTTP_METHOD_NOT_ALLOWED]);
        $client->request('POST', $review.'/pause', ['_token' => 'invalid']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $lock = self::getContainer()->get(LockFactory::class)->createLock(CampaignSender::TICK_LOCK);
        self::assertTrue($lock->acquire());

        try {
            $client->request('GET', '/admin/newsletter/statistics/campaign/'.$id);
            $client->submitForm('Pause sending');
            $client->followRedirect();
            self::assertAnySelectorTextContains('.alert-warning', 'A delivery run is in progress.');
            self::assertSelectorExists('form[action$="/pause"]');
        } finally {
            $lock->release();
        }

        $client->request('GET', '/admin/newsletter/statistics/campaign/'.$id);
        $client->submitForm('Pause sending');
        self::assertResponseRedirects($review, Response::HTTP_SEE_OTHER);
        $client->followRedirect();
        self::assertSelectorExists('[data-campaign-paused]');
        self::assertSelectorNotExists('form[action$="/pause"]');

        $client->request('GET', $review.'/resume');
        self::assertContains($client->getResponse()->getStatusCode(), [Response::HTTP_NOT_FOUND, Response::HTTP_METHOD_NOT_ALLOWED]);

        $crawler = $client->request('GET', $review.'/edit');
        self::assertSelectorExists('select[name="Campaign[audience]"][disabled]');
        self::assertSelectorExists('input[name="Campaign[slug]"][disabled]');
        $form = $crawler->selectButton('Save changes')->form();
        $form['Campaign[subject]'] = 'Corrected subject';
        $form['Campaign[emailLayout]'] = 'framed';
        $client->submit($form);
        self::assertResponseRedirects();

        $client->request('GET', $review);
        $client->submitForm('Resume sending');
        self::assertResponseRedirects($review, Response::HTTP_SEE_OTHER);
        $client->followRedirect();
        self::assertSelectorNotExists('[data-campaign-paused]');
        $this->entityManager()->clear();
        $saved = $this->entityManager()->find(Campaign::class, $id);
        self::assertInstanceOf(Campaign::class, $saved);
        self::assertSame(CampaignStatus::Sending, $saved->status);
        self::assertSame('Corrected subject', $saved->subject);
        self::assertSame('framed', $saved->emailLayout);
        self::assertSame(1, $saved->recipientCount);
    }

    /** One campaign's rows, not every campaign's — the link carries the filter. */
    public function testTheLedgerLinkNarrowsToOneCampaign(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $campaign = $this->campaign($audience, 'Mine');
        $this->recipient($campaign, 'mine@example.tld')->markSent();
        $campaign->markSending(1);

        $other = $this->campaign($audience, 'Someone else');
        $this->recipient($other, 'theirs@example.tld')->markSent();
        $other->markSending(1);
        $this->entityManager()->flush();

        $client->request(Request::METHOD_GET, $this->ledgerUrl($client, $campaign));

        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('mine@example.tld', $html);
        self::assertStringNotContainsString('theirs@example.tld', $html);
    }

    /**
     * "Which ones failed" is the question the ledger exists to answer, and the
     * state filter is the only thing that answers it — a filter whose choices go
     * missing throws at render time rather than degrading.
     */
    public function testTheLedgerNarrowsToOneState(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $campaign = $this->campaign($audience, 'Mixed states');
        $this->recipient($campaign, 'delivered@example.tld')->markSent();
        $this->recipient($campaign, 'refused@example.tld')->markFailed('550 user unknown');
        $campaign->markSending(2);
        $this->entityManager()->flush();

        $client->request(Request::METHOD_GET, $this->ledgerUrl($client, $campaign).'&'.http_build_query([
            'filters' => ['state' => ['comparison' => '=', 'value' => 'failed']],
        ]));

        self::assertSame(200, $client->getResponse()->getStatusCode());
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('refused@example.tld', $html);
        self::assertStringNotContainsString('delivered@example.tld', $html);
    }

    /** Searching the ledger reads through to the contact, which is a join and not a column. */
    public function testTheLedgerIsSearchedByAddress(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $campaign = $this->campaign($audience, 'Searchable');
        $this->recipient($campaign, 'needle@example.tld')->markSent();
        $this->recipient($campaign, 'haystack@example.tld')->markSent();
        $campaign->markSending(2);
        $this->entityManager()->flush();

        $client->request(Request::METHOD_GET, $this->ledgerUrl($client, $campaign).'&'.http_build_query(['query' => 'needle@example.tld']));

        self::assertSame(200, $client->getResponse()->getStatusCode());
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('needle@example.tld', $html);
        self::assertStringNotContainsString('haystack@example.tld', $html);
    }

    /** A campaign nobody has been armed for has no rows to open. */
    public function testADraftCampaignOffersNoLedger(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $campaign = $this->campaign($audience, 'Still a draft');
        $this->entityManager()->flush();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/'.$campaign->id);

        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter('a[href*="campaign-recipient"]'));
    }

    public function testSavingAnIncompleteIdeaAndSendingWithOneDate(): void
    {
        $client = $this->loginUser();
        $crawler = $client->request('GET', '/admin/newsletter/campaign/new');
        $form = $crawler->filter('form[name="Campaign"]')->form();
        $form['Campaign[workingTitle]'] = 'Incomplete calendar idea';
        $form['Campaign[editorialStage]'] = 'review';
        $form['Campaign[scheduledAt]'] = '2030-06-01T09:30';
        $client->submit($form);
        self::assertResponseRedirects();
        $campaign = $this->entityManager()->getRepository(Campaign::class)->findOneBy(['workingTitle' => 'Incomplete calendar idea']);
        self::assertInstanceOf(Campaign::class, $campaign);
        $id = $campaign->id;

        try {
            self::assertNull($campaign->audience);
            self::assertSame('', $campaign->subject);
            self::assertTrue($campaign->isDraft());
            $client->request('POST', '/admin/newsletter/campaign/'.$id.'/send', ['_token' => $this->adminActionToken('send', (int) $id)]);
            self::assertResponseRedirects();
            $this->entityManager()->clear();
            $campaign = $this->entityManager()->find(Campaign::class, $id);
            self::assertInstanceOf(Campaign::class, $campaign);
            self::assertTrue($campaign->isDraft());
            self::assertSame(0, $campaign->recipientCount);
            $campaign->audience = $this->seed();
            $campaign->subject = 'Complete subject';
            $campaign->bodyMarkdown = 'Complete message';
            $this->entityManager()->flush();
            $client->request('POST', '/admin/newsletter/campaign/'.$id.'/send', ['_token' => $this->adminActionToken('send', (int) $id)]);
            $this->entityManager()->clear();
            $campaign = $this->entityManager()->find(Campaign::class, $id);
            self::assertInstanceOf(Campaign::class, $campaign);
            self::assertTrue($campaign->isScheduled());
            self::assertSame(0, $campaign->recipientCount);
            $crawler = $client->request('GET', '/admin/newsletter/campaign/'.$id.'/edit');
            self::assertSelectorExists('[name="Campaign[scheduledAt]"][disabled]');
            self::assertSelectorExists('[name="Campaign[editorialStage]"][disabled]');
        } finally {
            $this->entityManager()->getConnection()->delete('newsletter_campaign', ['id' => $id]);
        }
    }

    public function testCampaignMutationsRequirePostAndAValidToken(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();
        $campaign = $this->campaign($audience, 'Protected mutation');
        $this->entityManager()->flush();
        $id = (int) $campaign->id;
        $url = '/admin/newsletter/campaign/'.$id.'/schedule';
        $token = $this->adminActionToken('schedule', $id);

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/'.$id);
        self::assertCount(0, $crawler->filter('form[method="post"][action*="/schedule"]'));
        self::assertCount(1, $crawler->filter('form[method="post"][action*="/send"]'));

        $client->request(Request::METHOD_GET, $url);
        self::assertContains($client->getResponse()->getStatusCode(), [Response::HTTP_NOT_FOUND, Response::HTTP_METHOD_NOT_ALLOWED]);

        $client->request(Request::METHOD_POST, $url, ['_token' => 'invalid']);
        self::assertSame(Response::HTTP_FORBIDDEN, $client->getResponse()->getStatusCode());

        $client->request(Request::METHOD_POST, $url, [
            '_token' => $token,
        ]);
        self::assertTrue($client->getResponse()->isRedirect());
    }

    /** A row records a send that happened: editing it would make the ledger lie. */
    public function testTheLedgerIsReadOnly(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $campaign = $this->campaign($audience, 'Read only');
        $recipient = $this->recipient($campaign, 'row@example.tld');
        $recipient->markSent();

        $campaign->markSending(1);
        $this->entityManager()->flush();

        foreach ([
            [Request::METHOD_GET, '/admin/newsletter/campaign-recipient/new'],
            [Request::METHOD_GET, '/admin/newsletter/campaign-recipient/'.$recipient->id.'/edit'],
            [Request::METHOD_POST, '/admin/newsletter/campaign-recipient/'.$recipient->id.'/delete'],
        ] as [$method, $url]) {
            $client->request($method, $url);
            self::assertSame(403, $client->getResponse()->getStatusCode(), $method.' '.$url);
        }
    }

    public function testARecipientDetailShowsTheWholeDeliveryError(): void
    {
        $client = $this->loginUser();
        $campaign = $this->campaign($this->seed(), 'Failed delivery');
        $error = str_repeat('Transport diagnostic. ', 10).'Complete error ends here.';
        $recipient = $this->recipient($campaign, 'failed-detail@example.tld')->markFailed($error);
        $this->entityManager()->flush();
        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign-recipient');
        $client->click($crawler->filter('tr[data-id="'.$recipient->id.'"] a.action-detail')->link());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($error, $client->getCrawler()->filter('article')->text());
    }

    /** Same guarantee for the page grammar, which the source picks: a bad rule is a form error, never a 500. */
    public function testAMalformedPageRuleIsAFormError(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/automation/new');
        $form = $crawler->filter('form[name="Automation"]')->form();
        $form['Automation[name]'] = 'Broken rule';
        $form['Automation[audience]'] = (string) $audience->id;
        $form['Automation[source]'] = 'page';
        // A contact field: `tag` reads the same on both sides, `confirmedAt` belongs to one.
        $form['Automation[triggerWhenAsJson]'] = '[{"field":"confirmedAt","op":"olderThan","value":"7d"}]';
        $client->submit($form);

        self::assertSame(422, $client->getResponse()->getStatusCode());
        // Named, not merely refused: the two vocabularies overlap enough that
        // "unknown field" would leave the editor guessing which side they wrote.
        self::assertStringContainsString('filters a contact, not a page', (string) $client->getResponse()->getContent());
    }

    /** A rule you cannot count is one you will not switch on. */
    public function testTheTriggerPreviewReportsBothSidesOfTheRule(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $automation = new Automation();
        $automation->audience = $audience;
        $automation->name = 'Preview me';
        $automation->source = 'page';
        $automation->hosts = ['localhost.dev'];
        $automation->triggerWhen = [['field' => 'slug', 'op' => 'startsWith', 'value' => 'nothing-matches-this/']];
        $this->entityManager()->persist($automation);
        $this->entityManager()->flush();

        $client->request(Request::METHOD_GET, '/admin/newsletter/automation/'.$automation->id.'/preview-trigger');
        $client->followRedirect();

        self::assertStringContainsString('No event is waiting.', (string) $client->getResponse()->getContent());
    }

    /**
     * The builder grows over the textarea, so what the form has to carry is the
     * side the rule is written on and where to ask about it. A wrongly-named
     * attribute renders and does nothing.
     */
    public function testTheAutomationFormWiresEveryRuleToTheBuilder(): void
    {
        $client = $this->loginUser();
        $this->seed();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/automation/new');

        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertCount(1, $crawler->filter('textarea[name="Automation[triggerWhenAsJson]"][data-pw-criteria="trigger"]'));
        self::assertCount(2, $crawler->filter('textarea[data-pw-criteria="contact"]'));
        self::assertCount(3, $crawler->filter('textarea[data-pw-criteria-vocabulary][data-pw-criteria-preview]'));
    }

    /** The editor offers what the picked source speaks, and nothing else. */
    public function testTheVocabularyFollowsTheSource(): void
    {
        $client = $this->loginUser();
        $this->seed();

        $page = $this->vocabulary($client, 'trigger', 'page');
        $pageFields = $this->subArray($page, 'fields');
        self::assertArrayHasKey('template', $pageFields);
        self::assertArrayHasKey('prop.', $pageFields);
        self::assertArrayNotHasKey('confirmedAt', $pageFields);
        // A page rule may be written as a pages_list search, and the editor has
        // to say so rather than let it look like malformed JSON.
        self::assertTrue($page['acceptsSearch']);

        $contact = $this->vocabulary($client, 'contact', '');
        $contactFields = $this->subArray($contact, 'fields');
        self::assertArrayHasKey('confirmedAt', $contactFields);
        self::assertArrayNotHasKey('template', $contactFields);
        self::assertFalse($contact['acceptsSearch']);
    }

    /**
     * An amount and a unit, not "7d" from memory; and no value box at all for
     * the operators that carry none.
     */
    public function testTheVocabularyMarksWhatAnOperatorTakes(): void
    {
        $client = $this->loginUser();
        $this->seed();

        $fields = $this->subArray($this->vocabulary($client, 'contact', ''), 'fields');

        self::assertContains(
            ['name' => 'olderThan', 'label' => 'goes back more than', 'valueless' => false, 'duration' => true],
            $this->subArray($this->subArray($fields, 'createdAt'), 'operators'),
        );
        self::assertContains(
            ['name' => 'isSet', 'label' => 'has a value', 'valueless' => true, 'duration' => false],
            $this->subArray($this->subArray($fields, 'prop.'), 'operators'),
        );
    }

    /**
     * A rule is picked from what the site holds rather than remembered — the
     * tags carried, the slugs that already name a section.
     */
    public function testTheVocabularyOffersWhatTheSiteAlreadyHas(): void
    {
        $client = $this->loginUser();
        $this->seed();

        $contactFields = $this->subArray($this->vocabulary($client, 'contact', ''), 'fields');
        self::assertContains('Hiking', $this->subArray($this->subArray($contactFields, 'tag'), 'suggestions'));

        // `parent` and `ancestor` take a slug that has pages under it, which is
        // the only set of slugs short enough to offer. The section is created
        // here rather than read off the fixtures: what the fixture tree looks
        // like by the time this runs is up to every other test in the worker,
        // and one of them reparents the demo pages.
        $section = $this->seedSection();

        $pageFields = $this->subArray($this->vocabulary($client, 'trigger', 'page'), 'fields');
        self::assertContains($section, $this->subArray($this->subArray($pageFields, 'ancestor'), 'suggestions'));
    }

    public function testAnUnknownSourceHasNoVocabulary(): void
    {
        $client = $this->loginUser();
        $this->seed();

        $client->request(Request::METHOD_GET, '/admin/newsletter/criteria/vocabulary?side=trigger&source=nope');

        self::assertSame(400, $client->getResponse()->getStatusCode());
        self::assertStringContainsString('No trigger is named', (string) $client->getResponse()->getContent());
    }

    /** Neither side named means no language to read the rule in, and no guess. */
    public function testAnUnknownSideHasNoVocabulary(): void
    {
        $client = $this->loginUser();
        $this->seed();

        $client->request(Request::METHOD_GET, '/admin/newsletter/criteria/vocabulary?side=whatever');

        self::assertSame(400, $client->getResponse()->getStatusCode());
        self::assertStringContainsString('Unknown criteria side', (string) $client->getResponse()->getContent());
    }

    /** Counting a rule is asking a question, so it must not answer by storing it. */
    public function testThePreviewCountsAnUnsavedRuleWithoutStoringIt(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $automation = new Automation();
        $automation->audience = $audience;
        $automation->name = 'Count me';
        $automation->source = 'page';
        $automation->triggerWhen = [['field' => 'slug', 'op' => 'startsWith', 'value' => 'stored/']];
        $this->entityManager()->persist($automation);
        $this->entityManager()->flush();
        $automationId = $automation->id;

        $preview = $this->preview($client, [
            'side' => 'trigger',
            'source' => 'page',
            'automation' => $automationId,
            'hosts' => ['localhost.dev'],
            'rule' => '[{"field":"slug","op":"startsWith","value":"previewed-only/"}]',
            'sinceAll' => true,
        ]);

        self::assertIsInt($preview['count']);

        $stored = $this->entityManager()->getRepository(Automation::class)->find($automationId);
        self::assertInstanceOf(Automation::class, $stored);
        self::assertSame([['field' => 'slug', 'op' => 'startsWith', 'value' => 'stored/']], $stored->triggerWhen);
    }

    /**
     * A fresh automation counts zero by construction — its start date is its
     * creation, and nothing has happened since. Lifting it is what answers
     * "would this rule ever catch anything" while the rule is being written.
     */
    public function testTheStartDateGuardCanBeLiftedForTheCount(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $automation = new Automation();
        $automation->audience = $audience;
        $automation->name = 'Since me';
        $automation->source = 'page';
        $this->entityManager()->persist($automation);
        $this->entityManager()->flush();

        $payload = [
            'side' => 'trigger',
            'source' => 'page',
            'automation' => $automation->id,
            'rule' => '[{"field":"slug","op":"startsWith","value":"kitchen"}]',
        ];

        self::assertSame(0, $this->preview($client, $payload)['count'], 'nothing has been published since it was created');
        self::assertGreaterThan(0, $this->preview($client, [...$payload, 'sinceAll' => true])['count']);
    }

    /** The other side of the rule: who a broadcast would reach, as it is typed. */
    public function testThePreviewCountsTheContactsASegmentReaches(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $preview = $this->preview($client, [
            'side' => 'contact',
            'audience' => $audience->id,
            'rule' => '[{"field":"tag","op":"has","value":"Hiking"}]',
        ]);

        self::assertSame(1, $preview['count']);
        self::assertSame(['admin-contact@example.tld'], $preview['samples']);
    }

    /** A trigger rule cannot be counted before there is an automation to scope it. */
    public function testThePreviewSaysWhenThereIsNothingToCountAgainstYet(): void
    {
        $client = $this->loginUser();
        $this->seed();

        $preview = $this->preview($client, ['side' => 'trigger', 'source' => 'page', 'rule' => '']);

        self::assertNull($preview['count']);
        self::assertTrue($preview['saveFirst']);

        // The same on the contact side, where a count is over one audience and
        // no audience is picked yet.
        $noAudience = $this->preview($client, ['side' => 'contact', 'rule' => '']);
        self::assertNull($noAudience['count']);
        self::assertTrue($noAudience['needsAudience']);
    }

    /** While typing, a broken rule is an answer — the one the save would give. */
    public function testAMalformedRuleIsPreviewedAsTheMessageTheValidatorWouldGive(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $preview = $this->preview($client, [
            'side' => 'contact',
            'audience' => $audience->id,
            'rule' => '[{"field":"nope","op":"=","value":"x"}]',
        ]);

        $error = $preview['error'] ?? null;
        self::assertIsString($error);
        self::assertStringContainsString('there is no “nope” field', $error);
    }

    /** Contacts are only ever created by an opt-in, never by hand in the admin. */
    public function testContactsCannotBeCreatedByHand(): void
    {
        $client = $this->loginUser();
        $this->seed();

        $client->request(Request::METHOD_GET, '/admin/newsletter/contact/new');

        self::assertNotSame(200, $client->getResponse()->getStatusCode());
    }

    /** The opt-in an admin can defend: it records who opened it, and the address is subscribed at once. */
    public function testAnAdminOptsInAContactByHand(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/contact/opt-in');
        self::assertSame(200, $client->getResponse()->getStatusCode());

        $form = $crawler->filter('form[method=post]')->form();
        $form['audience'] = (string) $audience->id;
        $form['email'] = 'by-hand@example.tld';
        $form['name'] = 'By Hand';
        $client->submit($form, ['alreadyConsented' => '1']);

        $contact = $this->entityManager()->getRepository(Contact::class)
            ->findOneBy(['audience' => $audience, 'email' => 'by-hand@example.tld']);

        self::assertInstanceOf(Contact::class, $contact);
        self::assertTrue($contact->isSubscribed());
        self::assertStringStartsWith('admin:', (string) $contact->source);
    }

    /** The pages the custom actions render extend the dashboard layout, so a super admin browsing as an editor keeps the way back. */
    public function testTheCustomActionPagesShowTheImpersonationBanner(): void
    {
        $client = $this->loginUser();
        $campaign = $this->campaign($this->seed(), 'Impersonated test send');
        $this->entityManager()->flush();

        /** @var class-string<User> $userClass */
        $userClass = $client->getContainer()->getParameter('pw.entity_user');
        $editor = new $userClass();
        $editor->email = 'newsletter-editor-'.uniqid().'@example.tld';
        $editor->setRoles(['ROLE_EDITOR']);
        $this->entityManager()->persist($editor);
        $this->entityManager()->flush();

        $crawler = $client->request(Request::METHOD_GET, '/admin/user');
        $form = $crawler->filter('input[name="_switch_user"][value="'.$editor->email.'"]')->ancestors()->filter('form')->first()->form();
        $client->submit($form);
        self::assertResponseRedirects('/admin');

        $client->request(Request::METHOD_GET, '/admin/newsletter/contact/opt-in');
        self::assertSelectorExists('form[method=post] [name=audience]');
        self::assertSelectorTextContains('.pw-impersonation-banner', $editor->email);

        $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/'.$campaign->id.'/send-test');
        self::assertSelectorTextContains('h1', 'Impersonated test send');
        self::assertSelectorTextContains('.pw-impersonation-banner', $editor->email);
    }

    /**
     * The consent history, on the screen an opt-in is defended from. Both acts
     * name the editor who performed them, and neither carries the editor's own
     * IP — it would read as the contact's.
     */
    public function testTheConsentHistoryIsShownOnTheContactPage(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/contact/opt-in');
        $form = $crawler->filter('form[method=post]')->form();
        $form['audience'] = (string) $audience->id;
        $form['email'] = 'ledger@example.tld';
        $client->submit($form, ['alreadyConsented' => '1']);

        $contact = $this->entityManager()->getRepository(Contact::class)
            ->findOneBy(['audience' => $audience, 'email' => 'ledger@example.tld']);
        self::assertInstanceOf(Contact::class, $contact);

        $client->request(Request::METHOD_POST, '/admin/newsletter/contact/'.$contact->id.'/unsubscribe', [
            '_token' => $this->adminActionToken('unsubscribe', (int) $contact->id),
        ]);

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/contact/'.$contact->id);
        $table = $crawler->filter('table[aria-labelledby="contact-events-title"]');
        $columns = ['When', 'What', 'Source', 'Host', 'IP'];

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h2#contact-events-title', 'Consent history');
        self::assertCount(2, $table->filter('tbody tr'));
        self::assertSame(
            $columns,
            $table->filter('th[scope="col"]')->each(static fn (Crawler $cell): string => $cell->text()),
        );
        self::assertSame(
            $columns,
            $table->filter('tbody tr')->first()->filter('td')->each(static fn (Crawler $cell): ?string => $cell->attr('data-label')),
        );
        $history = $table->text();
        self::assertStringContainsString('Opted in', $history);
        self::assertStringContainsString('Unsubscribed', $history);
        self::assertSame(2, substr_count($history, 'admin:'));
        self::assertStringNotContainsString('127.0.0.1', $history);
    }

    /** The same address on a second list is a second subscription, not the first one moved. */
    public function testTheSameAddressJoinsASecondListAndBothShowOnTheEditPage(): void
    {
        $client = $this->loginUser();
        $first = $this->seed();
        $second = $this->createAudience('Second list');

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/contact/opt-in');
        $form = $crawler->filter('form[method=post]')->form();
        $form['audience'] = (string) $second->id;
        $form['email'] = 'admin-contact@example.tld';
        $client->submit($form, ['alreadyConsented' => '1']);

        $contacts = $this->entityManager()->getRepository(Contact::class)
            ->findBy(['email' => 'admin-contact@example.tld']);
        self::assertCount(2, $contacts);

        $onFirstList = $this->entityManager()->getRepository(Contact::class)
            ->findOneBy(['audience' => $first, 'email' => 'admin-contact@example.tld']);
        $onSecondList = $this->entityManager()->getRepository(Contact::class)
            ->findOneBy(['audience' => $second, 'email' => 'admin-contact@example.tld']);
        self::assertInstanceOf(Contact::class, $onFirstList);
        self::assertInstanceOf(Contact::class, $onSecondList);

        // Editing one subscription must show the other, and link to it — the
        // audience select alone would list every audience whether joined or not.
        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/contact/'.$onFirstList->id.'/edit');
        $table = $crawler->filter('table[aria-labelledby="contact-subscriptions-title"]');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h2#contact-subscriptions-title', 'Subscriptions');
        self::assertStringContainsString($first->name, $table->filter('tr[aria-current="true"]')->text());
        self::assertCount(1, $table->filter('a[href*="/admin/newsletter/contact/'.$onSecondList->id.'/edit"]'));
    }

    public function testTheContactEditMenuStillSavesAndContinuesEditing(): void
    {
        $client = $this->loginUser();
        $contact = $this->phoneContact($this->seed());
        $url = '/admin/newsletter/contact/'.$contact->id.'/edit';

        $crawler = $client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form#edit-Contact-form.pw-compact-form[data-pw-ctrl-s-native=".action-saveAndContinue"]');
        self::assertSelectorExists('button.action-saveAndContinue[type="submit"][form="edit-Contact-form"]');
        $button = $crawler->filter('.pw-newsletter-contact-actions')->selectButton('Save and continue editing');
        self::assertCount(1, $button);
        $form = $button->form();
        $form['Contact[name]'] = 'Updated contact';
        $client->submit($form);

        self::assertResponseRedirects($url);
        self::assertSame('Updated contact', $this->reloadContact($contact->id)->name);
    }

    /**
     * A number another row already holds comes back as a form error — and, since
     * the two are most often one person, as an offer to join them in one click.
     * The address is what survives, so the number lands on the row being edited.
     */
    public function testARefusedNumberIsOfferedAsAMergeAndPerformedInOneClick(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $phoneOnly = $this->phoneContact($audience);
        $absorbedId = $phoneOnly->id;

        $contact = $this->entityManager()->getRepository(Contact::class)
            ->findOneBy(['audience' => $audience, 'email' => 'admin-contact@example.tld']);
        self::assertInstanceOf(Contact::class, $contact);

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/contact/'.$contact->id.'/edit');
        $form = $crawler->filter('form[name="Contact"]')->form();
        $form['Contact[phone]'] = '06 12 34 56 78';
        $crawler = $client->submit($form);

        // A refused form is re-rendered, which EasyAdmin answers 422 — the save
        // did not happen, and the page carries the offer.
        self::assertSame(422, $client->getResponse()->getStatusCode());
        $offer = $crawler->filter('form[action*="/merge"]');
        self::assertCount(1, $offer);
        self::assertSame((string) $absorbedId, $offer->filter('input[name="with"]')->attr('value'));

        $client->submit($offer->form());

        $this->entityManager()->clear();
        self::assertNull($this->entityManager()->getRepository(Contact::class)->find($absorbedId));

        $kept = $this->entityManager()->getRepository(Contact::class)->find($contact->id);
        self::assertInstanceOf(Contact::class, $kept);
        self::assertSame('0612345678', $kept->phone);
        self::assertSame('admin-contact@example.tld', $kept->email);
    }

    /**
     * The same offer from the other side — a number gaining an address another
     * row holds. The address is what survives, so the click lands on the *other*
     * contact's page and the row being edited is the one that goes.
     */
    public function testARefusedAddressIsOfferedAsAMergeOntoTheAddressedRow(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $phoneOnly = $this->phoneContact($audience);
        $absorbedId = $phoneOnly->id;

        $addressed = $this->entityManager()->getRepository(Contact::class)
            ->findOneBy(['audience' => $audience, 'email' => 'admin-contact@example.tld']);
        self::assertInstanceOf(Contact::class, $addressed);

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/contact/'.$phoneOnly->id.'/edit');
        $form = $crawler->filter('form[name="Contact"]')->form();
        $form['Contact[email]'] = 'admin-contact@example.tld';
        $crawler = $client->submit($form);

        self::assertSame(422, $client->getResponse()->getStatusCode());
        $offer = $crawler->filter('form[action*="/merge"]');
        self::assertCount(1, $offer);
        self::assertStringContainsString(
            'admin-contact@example.tld',
            $offer->closest('.alert-warning')?->text() ?? '',
            'the row that stays is named, and it is not the one being edited',
        );

        $client->submit($offer->form());

        $this->entityManager()->clear();
        self::assertNull($this->entityManager()->getRepository(Contact::class)->find($absorbedId));

        $kept = $this->entityManager()->getRepository(Contact::class)->find($addressed->id);
        self::assertInstanceOf(Contact::class, $kept);
        self::assertSame('0612345678', $kept->phone);
    }

    /** A merge deletes a row, so it is never a link somebody else's page can follow. */
    public function testTheMergeRouteRefusesAPostWithoutAToken(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $phoneOnly = $this->phoneContact($audience);

        $addressed = $this->entityManager()->getRepository(Contact::class)
            ->findOneBy(['audience' => $audience, 'email' => 'admin-contact@example.tld']);
        self::assertInstanceOf(Contact::class, $addressed);

        $client->request(Request::METHOD_POST, '/admin/newsletter/contact/'.$addressed->id.'/merge', ['with' => $phoneOnly->id]);

        $this->entityManager()->clear();
        self::assertNotNull(
            $this->entityManager()->getRepository(Contact::class)->find($phoneOnly->id),
            'the row is still there',
        );
    }

    /** Nothing to offer when the save is refused for its own reasons. */
    public function testAContactWithoutAnIdentifierIsRefusedWithNoMergeOffered(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $contact = $this->entityManager()->getRepository(Contact::class)
            ->findOneBy(['audience' => $audience, 'email' => 'admin-contact@example.tld']);
        self::assertInstanceOf(Contact::class, $contact);

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/contact/'.$contact->id.'/edit');
        $form = $crawler->filter('form[name="Contact"]')->form();
        $form['Contact[email]'] = '';
        $crawler = $client->submit($form);

        self::assertSame(422, $client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter('form[action*="/merge"]'));
    }

    /**
     * The unticked checkbox is the defensible default: the audience's rule
     * decides, so the address stays pending until it answers the mail.
     */
    public function testTheOptInFollowsTheAudienceDoubleOptInRule(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/contact/opt-in');
        $form = $crawler->filter('form[method=post]')->form();
        $form['audience'] = (string) $audience->id;
        $form['email'] = 'wants-to-confirm@example.tld';
        $client->submit($form);

        $contact = $this->entityManager()->getRepository(Contact::class)
            ->findOneBy(['audience' => $audience, 'email' => 'wants-to-confirm@example.tld']);

        self::assertInstanceOf(Contact::class, $contact);
        self::assertTrue($contact->isPending());
        self::assertEmailCount(1);
    }

    /**
     * A booking taken over the phone: the number is the whole of what the site
     * knows. Nothing to confirm by mail, so the row is subscribed at once, and
     * `source` records who entered it.
     */
    public function testAnAdminOptsInSomebodyByPhoneAlone(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/contact/opt-in');
        $form = $crawler->filter('form[method=post]')->form();
        $form['audience'] = (string) $audience->id;
        $form['email'] = '';
        $form['phone'] = '06 12 34 56 78';
        $form['name'] = 'Called';
        $client->submit($form);

        $contact = $this->entityManager()->getRepository(Contact::class)
            ->findOneBy(['audience' => $audience, 'phone' => '0612345678']);

        self::assertInstanceOf(Contact::class, $contact);
        self::assertNull($contact->email);
        self::assertTrue($contact->isSubscribed());
        self::assertFalse($contact->isMailable());
        self::assertStringStartsWith('admin:', (string) $contact->source);
    }

    /** Neither one nor the other is guessed: nothing is written and the form comes back. */
    public function testAnOptInWithoutAnyIdentifierWritesNothing(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();
        $before = $this->entityManager()->getRepository(Contact::class)->count(['audience' => $audience]);

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/contact/opt-in');
        $form = $crawler->filter('form[method=post]')->form();
        $form['audience'] = (string) $audience->id;
        $form['email'] = '';
        $form['phone'] = '';
        $client->submit($form);
        $client->followRedirect();

        self::assertStringContainsString('/admin/newsletter/contact/opt-in', $client->getRequest()->getUri());
        self::assertSame($before, $this->entityManager()->getRepository(Contact::class)->count(['audience' => $audience]));
    }

    /** Neither a list nor an address is guessed: nothing is written and the form comes back. */
    public function testAMalformedOptInWritesNothing(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/contact/opt-in');
        $form = $crawler->filter('form[method=post]')->form();
        $form['audience'] = (string) $audience->id;
        $form['email'] = 'not-an-address';
        $client->submit($form);
        $client->followRedirect();

        self::assertStringContainsString('/admin/newsletter/contact/opt-in', $client->getRequest()->getUri());
        self::assertCount(0, $this->entityManager()->getRepository(Contact::class)
            ->findBy(['email' => 'not-an-address']));
    }

    /** The opt-in writes to the consent ledger, so a forged post must not reach it. */
    public function testAnOptInWithoutATokenIsRefused(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $client->request(Request::METHOD_POST, '/admin/newsletter/contact/opt-in', [
            'audience' => (string) $audience->id,
            'email' => 'forged@example.tld',
            'alreadyConsented' => '1',
        ]);

        self::assertCount(0, $this->entityManager()->getRepository(Contact::class)
            ->findBy(['email' => 'forged@example.tld']));
    }

    /** Leaving and coming back, both from the admin and both through ContactManager. */
    public function testAContactIsUnsubscribedThenPutBackFromTheAdmin(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $contact = new Contact($audience, 'leaving@example.tld');
        $contact->optIn(false);
        $this->entityManager()->persist($contact);
        $this->entityManager()->flush();
        $contactId = $contact->id;
        self::assertIsInt($contactId);
        $unsubscribeToken = $this->adminActionToken('unsubscribe', $contactId);
        $resubscribeToken = $this->adminActionToken('resubscribe', $contactId);

        $unsubscribeUrl = '/admin/newsletter/contact/'.$contactId.'/unsubscribe';
        $client->request(Request::METHOD_GET, $unsubscribeUrl);
        self::assertContains($client->getResponse()->getStatusCode(), [Response::HTTP_NOT_FOUND, Response::HTTP_METHOD_NOT_ALLOWED]);
        self::assertSame('subscribed', $this->reloadContact($contactId)->getStatusLabel());

        $client->request(Request::METHOD_POST, $unsubscribeUrl, ['_token' => 'invalid']);
        self::assertSame(Response::HTTP_FORBIDDEN, $client->getResponse()->getStatusCode());
        self::assertSame('subscribed', $this->reloadContact($contactId)->getStatusLabel());

        $client->request(Request::METHOD_POST, $unsubscribeUrl, [
            '_token' => $unsubscribeToken,
        ]);
        $client->followRedirect();
        self::assertSame('unsubscribed', $this->reloadContact($contactId)->getStatusLabel());

        $client->request(Request::METHOD_POST, '/admin/newsletter/contact/'.$contactId.'/resubscribe', [
            '_token' => $resubscribeToken,
        ]);
        $client->followRedirect();
        self::assertSame('subscribed', $this->reloadContact($contactId)->getStatusLabel());
    }

    public function testTheAudienceFormOffersTrackingDesignAndInterestEditing(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/audience/'.$audience->id.'/edit');

        self::assertSelectorExists('form#edit-Audience-form.pw-compact-form.pw-compact-form--single[data-pw-ctrl-s-native=".action-saveAndContinue"]');
        self::assertSelectorExists('.page-actions > button.action-saveAndReturn[form="edit-Audience-form"]');
        self::assertCount(1, $crawler->filter('input[name="Audience[clickTracking]"]'));
        self::assertCount(1, $crawler->selectButton('Add an interest'));
        self::assertSelectorExists('input[name="Audience[interests][0]"][aria-label="Interests"]:not([required])');

        $menu = $crawler->filter('.pw-newsletter-more-actions');
        self::assertStringEndsWith('/admin/newsletter/audience/'.$audience->id.'/email-design', $menu->selectLink('Email design')->link()->getUri());
        $form = $menu->selectButton('Save and continue editing')->form();
        $form['Audience[interests][0]'] = 'Travel';
        $client->submit($form);
        self::assertResponseRedirects('/admin/newsletter/audience/'.$audience->id.'/edit');
        $this->entityManager()->clear();
        self::assertSame(['Travel'], $this->seed()->interests);
    }

    /** The consent field is editable on the form, and clearing it purges the clicks it covered. */
    public function testClearingTheConsentFromTheAdminPurgesTheClicks(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $contact = new Contact($audience, 'tracked@example.tld');
        $contact->optIn(false);
        $contact->clickTrackingConsentAt = new DateTimeImmutable();
        $this->entityManager()->persist($contact);

        $campaign = $this->campaign($audience, 'Tracked');
        $this->entityManager()->persist(ClickEvent::onCampaign($contact, $campaign, 'https://localhost.dev/article'));
        $this->entityManager()->flush();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/contact/'.$contact->id.'/edit');
        $form = $crawler->filter('form[name="Contact"]')->form();
        $form['Contact[clickTrackingConsentAt]'] = '';
        $client->submit($form);

        self::assertTrue($client->getResponse()->isRedirection(), 'the save must go through for the withdrawal to mean anything');
        self::assertNull($this->reloadContact($contact->id)->clickTrackingConsentAt);
        self::assertCount(0, $this->entityManager()->getRepository(ClickEvent::class)->findBy(['contact' => $contact]));
    }

    /** The detail page carries the same panel — a mistyped template override renders nothing and still returns 200. */
    public function testTheDetailPageListsTheSubscriptionsToo(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $contact = $this->entityManager()->getRepository(Contact::class)
            ->findOneBy(['audience' => $audience, 'email' => 'admin-contact@example.tld']);
        self::assertInstanceOf(Contact::class, $contact);

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/contact/'.$contact->id);

        self::assertSame(200, $client->getResponse()->getStatusCode());
        $panel = $crawler->filter('.form-fieldset')->reduce(
            static fn (Crawler $node): bool => str_contains($node->text(), 'Subscriptions'),
        );
        self::assertCount(1, $panel);
        self::assertSame(
            ['Audience', 'Host', 'Status', 'Registered at'],
            $panel->filter('tbody tr')->first()->filter('td')->each(static fn (Crawler $cell): ?string => $cell->attr('data-label')),
        );
    }

    public function testAProspectIsLabelledWithoutOfferingConfirmation(): void
    {
        $client = $this->loginUser();
        $contact = new Contact($this->seed(), 'prospect@example.tld');
        $contact->locale = 'en';
        $this->entityManager()->persist($contact);
        $this->entityManager()->flush();

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/contact');
        self::assertResponseIsSuccessful();
        $row = $crawler->filter('tbody tr')->reduce(
            static fn (Crawler $row): bool => str_contains($row->text(), 'prospect@example.tld'),
        );
        self::assertCount(1, $row);
        self::assertSame('Prospect', $row->filter('td[data-column="status"]')->text());

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/contact/'.$contact->id);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Prospect', $crawler->filter('article')->text());
        self::assertCount(0, $crawler->filter('.action-confirm'));
        self::assertStringNotContainsString('newsletter.contact.status.prospect', $crawler->filter('article')->text());
    }

    /** A pending opt-in an admin can vouch for becomes a subscription without the click. */
    public function testAPendingContactIsConfirmedByHand(): void
    {
        $client = $this->loginUser();
        $audience = $this->seed();

        $contact = new Contact($audience, 'pending@example.tld');
        $contact->optIn(true);
        $this->entityManager()->persist($contact);
        $this->entityManager()->flush();

        $client->request(Request::METHOD_POST, '/admin/newsletter/contact/'.$contact->id.'/confirm', [
            '_token' => $this->adminActionToken('confirm', (int) $contact->id),
        ]);
        $client->followRedirect();

        $confirmed = $this->entityManager()->getRepository(Contact::class)
            ->findOneBy(['audience' => $audience, 'email' => 'pending@example.tld']);

        self::assertInstanceOf(Contact::class, $confirmed);
        self::assertTrue($confirmed->isSubscribed());
    }

    /** @return array<mixed> */
    private function vocabulary(KernelBrowser $client, string $side, string $source): array
    {
        $client->request(Request::METHOD_GET, '/admin/newsletter/criteria/vocabulary?side='.$side.'&source='.$source);
        self::assertSame(200, $client->getResponse()->getStatusCode());

        return $this->decode($client);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<mixed>
     */
    private function preview(KernelBrowser $client, array $payload): array
    {
        $client->request(
            Request::METHOD_POST,
            '/admin/newsletter/criteria/preview',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($payload, \JSON_THROW_ON_ERROR),
        );

        self::assertSame(200, $client->getResponse()->getStatusCode(), substr(strip_tags((string) $client->getResponse()->getContent()), 0, 900));

        return $this->decode($client);
    }

    /** @return array<mixed> */
    private function decode(KernelBrowser $client): array
    {
        $decoded = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function adminActionToken(string $action, int $id): string
    {
        self::assertInstanceOf(KernelBrowser::class, $this->client);

        return $this->csrfToken($this->client, 'admin_action_'.$action.'_'.$id);
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    private function subArray(array $data, string $key): array
    {
        $value = $data[$key] ?? null;
        self::assertIsArray($value);

        return $value;
    }

    /**
     * The URL the campaign's own "Recipients" button points at — reading it off
     * the page is what keeps the filter and the ledger tested together.
     */
    private function ledgerUrl(KernelBrowser $client, Campaign $campaign): string
    {
        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/'.$campaign->id);
        $link = $crawler->filter('a[href*="campaign-recipient"]');

        self::assertGreaterThan(0, $link->count(), 'the campaign detail page links to its ledger');

        return (string) $link->attr('href');
    }

    private function campaign(Audience $audience, string $subject): Campaign
    {
        $campaign = new Campaign();
        $campaign->audience = $audience;
        $campaign->subject = $subject;
        $campaign->bodyMarkdown = 'Body';

        $this->entityManager()->persist($campaign);

        return $campaign;
    }

    /** A row of the send ledger, in the state {@see CampaignSender::arm()} leaves it in. */
    private function recipient(Campaign $campaign, string $email): CampaignRecipient
    {
        $entityManager = $this->entityManager();
        $audience = $campaign->audience;
        self::assertInstanceOf(Audience::class, $audience);

        $contact = new Contact($audience, $email);
        $contact->optIn(false);

        $entityManager->persist($contact);

        $recipient = new CampaignRecipient($campaign, $contact);
        $entityManager->persist($recipient);

        return $recipient;
    }

    private function reloadContact(?int $contactId): Contact
    {
        $contact = $this->entityManager()->getRepository(Contact::class)->find($contactId);
        self::assertInstanceOf(Contact::class, $contact);

        return $contact;
    }

    private function createAudience(string $name): Audience
    {
        $audience = new Audience();
        $audience->slug = 'admin-'.bin2hex(random_bytes(5));
        $audience->name = $name;
        $audience->mainHost = 'localhost.dev';
        $audience->fromEmail = 'newsletter@localhost.dev';

        $entityManager = $this->entityManager();
        $entityManager->persist($audience);
        $entityManager->flush();

        $audienceId = $audience->id;
        self::assertIsInt($audienceId);
        $this->extraAudienceIds[] = $audienceId;

        return $audience;
    }

    /**
     * A parent page with one page under it, which is what makes its slug worth
     * suggesting. Returns the parent's slug.
     */
    private function seedSection(): string
    {
        $entityManager = $this->entityManager();
        $slug = 'section-'.bin2hex(random_bytes(5));

        $parent = new Page();
        $parent->slug = $slug;
        $parent->h1 = $slug;
        $parent->locale = 'en';
        $parent->host = 'localhost.dev';

        $child = new Page();
        $child->slug = $slug.'/child';
        $child->h1 = 'Child';
        $child->locale = 'en';
        $child->host = 'localhost.dev';
        $child->parentPage = $parent;

        $entityManager->persist($parent);
        $entityManager->persist($child);
        $entityManager->flush();

        $this->sectionPageIds = [$child->id, $parent->id];

        return $slug;
    }

    /** Somebody the site can only phone — the half a merge joins to an address. */
    private function phoneContact(Audience $audience, string $phone = '0612345678'): Contact
    {
        $contact = new Contact($audience, null, $phone);
        $contact->name = 'Called';
        $contact->optIn(false);

        $this->entityManager()->persist($contact);
        $this->entityManager()->flush();

        return $contact;
    }

    private function seed(): Audience
    {
        $entityManager = $this->entityManager();

        if (null !== $this->audienceId) {
            $audience = $entityManager->getRepository(Audience::class)->find($this->audienceId);
            self::assertInstanceOf(Audience::class, $audience);

            return $audience;
        }

        $audience = new Audience();
        $audience->slug = 'admin-'.bin2hex(random_bytes(5));
        $audience->name = 'Admin test';
        $audience->mainHost = 'localhost.dev';
        $audience->fromEmail = 'newsletter@localhost.dev';
        $audience->interests = ['Hiking'];

        $entityManager->persist($audience);

        $contact = new Contact($audience, 'admin-contact@example.tld');
        $contact->setTags(['Hiking'])->optIn(false);
        $entityManager->persist($contact);
        $entityManager->flush();

        $this->audienceId = $audience->id;

        return $audience;
    }

    private function entityManager(): EntityManagerInterface
    {
        $client = $this->client;
        self::assertInstanceOf(KernelBrowser::class, $client);

        return $client->getContainer()->get('doctrine.orm.default_entity_manager');
    }
}
