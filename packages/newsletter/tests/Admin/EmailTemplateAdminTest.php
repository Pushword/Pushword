<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Admin;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Admin\Tests\AbstractAdminTestClass;
use Pushword\Core\Entity\User;
use Pushword\Newsletter\Controller\EmailPreviewController;
use Pushword\Newsletter\Entity\Audience;
use Pushword\Newsletter\Entity\Campaign;
use Pushword\Newsletter\Entity\Contact;
use Pushword\Newsletter\Event\PreviewAutomation;
use Pushword\Newsletter\Repository\AudienceRepository;
use Pushword\Newsletter\Service\NewsletterMailer;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email;

#[Group('integration')]
final class EmailTemplateAdminTest extends AbstractAdminTestClass
{
    /** @var list<int> */
    private array $audienceIds = [];

    protected function tearDown(): void
    {
        if ($this->client instanceof KernelBrowser) {
            $connection = $this->entityManager()->getConnection();
            foreach ($this->audienceIds as $id) {
                $connection->executeStatement('DELETE FROM newsletter_campaign WHERE audience_id = :id', ['id' => $id]);
                $connection->executeStatement('DELETE FROM newsletter_audience WHERE id = :id', ['id' => $id]);
            }
        }

        parent::tearDown();
    }

    public function testSavedTemplateScreensAreRemovedAndOnlyConfiguredPresetsAreOffered(): void
    {
        $client = $this->loginUser();
        foreach (['template', 'template/new', 'template/1/edit', 'template/site/pushword'] as $path) {
            $client->request(Request::METHOD_GET, '/admin/newsletter/'.$path);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        }

        $client->request(Request::METHOD_POST, '/admin/newsletter/template-preview');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/new');
        self::assertResponseIsSuccessful();
        self::assertCount(3, $crawler->filter('select[name="Campaign[emailLayout]"] option[value^="twig:"]'));
        self::assertCount(0, $crawler->filter('option[value^="saved:"]'));
        self::assertCount(0, $crawler->filter('a[href$="/newsletter/template"], [data-campaign-templates]'));
        $client->request(Request::METHOD_GET, '/admin/newsletter/template-choices');
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame(['Site templates' => [
            'Pushword Classic' => 'twig:pushword',
            'Pushword Letter' => 'twig:pushword_letter',
            'Pushword Bulletin' => 'twig:pushword_bulletin',
        ]], $data['groups']);
    }

    public function testTemplateChoicesRefreshTheAudienceLayoutAfterItChanges(): void
    {
        $client = $this->loginUser();
        $audience = $this->audience();
        $id = $audience->id;
        self::assertIsInt($id);
        $client->request(Request::METHOD_GET, '/admin/newsletter/template-choices');
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertIsArray($data['audienceLayouts']);
        self::assertSame('simple', $data['audienceLayouts'][$id]);

        $stored = $this->entityManager()->find(Audience::class, $id);
        self::assertInstanceOf(Audience::class, $stored);
        $stored->emailLayout = 'twig:pushword_letter';
        $this->entityManager()->flush();
        $client->request(Request::METHOD_GET, '/admin/newsletter/template-choices');
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertIsArray($data['audienceLayouts']);
        self::assertSame('twig:pushword_letter', $data['audienceLayouts'][$id]);
        self::assertStringContainsString('no-store', $client->getResponse()->headers->get('Cache-Control') ?? '');
    }

