<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Admin;

use DateTime;
use DateTimeImmutable;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Repository\UserRepository;
use Pushword\Newsletter\Entity\Automation;
use Pushword\Newsletter\Entity\AutomationDelivery;
use Pushword\Newsletter\Entity\AutomationRevision;
use Pushword\Newsletter\Entity\AutomationStep;
use Pushword\Newsletter\Entity\Enrollment;
use Pushword\Newsletter\Entity\TriggerLog;
use Pushword\Newsletter\Tests\AbstractNewsletterTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[Group('integration')]
final class AutomationHistoryTest extends AbstractNewsletterTestCase
{
    public function testCompressedHistoryCanBeComparedWithAndRestoredFromLegacyJson(): void
    {
        $this->loginEditor();
        $automation = $this->createAutomation($this->createAudience(), [['delay' => 10, 'subject' => 'Original']]);
        $revisions = $this->entityManager->getRepository(AutomationRevision::class);
        $original = $revisions->snapshot($automation);
        $body = str_repeat("Café **welcome**\n", 500);
        $step = $automation->getStep(0);
        self::assertNotNull($step);
        $step->bodyMarkdown = $body;
        $this->entityManager->flush();
        $automation->name = 'Renamed';
        $this->entityManager->flush();

        $db = $this->entityManager->getConnection();
        $db->update('newsletter_automation_revision', [
            'settings' => json_encode($original->settings, \JSON_THROW_ON_ERROR),
            'steps' => json_encode($original->steps, \JSON_THROW_ON_ERROR),
        ], ['automation_id' => $automation->id, 'version' => 1]);
        $stored = $db->fetchOne('SELECT steps FROM newsletter_automation_revision WHERE automation_id = ? AND version = 2', [$automation->id]);
        self::assertIsString($stored);
        self::assertLessThan(\strlen($body), \strlen($stored));
        $current = $this->reload($automation);
        self::assertSame($body, $revisions->findFor($current, 2)?->steps[0]['bodyMarkdown']);

        $this->client->request(Request::METHOD_GET, '/admin/newsletter/automation/'.$automation->id.'/history?version=1&compare=2');
        self::assertSelectorTextContains('#main', 'Step body.');
        self::assertSelectorTextContains('#main', 'Café **welcome**');
        $this->client->submitForm('Restore version 1');
        self::assertResponseRedirects();
        $restored = $this->reload($current);
        self::assertSame('Welcome', $restored->name);
        self::assertSame('Step body.', $restored->getStep(0)?->bodyMarkdown);
    }

    public function testStepEditPrunesOnlyTheEditedAutomationsHistory(): void
    {
        $audience = $this->createAudience();
        $automation = $this->createAutomation($audience, [['delay' => 10, 'subject' => 'Original']]);
        $other = $this->createAutomation($audience, []);
        $db = $this->entityManager->getConnection();
        $day = intdiv(time() - 45 * 86400, 86400) * 86400;
        $week = intdiv(time() - 120 * 86400, 604800) * 604800;
        for ($index = 0; $index < 6; ++$index) {
            $automation->name = 'Edit '.$index;
            $other->name = 'Edit '.$index;
            $this->entityManager->flush();
        }

        foreach ([$automation, $other] as $entity) {
            foreach ([$week + 10, $week + 86400, $day + 10, $day + 10] as $index => $timestamp) {
                $db->update('newsletter_automation_revision', ['saved_at' => date('Y-m-d H:i:s', $timestamp)], ['automation_id' => $entity->id, 'version' => $index + 1]);
            }
        }

        $step = $automation->getStep(0);
        self::assertNotNull($step);
        $step->subject = 'Edited';
        $this->entityManager->flush();
        $this->entityManager->flush(); // An unchanged flush must not advance the version.
        self::assertSame(8, $automation->version);
        $revisions = $this->entityManager->getRepository(AutomationRevision::class);
        self::assertSame([7, 6, 5, 4, 2], array_keys($revisions->datesFor($automation)));
        self::assertSame([6, 5, 4, 3, 2, 1], array_keys($revisions->datesFor($other)));
        self::assertNull($revisions->findFor($automation, 1));
        self::assertSame('Edit 0', $revisions->findFor($automation, 2)?->settings['name']);
    }

