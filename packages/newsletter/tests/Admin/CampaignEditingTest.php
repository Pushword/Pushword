<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Admin;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Entity\LiveEditingState;
use Pushword\Core\Repository\UserRepository;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Newsletter\Entity\Campaign;
use Pushword\Newsletter\Service\NewsletterLiveEditing;
use Pushword\Newsletter\Tests\AbstractNewsletterTestCase;
use Symfony\Component\HttpFoundation\Request;

#[Group('integration')]
final class CampaignEditingTest extends AbstractNewsletterTestCase
{
    public function testTheSchedulingPanelCanBeToggledAndStartsOpen(): void
    {
        $this->loginEditor();
        $campaign = $this->createCampaign($this->createAudience());

        $page = $this->client->request(Request::METHOD_GET, '/admin/newsletter/campaign/'.$campaign->id.'/edit');
        self::assertResponseIsSuccessful();
        $body = $page->filter('#Campaign_scheduledAt')->closest('.form-fieldset-body.collapse.show');
        self::assertNotNull($body);
        $id = $body->attr('id');
        self::assertNotNull($id);
        self::assertSelectorTextContains('a[data-bs-toggle="collapse"][aria-expanded="true"][aria-controls="'.$id.'"][href="#'.$id.'"]', 'Prepare to send');
    }

    public function testCoeditingFollowsTheAudienceSiteAndRequiresAValidForm(): void
    {
        $this->loginEditor();
        $campaign = $this->createCampaign($this->createAudience(mainHost: 'admin-block-editor.test'));
        $url = '/admin/newsletter/campaign/'.$campaign->id.'/edit';
        $this->client->request(Request::METHOD_GET, $url);
        self::assertSelectorExists('[data-pw-page-draft]:not([data-auto-join])');

        $site = self::getContainer()->get(SiteRegistry::class)->get('admin-block-editor.test');
        $site->setCustomProperty('admin_collaboration_by_default', true);

        $page = $this->client->request(Request::METHOD_GET, $url);
        self::assertSelectorExists('[data-pw-page-draft][data-auto-join]:not([data-buffered])');
        $form = $page->selectButton('Save changes')->form();
        $form['Campaign[subject]'] = '';
        $form['Campaign[workingTitle]'] = '';
        $this->client->submit($form);
        self::assertSelectorExists('[data-pw-page-draft]:not([data-auto-join])');
    }

    public function testShortcutSavesAndRejectsAnOlderForm(): void
    {
        $this->loginEditor();
        $campaign = $this->createCampaign($this->createAudience());
        $id = $campaign->id;
        $version = $campaign->version;
        $url = '/admin/newsletter/campaign/'.$id.'/edit';
        $page = $this->client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[data-pw-ctrl-s-form] [data-pw-ctrl-s-submit]');
        self::assertSelectorExists('input[data-pw-draft-revision="X-Pushword-Campaign-Revision"]');
        $form = $page->selectButton('Save changes')->form();
        $form['Campaign[subject]'] = 'Saved with the shortcut';

        $headers = ['HTTP_HX_REQUEST' => 'true'];
        $this->client->submit($form, serverParameters: $headers);
        self::assertResponseStatusCodeSame(204);
        $revision = $this->client->getResponse()->headers->get('X-Pushword-Campaign-Revision');
        self::assertSame((string) ($version + 1), $revision);

        $form['Campaign[subject]'] = 'Stale subject';
        $this->client->submit($form, serverParameters: $headers);
        self::assertResponseStatusCodeSame(409);
        $this->entityManager->clear();
        $saved = $this->entityManager->find(Campaign::class, $id);
        self::assertNotNull($saved);
        self::assertSame('Saved with the shortcut', $saved->subject);

        $form['Campaign[_pwRevision]'] = $revision;
        $form['Campaign[subject]'] = '';
        $form['Campaign[workingTitle]'] = '';
        $this->client->submit($form, serverParameters: $headers);
        self::assertResponseStatusCodeSame(422);

        $this->client->submit($form);
        self::assertSelectorExists('form[data-pw-ctrl-s-form]');

        $form['Campaign[subject]'] = 'Saved with the button';
        $this->client->submit($form);
        self::assertResponseRedirects();
        self::assertResponseNotHasHeader('X-Pushword-Campaign-Revision');
        self::assertEmailCount(0);
    }