    public function testAutomationPreviewsUnsavedStepsUsingTheAudienceDesignWithoutWrites(): void
    {
        $client = $this->loginUser();
        $audience = $this->audience();
        $audience->emailLayout = 'twig:pushword';
        $this->entityManager()->flush();
        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/automation/new');
        self::assertResponseIsSuccessful();
        $sites = $crawler->filter('select[multiple][name="Automation[hosts][]"][data-ea-widget="ea-autocomplete"]');
        self::assertSame('Every site', $sites->attr('placeholder'));
        self::assertGreaterThan(0, $sites->filter('option')->count());
        $prototype = $crawler->filter('[data-prototype]')->attr('data-prototype');
        self::assertIsString($prototype);
        self::assertStringContainsString('data-preview-kind="automation"', $prototype);
        self::assertStringContainsString('data-preview-step="__stepsname__"', $prototype);
        preg_match('/data-preview-token="([^"]+)"/', $prototype, $matches);
        self::assertArrayHasKey(1, $matches);
        $data = [
            '_preview_token' => html_entity_decode($matches[1]), '_preview_step' => '2',
            'Automation' => ['audience' => (string) $audience->id, 'steps' => [2 => ['subject' => 'Unsaved step', 'bodyMarkdown' => "**Unsaved sequence** for %name%.\n\n![Trip](1.jpg)"]]],
        ];
        $client->request(Request::METHOD_POST, '/admin/newsletter/automation-preview', $data);
        self::assertResponseIsSuccessful();
        $html = $this->previewHtml($client);
        $inherited = $this->previewData($client);
        self::assertSame('Pushword Classic (audience)', $inherited['inheritedDesign']);
        self::assertSame('/admin/newsletter/audience/'.$audience->id.'/email-design', $inherited['designUrl']);
        self::assertStringContainsString('<title>Unsaved step</title>', $html);
        self::assertStringContainsString('<strong>Unsaved sequence</strong> for Alex.', $html);
        self::assertStringContainsString('src="https://localhost.dev/media/default/1.jpg" alt="Trip"', $html);
        self::assertStringContainsString('Pushword', $html);
        self::assertStringContainsString('#unsubscribe', $html);
        $data['Automation']['transactional'] = '1';
        $client->request(Request::METHOD_POST, '/admin/newsletter/automation-preview', $data);
        self::assertStringNotContainsString('#unsubscribe', $this->previewHtml($client));
        $data['Automation']['steps'][2]['emailLayout'] = 'framed';
        $client->request(Request::METHOD_POST, '/admin/newsletter/automation-preview', $data);
        self::assertStringContainsString('background-color:#f3f4f6', $this->previewHtml($client));
        self::assertSame('Pushword Classic (audience)', $this->previewData($client)['inheritedDesign']);
        $data['Automation']['steps'][2]['emailLayout'] = 'twig:missing';
        $client->request(Request::METHOD_POST, '/admin/newsletter/automation-preview', $data);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $data['Automation']['steps'][2]['emailLayout'] = '';
        $data['_preview_step'] = '0';
        $client->request(Request::METHOD_POST, '/admin/newsletter/automation-preview', $data);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $data['_preview_step'] = '2';
        $data['Automation']['audience'] = '99999999';
        $client->request(Request::METHOD_POST, '/admin/newsletter/automation-preview', $data);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $data['Automation']['audience'] = '';
        $client->request(Request::METHOD_POST, '/admin/newsletter/automation-preview', $data);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertEmailCount(0);
        self::assertSame(0, $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM newsletter_automation WHERE audience_id = ?', [$audience->id]));
    }

    public function testPreviewUsesTheFormIndexUntilTheEditorSuppliesASequenceNumber(): void
    {
        $client = $this->loginUser();
        $client->disableReboot();
        $audience = $this->audience();
        $panel = $this->automationPanel($client);
        $positions = [];
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(PreviewAutomation::class, static function (PreviewAutomation $event) use (&$positions): void {
            self::assertSame([], $event->hosts);
            $positions[] = $event->stepPosition;
        });
        foreach (['', '0', '1', 'invalid'] as $number) {
            $client->request(Request::METHOD_POST, '/admin/newsletter/automation-preview', [
                '_preview_step' => '4',
                '_preview_token' => $panel->attr('data-preview-token'),
                'Automation' => [
                    'audience' => (string) $audience->id,
                    'steps' => [4 => ['subject' => 'Hello', 'bodyMarkdown' => 'Welcome', 'sequenceNumber' => $number]],
                ],
            ]);
            self::assertResponseIsSuccessful();
        }

        self::assertSame([4, 0, 0, 0], $positions);
    }

    public function testAnAutomationTestUsesOnlyTheSelectedUnsavedStepAndTheCurrentEditor(): void
    {
        $client = $this->loginUser();
        $audience = $this->audience();
        $client->disableReboot();
        $panel = $this->automationPanel($client);
        self::assertCount(1, $panel->filter('[data-design-panel="preview"]'));
        self::assertCount(1, $panel->filter('.pw-newsletter-design-editor textarea'));
        self::assertCount(0, $panel->filter('.pw-newsletter-design-editor [name$="[emailLayout]"]'));
        self::assertCount(1, $panel->filter('.pw-newsletter-design-preview select[name$="[emailLayout]"]'));
        $layouts = $panel->filter('select[data-preview-layout] > option')->each(static fn (Crawler $option): string => (string) $option->attr('value'));
        self::assertSame(['', 'simple', 'framed', 'personal'], $layouts);
        self::assertGreaterThan(0, $panel->filter('select[data-preview-layout] > optgroup > option[value^="twig:"]')->count());
        $button = $panel->filter('button[type="button"][data-test-url]');
        $url = $button->attr('data-test-url');
        self::assertSame('/admin/newsletter/automation-test', $url);

        self::getContainer()->get(EventDispatcherInterface::class)->addListener(PreviewAutomation::class, function (PreviewAutomation $event) use ($audience): void {
            self::assertFalse($this->entityManager()->contains($event->audience));
            self::assertSame('booking', $event->source);
            self::assertSame(['one.example', 'two.example'], $event->hosts);
            self::assertSame(6, $event->stepPosition);
            self::assertSame($audience->slug, $event->audience->slug);
            $event->placeholders['booking.name'] = '<em>Alps</em>';
        });
        $data = [
            '_preview_step' => '3',
            '_preview_token' => $panel->attr('data-preview-token'),
            'emails' => 'other@example.org',
            'Automation' => [
                'audience' => (string) $audience->id,
                'source' => 'booking',
                'hosts' => ['one.example', ['invalid'], 'two.example'],
                'omitPostalAddress' => '1',
                'steps' => [
                    0 => ['subject' => 'Wrong step', 'bodyMarkdown' => 'Wrong message'],
                    -1 => ['subject' => 'Negative index', 'bodyMarkdown' => 'Invalid step'],
                    3 => ['sequenceNumber' => '7', 'subject' => 'Trip to {{ booking.name }}', 'bodyMarkdown' => 'Visit **tomorrow** in {{ booking.name }}.'],
                ],
            ],
        ];
        $client->request(Request::METHOD_POST, '/admin/newsletter/automation-preview', $data);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Visit <strong>tomorrow</strong> in <em>Alps</em>', $this->previewHtml($client));
        self::assertSame('Without a frame (audience)', $this->previewData($client)['inheritedDesign']);
        self::assertEmailCount(0);

        $data['_test_token'] = $data['_preview_token'];
        $client->request(Request::METHOD_POST, $url, $data);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertEmailCount(0);
        $test = ['_test_token' => $button->attr('data-test-token'), 'Automation' => $data['Automation']];
        foreach ([[], ['_preview_step' => '1'], ['_preview_step' => '-1']] as $selection) {
            $client->request(Request::METHOD_POST, $url, $selection + $test);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
            self::assertEmailCount(0);
        }

        $client->request(Request::METHOD_POST, $url, $test + $data);
        self::assertResponseIsSuccessful();
        self::assertEmailCount(1);
        self::assertStringContainsString('Test sent to admin@example.tld.', (string) $client->getResponse()->getContent());
        $message = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $message);
        self::assertEmailAddressContains($message, 'To', 'admin@example.tld');
        self::assertCount(1, $message->getTo());
        self::assertSame('[TEST] Trip to Alps', $message->getSubject());
        self::assertEmailHtmlBodyContains($message, 'Visit <strong>tomorrow</strong> in <em>Alps</em>');
        self::assertEmailHtmlBodyContains($message, 'Audience header');
        self::assertEmailHtmlBodyNotContains($message, '12 Baker Street');
        self::assertEmailTextBodyNotContains($message, '12 Baker Street');
        self::assertEmailHtmlBodyNotContains($message, 'Wrong message');
        self::assertEmailHtmlBodyNotContains($message, 'background-color:#f3f4f6');
        $data['Automation']['steps'][3]['emailLayout'] = 'framed';
        $client->request(Request::METHOD_POST, $url, ['_test_token' => $test['_test_token']] + $data);
        self::assertResponseIsSuccessful();
        $framed = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $framed);
        self::assertEmailHtmlBodyContains($framed, 'background-color:#f3f4f6');
        self::assertSame('simple', $audience->emailLayout);
        self::assertSame('12 Baker Street', $audience->postalAddress);
        foreach (['newsletter_automation', 'newsletter_contact', 'newsletter_campaign'] as $table) {
            self::assertSame(0, $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM '.$table.' WHERE audience_id = ?', [$audience->id]));
        }
    }