    public function testAnEditorCanCompareAndRestoreAdminAndApiEdits(): void
    {
        $token = $this->loginEditor();
        $automation = $this->createAutomation($this->createAudience(), [
            ['delay' => 10, 'subject' => 'First'],
            ['delay' => 60, 'subject' => 'Second'],
        ]);
        $path = '/admin/newsletter/automation/'.$automation->id;
        $this->client->request(Request::METHOD_GET, $path);
        self::assertSelectorExists('a[href*="'.$path.'/history"]');
        $edit = $this->client->request(Request::METHOD_GET, $path.'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href*="'.$path.'/history"]');
        $this->client->clickLink('Version history');
        self::assertSelectorTextContains('#main', 'Previous versions will appear here');

        $form = $edit->filter('form[name="Automation"]')->form();
        $form['Automation[steps][0][subject]'] = 'Edited <script>alert(1)</script>';
        $this->client->submit($form);
        self::assertResponseRedirects();
        $api = '/api/newsletter/automation/'.$automation->id;
        $this->client->jsonRequest(Request::METHOD_PATCH, $api, [
            'name' => 'New sequence',
            'steps' => [['subject' => 'Replacement', 'bodyMarkdown' => '**Hi**']],
        ], ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseIsSuccessful();

        $this->client->request(Request::METHOD_GET, $path.'/history');
        self::assertResponseIsSuccessful();
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertSelectorTextContains('#main', 'Edited <script>alert(1)</script>');
        self::assertSelectorNotExists('#main td script');
        self::assertSelectorTextContains('#main', '**Hi**');
        self::assertSelectorTextContains('#main', 'Second');
        self::assertSelectorExists('.pw-newsletter-nav a[aria-current="page"][href$="/automation"]');
        self::assertSelectorTextContains('#main', 'Email 1 · Subject');
        self::assertSelectorTextContains('#main', 'Email 2 · Email number');
        self::assertSelectorTextSame('#main th[scope="row"]:contains("Email 2 · Delay") + td', 'Version 2 1 h');
        $this->client->submitForm('Compare', ['version' => '1', 'compare' => '2'], Request::METHOD_GET);
        self::assertSelectorTextContains('#main th[scope="col"]:nth-child(2)', 'Version 1');
        self::assertSelectorTextContains('#main th[scope="col"]:nth-child(3)', 'Version 2');
        $subject = '#main th[scope="row"]:contains("Email 1 · Subject")';
        self::assertSelectorTextSame($subject.' + td', 'Version 1 First');
        self::assertSelectorTextSame($subject.' + td + td', 'Version 2 Edited <script>alert(1)</script>');
        self::assertSelectorTextNotContains('#main', '**Hi**');
        $this->client->submitForm('Restore version 1');
        self::assertResponseRedirects($path.'/edit', Response::HTTP_SEE_OTHER);
        $this->client->followRedirect();
        self::assertSelectorTextContains('#flash-messages', 'Version restored');
        $saved = $this->reload($automation);
        self::assertSame(4, $saved->version);
        self::assertSame('Welcome', $saved->name);
        self::assertSame('First', $saved->getStep(0)?->subject);
        self::assertSame('Step body.', $saved->getStep(0)->bodyMarkdown);
        self::assertSame('Second', $saved->getStep(1)?->subject);
        self::assertSame(60, $saved->getStep(1)->delayMinutes);
        $this->client->request(Request::METHOD_GET, $path.'/history');
        self::assertSelectorTextContains('#main', '**Hi**');
        $this->client->request(Request::METHOD_GET, $path.'/history?version=1');
        self::assertSelectorTextContains('#main', 'These versions are identical');
        self::assertSelectorNotExists('#main table');
        self::assertSelectorNotExists('#main form[method="post"]');
    }

    public function testTheLayoutOfAnEmailIsComparedInWordsAndRestored(): void
    {
        $this->loginEditor();
        $automation = $this->createAutomation($this->createAudience(), [['delay' => 10, 'subject' => 'First']]);
        $step = $automation->getStep(0);
        self::assertNotNull($step);
        foreach (['framed', 'twig:removed'] as $layout) {
            $step->emailLayout = $layout;
            $this->entityManager->flush();
        }

        self::assertSame(3, $automation->version);
        $history = '/admin/newsletter/automation/'.$automation->id.'/history';
        $row = '#main th[scope="row"]:contains("Email 1 · Design")';
        $this->client->request(Request::METHOD_GET, $history.'?version=1&compare=2');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame($row.' + td', 'Version 1 Use the audience design');
        self::assertSelectorTextSame($row.' + td + td', 'Version 2 With a frame');
        // A preset the site has since removed must not take the history down with it.
        $this->client->request(Request::METHOD_GET, $history.'?version=2');
        self::assertSelectorTextSame($row.' + td + td', 'Current version twig:removed');
        $this->client->submitForm('Restore version 2');
        self::assertResponseRedirects();
        self::assertSame('framed', $this->reload($automation)->getStep(0)?->emailLayout);

        // Saved before emails had a layout of their own.
        $revisions = $this->entityManager->getRepository(AutomationRevision::class);
        $current = $this->reload($automation);
        $steps = $revisions->findFor($current, 1)->steps ?? [];
        unset($steps[0]['emailLayout']);
        $this->entityManager->getConnection()->update('newsletter_automation_revision', ['steps' => json_encode($steps, \JSON_THROW_ON_ERROR)], ['automation_id' => $current->id, 'version' => 1]);
        $this->entityManager->clear();
        $this->client->request(Request::METHOD_GET, $history.'?version=1');
        self::assertSelectorTextSame($row.' + td', 'Version 1 Use the audience design');
        $this->client->submitForm('Restore version 1');
        self::assertResponseRedirects();
        self::assertNull($this->reload($current)->getStep(0)?->emailLayout);
    }

    public function testARestorationSaysWhereItComesFromUntilTheNextEditAndCanBeUndone(): void
    {
        $this->loginEditor();
        $automation = $this->createAutomation($this->createAudience(), [['delay' => 10, 'subject' => 'First']]);
        $step = $automation->getStep(0);
        self::assertNotNull($step);
        $step->subject = 'Second';
        $this->entityManager->flush();

        $history = '/admin/newsletter/automation/'.$automation->id.'/history';
        $this->client->request(Request::METHOD_GET, $history);
        self::assertSelectorTextNotContains('#main', 'Restored from');
        $stale = $this->client->getCrawler()->selectButton('Restore version 1')->form();
        $this->client->submit($stale);
        $this->client->followRedirect();
        $undo = $this->client->getCrawler()->filter('#flash-messages form')->form();
        self::assertSame(1, $this->reload($automation)->restoredFrom);

        $this->client->request(Request::METHOD_GET, $history);
        self::assertSelectorTextContains('#compare option[value=""]', 'Current version · Restored from version 1');
        $stale['revision'] = '3';
        $this->client->submit($stale);
        $this->client->followRedirect();
        self::assertSelectorTextContains('#flash-messages', 'These versions are identical');
        self::assertSame(3, $this->reload($automation)->version);

        $this->client->submit($undo);
        self::assertResponseRedirects('/admin/newsletter/automation/'.$automation->id.'/edit', Response::HTTP_SEE_OTHER);
        $undone = $this->reload($automation);
        self::assertSame(['Second', 2, 4], [$undone->getStep(0)?->subject, $undone->restoredFrom, $undone->version]);

        // Only a step changes: the automation itself has nothing else to write.
        $step = $undone->getStep(0);
        self::assertNotNull($step);
        $step->subject = 'Fifth';
        $this->entityManager->flush();
        self::assertNull($this->reload($automation)->restoredFrom);
        $crawler = $this->client->request(Request::METHOD_GET, $history);
        self::assertSelectorTextSame('#compare option[value=""]', 'Current version');
        self::assertStringEndsWith('Restored from version 2', $crawler->filter('#version option[value="4"]')->text());
        self::assertStringEndsWith('Restored from version 1', $crawler->filter('#version option[value="3"]')->text());
        self::assertStringNotContainsString('Restored', $crawler->filter('#version option[value="2"]')->text());
    }

    public function testAnEditedEmailIsReadAsItsSubscribersSeeIt(): void
    {
        $this->loginEditor();
        $automation = $this->createAutomation($this->createAudience(), [['delay' => 0, 'subject' => 'Welcome']]);
        $step = $automation->getStep(0);
        self::assertNotNull($step);
        foreach ([
            2 => "We walk **every Saturday**.\n\n[See the dates](/old)",
            3 => "We walk **every Sunday**.\n\n[See the dates](/new)",
            4 => "```newsletter-block\nbroken\n```",
            5 => '*Hello*',
            6 => '_Hello_',
            7 => 'Bye [now](/a)',
            8 => 'Bye [now](/b)',
        ] as $version => $body) {
            $step->bodyMarkdown = $body;
            $step->delayMinutes = 2 === $version ? 0 : 3 * 1440 + 2 * 60 + 15;
            $this->entityManager->flush();
            self::assertSame($version, $automation->version);
        }

        $history = '/admin/newsletter/automation/'.$automation->id.'/history';
        $this->client->request(Request::METHOD_GET, $history.'?version=2&compare=3');
        self::assertSelectorTextSame('.version-page del strong', 'Saturday');
        self::assertSelectorTextSame('.version-page ins strong', 'Sunday');
        self::assertAnySelectorTextContains('.version-page', '/new');
        self::assertAnySelectorTextContains('details', '**every Saturday**');
        $delay = '#main th[scope="row"]:contains("Email 1 · Delay")';
        self::assertSelectorTextSame($delay.' + td', 'Version 2 Send immediately');
        self::assertSelectorTextSame($delay.' + td + td', 'Version 3 3 d 2 h 15 min');

        // A block that no longer reads leaves both sources side by side.
        $body = '#main th[scope="row"]:contains("Email 1 · Body")';
        $this->client->request(Request::METHOD_GET, $history.'?version=3&compare=4');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.version-page');
        self::assertSelectorTextContains($body.' + td', '**every Sunday**');
        self::assertSelectorTextContains($body.' + td + td', 'broken');

        // So does an edit that changes nothing to read.
        $this->client->request(Request::METHOD_GET, $history.'?version=5&compare=6');
        self::assertSelectorNotExists('.version-page');
        self::assertSelectorTextSame($body.' + td', 'Version 5 *Hello*');
        self::assertSelectorTextSame($body.' + td + td', 'Version 6 _Hello_');

        $this->client->request(Request::METHOD_GET, $history.'?version=6&compare=7');
        self::assertSelectorTextSame('.version-page del', 'Hello');
        self::assertSelectorCount(1, '.version-page');

        // The text reads the same, the address behind it does not.
        $this->client->request(Request::METHOD_GET, $history.'?version=7');
        self::assertSelectorTextSame('.version-page', 'Bye now');
        self::assertAnySelectorTextContains('.version-page', '/b');
    }

    public function testAChangedImageTextAndARuleNoLongerReadAreStillShown(): void
    {
        $this->loginEditor();
        $automation = $this->createAutomation($this->createAudience(), [['delay' => 0, 'subject' => 'Welcome']]);
        $step = $automation->getStep(0);
        self::assertNotNull($step);
        $step->bodyMarkdown = '![Old view](https://example.tld/view.jpg)';
        $this->entityManager->flush();
        $step->bodyMarkdown = '![New view](https://example.tld/view.jpg)';
        $automation->stopWhen = [['field' => 'forgotten', 'op' => 'has', 'value' => 'x']];
        $this->entityManager->flush();

        $this->client->request(Request::METHOD_GET, '/admin/newsletter/automation/'.$automation->id.'/history?version=2');
        self::assertResponseIsSuccessful();
        self::assertAnySelectorTextContains('p.version-page', 'New view');
        self::assertSelectorTextContains('#main th[scope="row"]:contains("Stop when") + td + td pre', '"field": "forgotten"');
    }

    public function testStepEditsAreGroupedAndRestoringKeepsDeliveryProgress(): void
    {
        $this->loginEditor();
        $audience = $this->createAudience();
        $contact = $this->createContact($audience, 'reader@example.com');
        $automation = $this->createAutomation($audience, [['delay' => 10, 'subject' => 'Welcome']]);
        $enrollment = new Enrollment($contact, $automation, new DateTimeImmutable(), 123);
        $this->entityManager->persist($enrollment);
        $this->entityManager->persist(AutomationDelivery::sent($enrollment, 'Welcome'));
        $this->entityManager->persist(new TriggerLog($automation, 123));
        $enrollment->advance(new DateTimeImmutable('+1 day'));
        $step = $automation->getStep(0);
        self::assertNotNull($step);
        $identity = $step->getUtmId();
        $this->entityManager->flush();
        $revisions = $this->entityManager->getRepository(AutomationRevision::class);
        self::assertSame(0, $revisions->count(['automation' => $automation]));

        $step->bodyMarkdown = 'Edited body';
        $this->entityManager->flush();
        self::assertSame(2, $automation->version);
        $another = new AutomationStep();
        $another->subject = 'Before';
        $step->position = 1;
        $step->delayMinutes = 90;
        $automation->addStep($another);
        $this->entityManager->flush();
        $automation->removeStep($step);
        $this->entityManager->flush();
        self::assertSame([3, 2, 1], array_keys($revisions->datesFor($automation)));
        self::assertSame('Edited body', $revisions->findFor($automation, 2)?->steps[0]['bodyMarkdown']);
        self::assertSame('Welcome', $revisions->findFor($automation, 3)?->steps[1]['subject']);
        $this->client->request(Request::METHOD_GET, '/admin/newsletter/automation/'.$automation->id.'/history?version=1');
        $this->client->submitForm('Restore version 1');
        self::assertResponseRedirects();
        $saved = $this->reload($automation);
        self::assertSame(5, $saved->version);
        self::assertSame(1, $saved->countSteps());
        self::assertSame($identity, $saved->getStep(0)?->getUtmId());
        self::assertSame(10, $saved->getStep(0)->delayMinutes);
        self::assertSame(1, $this->entityManager->find(Enrollment::class, $enrollment->id)?->position);
        self::assertSame(1, $this->entityManager->getRepository(TriggerLog::class)->count(['automation' => $saved]));
        self::assertSame(1, $this->entityManager->getRepository(AutomationDelivery::class)->count(['automation' => $saved]));
        self::assertEmailCount(0);
    }

    public function testSettingsAreRestoredTogetherWithoutReplacingUnchangedSteps(): void
    {
        $this->loginEditor();
        $original = $this->createAudience();
        $original->name = 'Original audience';
        $replacement = $this->createAudience();
        $trigger = [['field' => 'slug', 'op' => 'startsWith', 'value' => 'tips/']];
        $recipients = [['field' => 'locale', 'op' => '=', 'value' => 'fr']];
        $stop = [['field' => 'tag', 'op' => 'has', 'value' => 'finished']];
        $start = new DateTimeImmutable('2024-01-03 14:15:16');
        $automation = $this->createPageAutomation($original, ['localhost.dev'], $trigger, $recipients, activeFrom: $start);
        $automation->stopWhen = $stop;
        $automation->enabled = false;
        $automation->transactional = true;
        $automation->omitPostalAddress = true;
        $this->entityManager->flush();
        $stepId = $automation->getStep(0)?->id;
        $automation->audience = $replacement;
        $automation->source = 'contact';
        $automation->enabled = true;
        $automation->transactional = false;
        $automation->omitPostalAddress = false;
        $automation->hosts = [];
        $automation->triggerWhen = [];
        $automation->recipientWhen = [];
        $automation->stopWhen = [];
        $automation->activeFrom = new DateTimeImmutable();
        $this->entityManager->flush();
        $history = '/admin/newsletter/automation/'.$automation->id.'/history';
        $this->client->request(Request::METHOD_GET, $history.'?version=2&compare=2');
        self::assertSelectorTextContains('#main', 'These versions are identical');
        self::assertSelectorNotExists('#main table');
        self::assertSelectorExists('#main form[action$="/history/2/restore"]');
        $this->client->request(Request::METHOD_GET, $history.'?version=1&compare=2');
        self::assertSelectorTextContains('#restore-hint', 'The automation will be active.');
        $this->client->request(Request::METHOD_GET, $history);
        self::assertSelectorTextContains('#main', 'Original audience');
        self::assertSelectorTextContains('#main', 'Test audience');
        self::assertSelectorTextContains('#main', 'Trigger when');
        self::assertSelectorTextSame('#main th[scope="row"]:contains("Event") + td', 'Version 2 Page publication');
        self::assertSelectorTextSame('#main th[scope="row"]:contains("Event") + td + td', 'Current version Contact event');
        self::assertSelectorTextContains('#main', 'January 3, 2024');
        self::assertSelectorTextSame('#main th[scope="row"]:contains("Trigger when") + td', 'Version 2 Page address starts with “tips/”');
        self::assertSelectorTextSame('#main th[scope="row"]:contains("Subscriber filters") + td', 'Version 2 Language is “fr”');
        self::assertSelectorTextSame('#main th[scope="row"]:contains("Subscriber filters") + td + td', 'Current version No condition — everything matches.');
        self::assertSelectorTextSame('#main th[scope="row"]:contains("Stop when") + td', 'Version 2 Tags include “finished”');
        self::assertSelectorTextSame('#main th[scope="row"]:contains("Hosts") + td', 'Version 2 localhost.dev');
        self::assertSelectorTextSame('#main th[scope="row"]:contains("Hosts") + td + td', 'Current version Every site');
        self::assertSelectorNotExists('#main td pre');
        self::assertSelectorTextContains('#main', 'Yes');
        self::assertSelectorTextContains('#main', 'No');
        self::assertSelectorTextContains('#restore-hint', 'The automation will be paused.');
        $this->client->submitForm('Restore version 2');
        self::assertResponseRedirects('/admin/newsletter/automation/'.$automation->id.'/edit', Response::HTTP_SEE_OTHER);
        $saved = $this->reload($automation);
        self::assertSame($original->id, $saved->audience?->id);
        self::assertFalse($saved->enabled);
        self::assertTrue($saved->transactional);
        self::assertTrue($saved->omitPostalAddress);
        self::assertSame('page', $saved->source);
        self::assertSame(['localhost.dev'], $saved->hosts);
        self::assertSame($trigger, $saved->triggerWhen);
        self::assertSame($recipients, $saved->recipientWhen);
        self::assertSame($stop, $saved->stopWhen);
        self::assertEquals($start, $saved->activeFrom);
        self::assertSame($stepId, $saved->getStep(0)?->id);
    }

    public function testChangingOnlyTheDelayOrPositionArchivesThePreviousStep(): void
    {
        $automation = $this->createAutomation($this->createAudience(), []);
        $step = new AutomationStep();
        $step->subject = 'Order';
        $identity = $step->getUtmId();
        self::assertStringStartsWith('automationstep-', $identity);
        $automation->addStep($step);
        $this->entityManager->flush();
        $step->position = 2;
        $this->entityManager->flush();
        $step->delayMinutes = 75;
        $this->entityManager->flush();
        $revisions = $this->entityManager->getRepository(AutomationRevision::class);
        self::assertSame(0, $revisions->findFor($automation, 2)?->steps[0]['position']);
        $saved = $revisions->findFor($automation, 3);
        self::assertNotNull($saved);
        self::assertSame(2, $saved->steps[0]['position']);
        self::assertSame(0, $saved->steps[0]['delayMinutes']);
        $saved->restore($automation->audience);
        $this->entityManager->flush();
        $restored = $this->reload($automation)->getStep(0);
        self::assertNotNull($restored);
        self::assertSame(2, $restored->position);
        self::assertSame(0, $restored->delayMinutes);
        self::assertSame($identity, $restored->getUtmId());
    }

    public function testIdenticalApiReplacementAndTrackingDoNotCreateVersions(): void
    {
        $token = $this->loginEditor();
        $automation = $this->createAutomation($this->createAudience(), [['delay' => 10, 'subject' => 'Welcome']]);
        self::assertSame('automation-'.$automation->id, $automation->getUtmId());
        $this->entityManager->flush();
        $this->client->jsonRequest(Request::METHOD_PATCH, '/api/newsletter/automation/'.$automation->id, [
            'steps' => [['subject' => 'Welcome', 'delayMinutes' => 10, 'bodyMarkdown' => 'Step body.']],
        ], ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseIsSuccessful();
        $saved = $this->reload($automation);
        self::assertSame(1, $saved->version);
        self::assertSame(0, $this->entityManager->getRepository(AutomationRevision::class)->count(['automation' => $saved]));
    }

    public function testEmptySequenceCanBeRestoredAndItsHistoryIsDeletedWithIt(): void
    {
        $this->loginEditor();
        $automation = $this->createAutomation($this->createAudience(), []);
        $step = new AutomationStep();
        $step->subject = 'Only mail';
        $automation->addStep($step);
        $this->entityManager->flush();
        $id = $automation->id;
        $this->client->request(Request::METHOD_GET, '/admin/newsletter/automation/'.$id.'/history');
        $body = '#main th[scope="row"]:contains("Email 1 · Body")';
        self::assertSelectorTextSame($body.' + td', 'Version 1 Not present');
        self::assertSelectorTextSame($body.' + td + td', 'Current version Empty');
        self::assertSelectorTextSame('#main th:contains("Delay") + td + td', 'Current version Send immediately');
        $this->client->submitForm('Restore version 1');
        $saved = $this->reload($automation);
        self::assertSame(0, $saved->countSteps());
        $revisions = $this->entityManager->getRepository(AutomationRevision::class);
        self::assertSame([2, 1], array_keys($revisions->datesFor($saved)));
        $this->entityManager->remove($saved);
        $this->entityManager->flush();
        self::assertSame(0, $revisions->count(['automation' => $id]));
    }

    public function testRestoreRejectsForgedAndStaleFormsAndUnknownVersions(): void
    {
        $this->loginEditor();
        $automation = $this->createAutomation($this->createAudience(), []);
        $path = '/admin/newsletter/automation/'.$automation->id;
        $edit = $this->client->request(Request::METHOD_GET, $path.'/edit')->filter('form[name="Automation"]')->form();
        $automation = $this->reload($automation);
        $automation->name = 'Second';
        $this->entityManager->flush();
        $form = $this->client->request(Request::METHOD_GET, $path.'/history')->selectButton('Restore version 1')->form();
        $this->client->request(Request::METHOD_GET, $path.'/history/1/restore');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->client->request(Request::METHOD_POST, $path.'/history');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->client->request(Request::METHOD_POST, $path.'/history/1/restore', ['revision' => '2']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request(Request::METHOD_GET, $path.'/history?version=2');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->client->request(Request::METHOD_GET, $path.'/history?compare=34');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $automation = $this->reload($automation);
        $automation->name = 'Latest';
        $this->entityManager->flush();
        $this->client->submit($form);
        self::assertResponseRedirects($path.'/history?version=1', Response::HTTP_SEE_OTHER);
        $this->client->followRedirect();
        self::assertSelectorTextContains('#flash-messages', 'This automation has changed');
        $this->client->submit($edit);
        self::assertSelectorTextContains('#main', 'This automation has changed');
        self::assertSame('Latest', $this->reload($automation)->name);
    }

    public function testADeletedAudienceCannotBeRestored(): void
    {
        $this->loginEditor();
        $original = $this->createAudience();
        $replacement = $this->createAudience();
        $automation = $this->createAutomation($original, []);
        $automation->audience = $replacement;
        $this->entityManager->flush();
        $automation->enabled = false;
        $this->entityManager->remove($original);
        $this->entityManager->flush();
        $history = '/admin/newsletter/automation/'.$automation->id.'/history';
        $this->client->request(Request::METHOD_GET, $history.'?version=2&compare=1');
        self::assertResponseIsSuccessful();
        $this->client->request(Request::METHOD_GET, $history.'?version=1');
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Restore version 1');
        self::assertResponseRedirects($history.'?version=1', Response::HTTP_SEE_OTHER);
        self::assertSame($replacement->id, $this->reload($automation)->audience?->id);
    }

    public function testRestoreRejectsAnUnavailableTriggerSource(): void
    {
        $this->loginEditor();
        $automation = $this->createAutomation($this->createAudience(), []);
        $automation->source = 'removed';
        $this->entityManager->flush();
        $automation->source = 'contact';
        $this->entityManager->flush();
        $history = '/admin/newsletter/automation/'.$automation->id.'/history';
        $this->client->request(Request::METHOD_GET, $history);
        $this->client->submitForm('Restore version 2');
        self::assertResponseRedirects($history.'?version=2', Response::HTTP_SEE_OTHER);
        $this->client->followRedirect();
        self::assertSelectorTextContains('#flash-messages', 'This version can no longer be restored');
        $saved = $this->reload($automation);
        self::assertSame('contact', $saved->source);
        self::assertSame(3, $saved->version);
    }

    #[DataProvider('writers')]
    public function testConcurrentWritesRollBackTheArchiveAndTheSteps(bool $restore): void
    {
        $token = $this->loginEditor();
        $automation = $this->createAutomation($this->createAudience(), [['delay' => 0, 'subject' => 'Original']]);
        $automation->name = 'Second version';
        $this->entityManager->flush();
        $step = $automation->getStep(0);
        self::assertNotNull($step);
        $step->subject = 'Latest';
        $this->entityManager->flush();
        $connection = $this->entityManager->getConnection();
        // Both archives would be in the same weekly bucket if the write succeeded.
        $connection->update('newsletter_automation_revision', ['saved_at' => '2024-01-01 10:00:00'], ['automation_id' => $automation->id]);
        $history = '/admin/newsletter/automation/'.$automation->id.'/history';
        $this->client->request(Request::METHOD_GET, $history.'?version=1');
        $events = $this->entityManager->getEventManager();
        $writer = new readonly class($automation->id) {
            public function __construct(private ?int $id)
            {
            }

            public function onFlush(OnFlushEventArgs $event): void
            {
                $event->getObjectManager()->getConnection()->executeStatement('UPDATE newsletter_automation SET version = version + 1 WHERE id = ?', [$this->id]);
            }
        };
        $events->addEventListener([Events::onFlush], $writer);

        try {
            if ($restore) {
                $this->client->submitForm('Restore version 1');
                self::assertResponseRedirects($history.'?version=1', Response::HTTP_SEE_OTHER);
            } else {
                $this->client->jsonRequest(Request::METHOD_PATCH, '/api/newsletter/automation/'.$automation->id, [
                    'steps' => [['subject' => 'Concurrent']],
                ], ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
                self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
                self::assertJsonStringEqualsJsonString('{"error":"revision_mismatch"}', (string) $this->client->getResponse()->getContent());
            }
        } finally {
            $events->removeEventListener([Events::onFlush], $writer);
        }

        self::assertSame(['Latest'], $connection->fetchFirstColumn('SELECT subject FROM newsletter_automation_step WHERE automation_id = ?', [$automation->id]));
        self::assertSame([1, 2], $connection->fetchFirstColumn('SELECT version FROM newsletter_automation_revision WHERE automation_id = ? ORDER BY version', [$automation->id]));
    }

    /** @return iterable<string, array{bool}> */
    public static function writers(): iterable
    {
        yield 'restore' => [true];
        yield 'API' => [false];
    }

    public function testTheSameVersionNumberIsScopedToItsAutomationAndLoadedState(): void
    {
        $audience = $this->createAudience();
        $first = $this->createAutomation($audience, []);
        $second = $this->createAutomation($audience, []);
        $first->name = 'One';
        $second->name = 'Two';
        $this->entityManager->flush();
        $first->name = 'First automation';
        $second->name = 'Second automation';
        $this->entityManager->flush();

        $revisions = $this->entityManager->getRepository(AutomationRevision::class);
        self::assertSame('One', $revisions->findFor($first, 2)?->settings['name']);
        self::assertSame('Two', $revisions->findFor($second, 2)?->settings['name']);
        $current = $this->reload($second);
        $current->enabled = false;
        $this->entityManager->flush();
        self::assertNull($revisions->findFor($second, 3));
        self::assertSame([2, 1], array_keys($revisions->datesFor($second)));
        self::assertSame([3, 2, 1], array_keys($revisions->datesFor($current)));
    }

    public function testMaintenanceWritesDoNotHideOtherEditsInTheSameFlush(): void
    {
        $audience = $this->createAudience();
        $first = $this->createAutomation($audience, []);
        $second = $this->createAutomation($audience, []);
        $first->updatedAt = new DateTime('2024-01-03');
        $second->updatedAt = new DateTime('2024-02-04');
        $this->entityManager->flush();
        $first->updatedAt = new DateTime('2024-03-05');
        $second->enabled = false;
        $this->entityManager->flush();
        $revisions = $this->entityManager->getRepository(AutomationRevision::class);
        self::assertSame([], $revisions->datesFor($first));
        $dates = $revisions->datesFor($second);
        self::assertSame([2], array_keys($dates));
        self::assertSame('2024-02-04', $dates[2]->format('Y-m-d'));
        self::assertNotSame('2024-02-04', $second->updatedAt?->format('Y-m-d'));
        $this->entityManager->flush();
        self::assertSame(3, $second->version);
    }

    private function loginEditor(): string
    {
        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'admin@example.tld']);
        self::assertNotNull($user);
        self::assertNotNull($user->apiToken);
        $this->client->loginUser($user);

        return $user->apiToken;
    }

    private function reload(Automation $automation): Automation
    {
        $this->entityManager->clear();
        $saved = $this->entityManager->find(Automation::class, $automation->id);
        self::assertNotNull($saved);

        return $saved;
    }
}