    public function testAgentCannotOverwriteOrDeleteAnAdminSaveWithAnOlderRevision(): void
    {
        $bearer = $this->loginEditor();
        $campaign = $this->createCampaign($this->createAudience());
        $id = $campaign->id;
        $api = '/api/newsletter/campaign/'.$id;
        $agent = ['HTTP_AUTHORIZATION' => 'Bearer '.$bearer];
        $this->client->request(Request::METHOD_GET, $api, server: $agent);
        self::assertResponseIsSuccessful();
        $revision = $this->client->getResponse()->headers->get('ETag');
        self::assertNotNull($revision);
        self::assertSame(sprintf('"%d-%d"', $id, $campaign->version), $revision);
        self::assertSame($revision, $this->body()['revision']);

        $this->client->request(Request::METHOD_HEAD, $api, server: $agent + ['HTTP_IF_MATCH' => $revision]);
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('ETag', $revision);

        $form = $this->client->request(Request::METHOD_GET, '/admin/newsletter/campaign/'.$id.'/edit')
            ->selectButton('Save changes')->form();
        $form['Campaign[subject]'] = 'Admin subject';
        $form['Campaign[bodyMarkdown]'] = 'Admin body';
        $this->client->submit($form, serverParameters: ['HTTP_HX_REQUEST' => 'true']);
        self::assertResponseStatusCodeSame(204);

        $currentRevision = null;
        foreach ([Request::METHOD_PATCH, Request::METHOD_DELETE] as $method) {
            $change = Request::METHOD_PATCH === $method ? ['bodyMarkdown' => 'Agent body'] : [];
            $this->client->jsonRequest($method, $api, $change, $agent);
            self::assertResponseStatusCodeSame(428);

            $this->client->jsonRequest($method, $api, $change, $agent + ['HTTP_IF_MATCH' => $revision]);
            self::assertResponseStatusCodeSame(409);
            $conflict = $this->body();
            self::assertSame('revision_mismatch', $conflict['error']);
            self::assertSame($revision, $conflict['your_revision']);
            $currentRevision = $conflict['current_revision'];
            self::assertIsString($currentRevision);
            self::assertNotSame($revision, $currentRevision);
            self::assertIsArray($conflict['current']);
            self::assertSame($currentRevision, $conflict['current']['revision']);
            self::assertSame('Admin subject', $conflict['current']['subject']);
            self::assertSame('Admin body', $conflict['current']['bodyMarkdown']);
        }

        $this->client->jsonRequest(Request::METHOD_PATCH, $api, ['preheader' => 'Agent preheader'], $agent + ['HTTP_IF_MATCH' => $currentRevision]);
        self::assertResponseIsSuccessful();
        $saved = $this->body();
        self::assertSame('Admin subject', $saved['subject']);
        self::assertSame('Admin body', $saved['bodyMarkdown']);
        self::assertSame('Agent preheader', $saved['preheader']);
        self::assertIsString($saved['revision']);
        self::assertSame($saved['revision'], $this->client->getResponse()->headers->get('ETag'));
        self::assertNotSame($currentRevision, $saved['revision']);

        $this->client->request(Request::METHOD_DELETE, $api, server: $agent + ['HTTP_IF_MATCH' => $saved['revision']]);
        self::assertResponseStatusCodeSame(204);
        $this->client->request(Request::METHOD_GET, $api, server: $agent);
        self::assertResponseStatusCodeSame(404);
    }