    public function testAutomationTestRequiresAnEmailAsEditorIdentifier(): void
    {
        $this->loginUser();
        $audience = $this->audience();
        $editor = new User();
        $editor->email = 'invalid';
        $request = new Request([], [
            '_preview_step' => '0',
            'Automation' => ['audience' => (string) $audience->id, 'steps' => [['subject' => 'Test', 'bodyMarkdown' => 'Content']]],
        ]);
        $container = self::getContainer();
        $response = $container->get(EmailPreviewController::class)->automationTest(
            $request,
            $container->get(AudienceRepository::class),
            $container->get(NewsletterMailer::class),
            $editor,
        );
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertEmailCount(0);
    }

    public function testAutomationTestRejectsIncompleteMessages(): void
    {
        $client = $this->loginUser();
        $audience = $this->audience();
        $token = $this->automationPanel($client)->filter('[data-test-token]')->attr('data-test-token');
        foreach ([
            'Write the subject.' => ['subject' => '  ', 'bodyMarkdown' => 'Body'],
            'Write the message.' => ['subject' => 'Subject', 'bodyMarkdown' => ' '],
        ] as $error => $fields) {
            $client->request(Request::METHOD_POST, '/admin/newsletter/automation-test', [
                '_test_token' => $token, '_preview_step' => '0',
                'Automation' => ['audience' => (string) $audience->id, 'steps' => [$fields]],
            ]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
            self::assertSame(['error' => $error], json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR));
            self::assertEmailCount(0);
        }
    }