    public function testBrowserAndAgentShareOneDraftUntilTheCampaignIsScheduled(): void
    {
        $bearer = $this->loginEditor();
        $audience = $this->createAudience();
        $campaign = $this->createCampaign($audience);
        $other = $this->createCampaign($audience);
        $campaign->bodyMarkdown = 'Initial text';
        $this->entityManager->flush();

        $id = $campaign->id;
        $existingRoom = new LiveEditingState('newsletter-campaign:'.$id, (string) $campaign->version);
        $this->entityManager->persist($existingRoom);
        $this->entityManager->flush();

        $page = $this->client->request(Request::METHOD_GET, '/admin/newsletter/campaign/'.$id.'/edit');
        self::assertResponseIsSuccessful();
        $controls = $page->filter('.page-actions [data-pw-page-draft]');
        $url = $controls->attr('data-url');
        $token = $controls->attr('data-token');
        self::assertIsString($url);
        self::assertIsString($token);
        $browser = ['HTTP_X_COLLABORATION_TOKEN' => $token, 'HTTP_X_COLLABORATION_TAB' => bin2hex(random_bytes(16))];
        $api = '/api/newsletter/campaign/'.$id.'/draft';
        $agent = ['HTTP_AUTHORIZATION' => 'Bearer '.$bearer];

        try {
            $this->client->jsonRequest(Request::METHOD_POST, $url, ['after' => 0]);
            self::assertResponseStatusCodeSame(403);
            self::assertSame('invalid_token', $this->body()['error']);
            $this->client->jsonRequest(Request::METHOD_POST, $url, ['after' => 0], $browser);
            self::assertResponseIsSuccessful();
            $room = $this->body();
            self::assertSame($existingRoom->room, $room['room']);
            self::assertSame('Initial text', $room['baseline']);
            self::assertSame((string) $campaign->version, $room['revision']);

            $this->client->jsonRequest(Request::METHOD_POST, $api, ['after' => 0], $agent);
            self::assertResponseIsSuccessful();
            self::assertSame($room['room'], $this->body()['room']);
            $this->client->request(Request::METHOD_GET, $url);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
            $presence = $this->body();
            self::assertSame((string) $campaign->version, $presence['revision']);
            self::assertTrue($presence['collaborative']);
            self::assertIsArray($presence['participants']);
            self::assertSame([true], array_column($presence['participants'], 'api'));
            $this->client->request(Request::METHOD_GET, '/admin/newsletter/campaign/'.$other->id.'/draft');
            self::assertResponseIsSuccessful();
            self::assertFalse($this->body()['collaborative']);

            // A Markdown Yjs snapshot based on the deterministic seed "Initial text".
            $edit = [
                'room' => $room['room'],
                'after' => 0,
                'content' => 'First live edit',
                'snapshot' => 'AgECAMQBCgELDkZpcnN0IGxpdmUgZWRpAgEAAQEEYm9keQuEAQoBdAEBAQAL',
            ];
            $this->client->jsonRequest(Request::METHOD_POST, $api, $edit, $agent);
            self::assertResponseIsSuccessful();
            self::assertTrue($this->body()['accepted']);
            $this->entityManager->clear();
            $saved = $this->entityManager->find(Campaign::class, $id);
            self::assertNotNull($saved);
            self::assertSame('First live edit', $saved->bodyMarkdown);
            self::assertTrue($saved->isDraft());
            self::assertSame('Hello', $saved->subject);

            $snapshot = $this->client->request(Request::METHOD_GET, '/admin/newsletter/campaign/'.$id.'/edit', ['_pw_form_snapshot' => '1']);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('form[data-pw-revision-snapshot]');
            self::assertSelectorNotExists('[data-pw-page-draft]');
            self::assertSame('First live edit', $snapshot->filter('textarea[name="Campaign[bodyMarkdown]"]')->text(normalizeWhitespace: false));
            self::assertSame((string) $saved->version, $snapshot->filter('[data-pw-draft-revision]')->attr('value'));

            $this->client->jsonRequest(Request::METHOD_POST, $url, ['room' => $room['room'], 'after' => 0], $browser);
            self::assertResponseIsSuccessful();
            self::assertSame($edit['snapshot'], $this->body()['snapshot']);
            self::assertSame((string) $saved->version, $this->body()['revision']);

            $this->entityManager->clear();
            $saved = $this->entityManager->find(Campaign::class, $id);
            self::assertNotNull($saved);
            $saved->schedule(new DateTimeImmutable('+1 day'));
            $this->entityManager->flush();
            $this->client->jsonRequest(Request::METHOD_POST, $api, ['after' => 0], $agent);
            self::assertResponseStatusCodeSame(409);
            self::assertSame('not_editable', $this->body()['error']);
            $this->client->request(Request::METHOD_GET, '/admin/newsletter/campaign/'.$id.'/edit');
            self::assertSelectorNotExists('[data-pw-page-draft]');
        } finally {
            $this->client->request(Request::METHOD_DELETE, $url, server: $browser);
            $this->entityManager->getConnection()->delete('live_editing_state', ['document' => NewsletterLiveEditing::document($campaign)]);
        }

        self::assertResponseStatusCodeSame(204);
    }

    private function loginEditor(): string
    {
        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'admin@example.tld']);
        self::assertNotNull($user);
        self::assertNotNull($user->apiToken);
        $this->client->loginUser($user);

        return $user->apiToken;
    }

    /** @return array<array-key, mixed> */
    private function body(): array
    {
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }
}