    public function testCampaignPreviewUsesUnsavedContentAndConfiguredTwigTemplatesWithoutWrites(): void
    {
        $client = $this->loginUser();
        $audience = $this->audience();
        $audienceId = $audience->id;
        $campaignCount = $this->entityManager()->getRepository(Campaign::class)->count([]);
        $contactCount = $this->entityManager()->getRepository(Contact::class)->count([]);
        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/new');
        $token = $crawler->filter('[data-preview-token]')->attr('data-preview-token');
        self::assertSelectorExists('[data-preview-kind="campaign"][data-viewport="mobile"] iframe[sandbox="allow-same-origin"]');
        $data = [
            'audience' => (string) $audienceId,
            'emailLayout' => 'twig:pushword',
            'subject' => 'Hello %name%',
            'preheader' => 'Your preview line',
            'bodyMarkdown' => "Latest **unsaved content** for %name%.\n\n![Trip](1.jpg)",
        ];
        $client->request(Request::METHOD_POST, '/admin/newsletter/campaign-preview', ['_preview_token' => $token, 'Campaign' => $data]);
        self::assertResponseIsSuccessful();
        $html = $this->previewHtml($client);
        self::assertStringContainsString('<title>Hello Alex</title>', $html);
        self::assertStringContainsString('Your preview line', $html);
        self::assertStringContainsString('<strong>unsaved content</strong> for Alex.', $html);
        self::assertStringContainsString('src="https://localhost.dev/media/default/1.jpg" alt="Trip"', $html);
        self::assertStringContainsString('Pushword', $html);
        self::assertStringContainsString('12 Baker Street', $html);
        self::assertStringNotContainsString('Audience header', $html);

        self::assertSame('news@example.tld', $this->previewData($client)['inheritedReplyTo']);

        $data['emailLayout'] = 'twig:pushword_bulletin';
        $data['transactional'] = '1';
        $data['senderProfile'] = 'editorial';
        $data['replyTo'] = 'unsaved@example.tld';
        $client->request(Request::METHOD_POST, '/admin/newsletter/campaign-preview', ['_preview_token' => $token, 'Campaign' => $data]);
        self::assertResponseIsSuccessful();
        self::assertSame('editor@localhost.dev', $this->previewData($client)['inheritedReplyTo']);
        $html = $this->previewHtml($client);
        self::assertStringContainsString('background-color:#243328', $html);
        self::assertStringNotContainsString('Audience header', $html);
        self::assertStringNotContainsString('#unsubscribe', $html);

        $data['emailLayout'] = 'saved:12';
        $client->request(Request::METHOD_POST, '/admin/newsletter/campaign-preview', ['_preview_token' => $token, 'Campaign' => $data]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $data['emailLayout'] = 'twig:unregistered';
        $client->request(Request::METHOD_POST, '/admin/newsletter/campaign-preview', ['_preview_token' => $token, 'Campaign' => $data]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $data['audience'] = '';
        $client->request(Request::METHOD_POST, '/admin/newsletter/campaign-preview', ['_preview_token' => $token, 'Campaign' => $data]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame($campaignCount, $this->entityManager()->getRepository(Campaign::class)->count([]));
        self::assertSame($contactCount, $this->entityManager()->getRepository(Contact::class)->count([]));
        $stored = $this->entityManager()->find(Audience::class, $audienceId);
        self::assertInstanceOf(Audience::class, $stored);
        self::assertSame('simple', $stored->emailLayout);
        self::assertSame('Audience header', $stored->headerMarkdown);
        self::assertEmailCount(0);
    }

    public function testPausedCampaignPreviewUsesSavedDeliverySettings(): void
    {
        $client = $this->loginUser();
        $campaign = new Campaign();
        $campaign->audience = $this->audience();
        $campaign->subject = 'Original subject';
        $campaign->bodyMarkdown = 'Original copy';
        $campaign->senderProfile = 'editorial';
        $campaign->transactional = true;
        $campaign->markSending(1)->setPaused(true);
        $this->entityManager()->persist($campaign);
        $this->entityManager()->flush();
        $id = $campaign->id;

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/'.$id.'/edit');
        $panel = $crawler->filter('[data-preview-kind="campaign"]');
        $url = $panel->attr('data-preview-url');
        self::assertIsString($url);
        $form = $crawler->selectButton('Save changes')->form();
        $form['Campaign[subject]'] = 'Corrected subject';
        $values = $form->getPhpValues();
        self::assertIsArray($values['Campaign']);
        self::assertArrayNotHasKey('audience', $values['Campaign']);

        $data = [...$values, '_preview_token' => $panel->attr('data-preview-token')];
        $client->request(Request::METHOD_POST, $url, $data);
        self::assertResponseIsSuccessful();
        $html = $this->previewHtml($client);
        self::assertStringContainsString('<title>Corrected subject</title>', $html);
        self::assertStringNotContainsString('#unsubscribe', $html);
        $preview = $this->previewData($client);
        self::assertSame('Pushword editorial team <newsletter@localhost.dev>', $preview['sender']);
        self::assertSame('editor@localhost.dev', $preview['inheritedReplyTo']);
        self::assertNull($preview['estimatedRecipients']);

        $stored = $this->entityManager()->find(Campaign::class, $id);
        self::assertInstanceOf(Campaign::class, $stored);
        self::assertSame('Original subject', $stored->subject);
        $stored->setPaused(false);
        $this->entityManager()->flush();
        $client->request(Request::METHOD_POST, $url, $data);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testAConfiguredTwigTemplateCanBePreviewedAndSavedAsTheAudienceDefault(): void
    {
        $client = $this->loginUser();
        $audience = $this->audience();
        $id = $audience->id;
        $url = '/admin/newsletter/audience/'.$id.'/email-design';
        $crawler = $client->request(Request::METHOD_GET, $url);
        self::assertSelectorExists('form#newsletter-design-form[data-pw-ctrl-s-native="#newsletter-design-save"]');
        self::assertSelectorExists('button#newsletter-design-save[type="submit"][form="newsletter-design-form"]');
        $form = $crawler->filter('form[name="email_design"]')->form();
        $form['email_design[emailLayout]'] = 'twig:pushword';
        $values = $form->getPhpValues();
        $client->request(Request::METHOD_POST, $url, [...$values, 'preview' => '1']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Pushword', $this->previewHtml($client));
        $client->request(Request::METHOD_POST, $url, $values);
        self::assertResponseRedirects($url);
        $stored = $this->entityManager()->find(Audience::class, $id);
        self::assertInstanceOf(Audience::class, $stored);
        self::assertSame('twig:pushword', $stored->emailLayout);
        $client->request(Request::METHOD_GET, $url);
        self::assertSelectorExists('[data-email-presets][open] input:checked');
    }

    public function testPersonalDesignPreviewsAndSavesTheSignatureAndCanBeOverriddenPerCampaign(): void
    {
        $client = $this->loginUser();
        $audience = $this->audience();
        $originalHeader = $audience->headerMarkdown;
        $originalFooter = $audience->footerMarkdown;
        $id = $audience->id;
        $url = '/admin/newsletter/audience/'.$id.'/email-design';
        $crawler = $client->request(Request::METHOD_GET, $url);
        $form = $crawler->filter('form[name="email_design"]')->form();
        $form['email_design[emailLayout]'] = 'personal';
        $form['email_design[signatureMarkdown]'] = '**Robin** [Contact](/contact)';
        $form['email_design[sampleBody]'] = 'Hello %name%.';
        $values = $form->getPhpValues();
        $client->request(Request::METHOD_POST, $url, $values + ['preview' => '1']);
        self::assertResponseIsSuccessful();
        $html = $this->previewHtml($client);
        self::assertStringContainsString('Hello Alex.', $html);
        self::assertStringContainsString('<strong>Robin</strong>', $html);
        self::assertStringNotContainsString('<table', $html);
        self::assertStringContainsString('#unsubscribe', $html);
        self::assertStringNotContainsString('©', $html);
        $this->entityManager()->clear();
        $stored = $this->entityManager()->find(Audience::class, $id);
        self::assertInstanceOf(Audience::class, $stored);
        self::assertSame('simple', $stored->emailLayout);
        self::assertSame('', $stored->signatureMarkdown);

        $client->request(Request::METHOD_POST, $url, $values);
        self::assertResponseRedirects($url);
        $this->entityManager()->clear();
        $stored = $this->entityManager()->find(Audience::class, $id);
        self::assertInstanceOf(Audience::class, $stored);
        self::assertSame('personal', $stored->emailLayout);
        self::assertSame('**Robin** [Contact](/contact)', $stored->signatureMarkdown);
        self::assertSame($originalFooter, $stored->footerMarkdown);
        self::assertFalse($stored->transactional);
        $crawler = $client->request(Request::METHOD_GET, $url);
        self::assertSelectorExists('[data-email-editable][hidden]');
        self::assertSelectorExists('[data-email-personal][open]');
        self::assertSelectorNotExists('[data-email-presets][open]');
        $saved = json_decode($crawler->filter('[data-saved-values]')->attr('data-saved-values') ?? '', true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($saved);
        self::assertCount(4, $saved);

        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/new');
        self::assertSelectorExists('select[name="Campaign[emailLayout]"] option[value="personal"]');
        $token = $crawler->filter('[data-preview-token]')->attr('data-preview-token');
        foreach (['', 'simple', 'personal'] as $layout) {
            $client->request(Request::METHOD_POST, '/admin/newsletter/campaign-preview', [
                '_preview_token' => $token,
                'Campaign' => ['audience' => (string) $id, 'emailLayout' => $layout, 'subject' => 'Subject', 'bodyMarkdown' => 'Campaign body'],
            ]);
            self::assertResponseIsSuccessful();
            $html = $this->previewHtml($client);
            self::assertSame('simple' !== $layout, str_contains($html, '<strong>Robin</strong>'));
            self::assertStringContainsString('#unsubscribe', $html);
        }

        $crawler = $client->request(Request::METHOD_GET, $url);
        $form = $crawler->filter('form[name="email_design"]')->form();
        $form['email_design[emailLayout]'] = 'simple';
        $client->submit($form);
        self::assertResponseRedirects($url);
        $this->entityManager()->clear();
        $stored = $this->entityManager()->find(Audience::class, $id);
        self::assertInstanceOf(Audience::class, $stored);
        self::assertSame('simple', $stored->emailLayout);
        self::assertFalse($stored->emailPersonal);
        self::assertSame('**Robin** [Contact](/contact)', $stored->signatureMarkdown);
        self::assertSame($originalHeader, $stored->headerMarkdown);
        self::assertSame($originalFooter, $stored->footerMarkdown);
        self::assertEmailCount(0);
    }

    public function testAPersonalSignatureCanBeSavedWithoutChangingTheNewsletterDesign(): void
    {
        $client = $this->loginUser();
        $audience = $this->audience();
        $id = $audience->id;
        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/audience/'.$id.'/email-design');
        self::assertSelectorExists('[data-email-personal]:not([open]) textarea[name="email_design[signatureMarkdown]"]');
        $form = $crawler->filter('form[name="email_design"]')->form();
        $form['email_design[signatureMarkdown]'] = '**Robin**';
        $client->submit($form);
        self::assertResponseRedirects();
        $this->entityManager()->clear();
        $stored = $this->entityManager()->find(Audience::class, $id);
        self::assertInstanceOf(Audience::class, $stored);
        self::assertSame('simple', $stored->emailLayout);
        self::assertSame('**Robin**', $stored->signatureMarkdown);
        self::assertEmailCount(0);
    }

    public function testPreviewEndpointsRequireAnEditorAndAValidToken(): void
    {
        $client = self::createClient();
        foreach (['campaign-preview', 'automation-preview', 'automation-test'] as $endpoint) {
            $client->request(Request::METHOD_POST, '/admin/newsletter/'.$endpoint);
            self::assertResponseRedirects('/login');
        }

        $client = $this->loginUser($client);
        foreach (['campaign-preview', 'automation-preview', 'automation-test'] as $endpoint) {
            $client->request(Request::METHOD_POST, '/admin/newsletter/'.$endpoint, ['_preview_token' => 'invalid']);
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        }
    }

    private function automationPanel(KernelBrowser $client): Crawler
    {
        $crawler = $client->request(Request::METHOD_GET, '/admin/newsletter/automation/new');
        self::assertResponseIsSuccessful();
        $step = new Crawler($crawler->filter('[data-prototype]')->attr('data-prototype') ?? '');
        $panel = $step->filter('.pw-newsletter-composer[data-preview-kind="automation"]');
        self::assertCount(1, $panel);

        return $panel;
    }

    private function audience(): Audience
    {
        $audience = new Audience();
        $audience->slug = 'template-preview-'.bin2hex(random_bytes(6));
        $audience->name = 'Template preview audience';
        $audience->mainHost = 'localhost.dev';
        $audience->fromEmail = 'news@example.tld';
        $audience->headerMarkdown = 'Audience header';
        $audience->postalAddress = '12 Baker Street';
        $this->entityManager()->persist($audience);
        $this->entityManager()->flush();
        self::assertIsInt($audience->id);
        $this->audienceIds[] = $audience->id;

        return $audience;
    }

    /** @return array<mixed> */
    private function previewData(KernelBrowser $client): array
    {
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    private function previewHtml(KernelBrowser $client): string
    {
        $data = $this->previewData($client);
        self::assertIsString($data['html']);

        return $data['html'];
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get('doctrine.orm.default_entity_manager');
    }
}
