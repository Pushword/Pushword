<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Admin;

use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Repository\UserRepository;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Newsletter\Block\BlockContent;
use Pushword\Newsletter\Block\BlockMarkup;
use Pushword\Newsletter\Entity\EmailBlock;
use Pushword\Newsletter\Service\MailRenderer;
use Pushword\Newsletter\Service\NewsletterLiveEditing;
use Pushword\Newsletter\Tests\AbstractNewsletterTestCase;
use Pushword\Newsletter\Validation\CampaignPreflight;
use Symfony\Component\HttpFoundation\Request;

#[Group('integration')]
final class EmailBlockAdminTest extends AbstractNewsletterTestCase
{
    public function testTheLibraryEditorAndAgentShareAValidatedMarkdownDraft(): void
    {
        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'admin@example.tld']);
        self::assertNotNull($user);
        self::assertNotNull($user->apiToken);
        $this->client->loginUser($user);

        $block = new EmailBlock();
        $block->name = 'Collaborative block';
        $block->bodyMarkdown = 'Initial text';

        $this->entityManager->persist($block);
        $this->entityManager->flush();

        $id = $block->id;
        $url = '/admin/newsletter/block/'.$id.'/edit';
        $api = '/api/newsletter/block/'.$id.'/draft';
        $bearer = ['HTTP_AUTHORIZATION' => 'Bearer '.$user->apiToken];
        $headers = ['HTTP_HX_REQUEST' => 'true'];

        try {
            $this->client->request(Request::METHOD_GET, $url);
            self::assertSelectorExists('[data-pw-page-draft]:not([data-auto-join])');
            self::getContainer()->get(SiteRegistry::class)->getDefault()->setCustomProperty('admin_collaboration_by_default', true);
            $page = $this->client->request(Request::METHOD_GET, $url);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('[data-pw-page-draft][data-auto-join]:not([data-buffered])');
            self::assertSelectorExists('form[data-pw-ctrl-s-form] [data-pw-ctrl-s-submit]');
            $form = $page->selectButton('Save changes')->form();
            $controls = $page->filter('.page-actions [data-pw-page-draft]');
            $draftUrl = $controls->attr('data-url');
            $token = $controls->attr('data-token');
            self::assertIsString($draftUrl);
            self::assertIsString($token);
            $browser = ['HTTP_X_COLLABORATION_TOKEN' => $token, 'HTTP_X_COLLABORATION_TAB' => bin2hex(random_bytes(16))];

            $this->client->jsonRequest(Request::METHOD_POST, $draftUrl, ['after' => 0], $browser);
            self::assertResponseIsSuccessful();
            $draft = $this->responseBody();
            self::assertSame('Initial text', $draft['baseline']);
            self::assertSame('1', $draft['revision']);

            $this->client->jsonRequest(Request::METHOD_POST, $api, ['after' => 0], $bearer);
            self::assertResponseIsSuccessful();
            self::assertSame($draft['room'], $this->responseBody()['room']);
            $this->client->request(Request::METHOD_GET, $draftUrl);
            $presence = $this->responseBody();
            self::assertTrue($presence['collaborative']);
            self::assertSame('1', $presence['revision']);

            $cursor = ['room' => $draft['room'], 'after' => 0];
            // Both snapshots were seeded with "Initial text" in the shared Markdown model.
            $this->client->jsonRequest(Request::METHOD_POST, $api, $cursor + [
                'content' => '',
                'snapshot' => 'AQEBAAEBBGJvZHkMAQEBAAw=',
            ], $bearer);
            self::assertResponseStatusCodeSame(422);
            $failure = $this->responseBody();
            self::assertSame('invalid_content', $failure['error']);
            self::assertSame([['path' => 'bodyMarkdown', 'message' => 'This value should not be blank.']], $failure['violations']);

            $snapshot = 'AgECAMQBCgELDkZpcnN0IGxpdmUgZWRpAgEAAQEEYm9keQuEAQoBdAEBAQAL';
            $this->client->jsonRequest(Request::METHOD_POST, $api, $cursor + [
                'content' => 'First live edit',
                'snapshot' => $snapshot,
            ], $bearer);
            self::assertResponseIsSuccessful();
            self::assertTrue($this->responseBody()['accepted']);
            $this->client->jsonRequest(Request::METHOD_POST, $draftUrl, $cursor, $browser);
            self::assertResponseIsSuccessful();
            self::assertSame($snapshot, $this->responseBody()['snapshot']);

            $savedForm = $this->client->request(Request::METHOD_GET, $url, ['_pw_form_snapshot' => '1']);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('form[data-pw-revision-snapshot]');
            self::assertSelectorNotExists('[data-pw-page-draft]');
            self::assertSame('First live edit', $savedForm->filter('textarea[name="EmailBlock[bodyMarkdown]"]')->text(normalizeWhitespace: false));
            self::assertSame('2', $savedForm->filter('[data-pw-draft-revision]')->attr('value'));

            $form['EmailBlock[name]'] = 'Renamed block';
            $this->client->submit($form, serverParameters: $headers);
            self::assertResponseStatusCodeSame(409);

            $page = $this->client->request(Request::METHOD_GET, $url);
            $fresh = $page->selectButton('Save changes')->form();
            self::assertSame('Collaborative block', $page->filter('input[name="EmailBlock[name]"]')->attr('value'));
            $fresh['EmailBlock[name]'] = 'Renamed block';
            $this->client->submit($fresh, serverParameters: $headers);
            self::assertResponseStatusCodeSame(204);
            self::assertResponseHeaderSame('X-Pushword-Email-Block-Revision', '3');

            $this->entityManager->clear();
            $saved = $this->entityManager->find(EmailBlock::class, $id);
            self::assertNotNull($saved);
            self::assertSame('First live edit', $saved->bodyMarkdown);
            self::assertSame('Renamed block', $saved->name);
            $this->client->request(Request::METHOD_DELETE, $draftUrl, server: $browser);
            self::assertResponseStatusCodeSame(204);
        } finally {
            $connection = $this->entityManager->getConnection();
            $connection->delete('live_editing_state', ['document' => NewsletterLiveEditing::document($block)]);
            $connection->delete('newsletter_email_block', ['id' => $id]);
        }
    }

    /** @return array<array-key, mixed> */
    private function responseBody(): array
    {
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }

    public function testEmptyLibraryExplainsReuseAndOffersCreation(): void
    {
        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'admin@example.tld']);
        self::assertNotNull($user);
        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/admin/newsletter/block');
        self::assertResponseIsSuccessful();
        self::assertSame('Create your first reusable block', $crawler->filter('.pw-newsletter-empty h2')->text());
        self::assertStringContainsString('editable copy', $crawler->filter('.pw-newsletter-empty p')->text());
        self::assertCount(1, $crawler->filter('a[href$="/newsletter/block/new"]'));
    }

    public function testLibrarySearchCopyAndDeletionPreserveTheAuthoredCampaign(): void
    {
        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'admin@example.tld']);
        self::assertNotNull($user);
        $this->client->loginUser($user);
        $audience = $this->createAudience();
        $contact = $this->createContact($audience, 'reader@example.test', customProperties: ['firstName' => 'Alex']);
        $block = new EmailBlock();
        $block->name = 'Reusable test '.uniqid();
        $block->bodyMarkdown = 'Hello **%firstName%**.';

        $this->entityManager->persist($block);
        $this->entityManager->flush();

        $id = $block->id;
        $campaign = $this->createCampaign($audience);
        $campaign->bodyMarkdown = BlockMarkup::encode('library', new BlockContent((string) $id, $block->name, $block->bodyMarkdown."\n\nMy edit."));

        $this->entityManager->flush();
        $saved = $campaign->bodyMarkdown;

        $this->client->request('GET', '/admin/newsletter/block');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/admin/newsletter/block-content', ['audience' => $audience->id, 'provider' => 'library', 'q' => $block->name]);
        self::assertResponseIsSuccessful();
        $result = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        self::assertIsArray($result['items']);
        self::assertCount(1, $result['items']);
        self::assertIsArray($result['items'][0]);
        self::assertSame((string) $id, $result['items'][0]['reference']);
        $this->client->request('POST', '/admin/newsletter/block-copy', ['name' => 'Unauthorized copy', 'markdown' => 'Body', '_token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);

        $block = $this->entityManager->find(EmailBlock::class, $id);
        self::assertNotNull($block);
        $this->entityManager->remove($block);
        $this->entityManager->flush();

        $campaign = $this->entityManager->find($campaign::class, $campaign->id);
        self::assertNotNull($campaign);
        self::assertSame([], self::getContainer()->get(CampaignPreflight::class)->check($campaign));
        self::assertSame($saved, $campaign->bodyMarkdown);
        self::assertSame($saved, $campaign->duplicate()->bodyMarkdown);
        $html = self::getContainer()->get(MailRenderer::class)->html($audience, $contact, 'Subject', $saved, null, null, null);
        self::assertStringContainsString('Hello <strong>Alex</strong>', $html);
        self::assertStringContainsString('My edit.', $html);
        self::assertStringNotContainsString('newsletter-block', $html);
        self::assertStringContainsString('Hello **Alex**.', self::getContainer()->get(MailRenderer::class)->text($audience, $contact, $saved, null));
    }

    public function testLibraryCopyValidatesItsNameAndCanBeExplicitlyRefreshed(): void
    {
        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'admin@example.tld']);
        self::assertNotNull($user);
        $this->client->loginUser($user);
        $audience = $this->createAudience();
        $crawler = $this->client->request('GET', '/admin/newsletter/campaign/new');
        self::assertResponseIsSuccessful();
        self::assertSame(1, preg_match("/saveUrl: '[^']+block-copy',\\s+token: '([^']+)'/", $crawler->html(), $matches));
        $copy = ['_token' => $matches[1], 'name' => 'Reusable copy', 'markdown' => 'An **edited** copy.'];
        $repository = $this->entityManager->getRepository(EmailBlock::class);
        $before = $repository->count([]);

        foreach (['name', 'markdown'] as $field) {
            $this->client->request('POST', '/admin/newsletter/block-copy', [...$copy, $field => '']);
            self::assertResponseStatusCodeSame(422);
            self::assertSame($before, $repository->count([]));
        }

        $this->client->request('POST', '/admin/newsletter/block-copy', $copy);
        self::assertResponseStatusCodeSame(201);
        $result = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        self::assertIsInt($result['id']);
        $id = $result['id'];

        try {
            $this->entityManager->clear();
            $block = $repository->find($id);
            self::assertInstanceOf(EmailBlock::class, $block);
            self::assertSame($copy['name'], $block->name);
            self::assertSame($copy['markdown'], $block->bodyMarkdown);
            $block->bodyMarkdown = 'Updated **library** content.';
            $this->entityManager->flush();

            $query = ['audience' => $audience->id, 'provider' => 'library', 'reference' => (string) $id];
            $this->client->request('GET', '/admin/newsletter/block-content', $query);
            self::assertResponseIsSuccessful();
            $expected = new BlockContent((string) $id, $copy['name'], $block->bodyMarkdown)->toArray('library');
            self::assertSame(['item' => $expected], json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR));
            self::assertStringContainsString('no-store', $this->client->getResponse()->headers->get('Cache-Control') ?? '');

            $this->client->request('GET', '/admin/newsletter/block-content', [...$query, 'parameters' => '[1]']);
            self::assertResponseStatusCodeSame(422);
            $this->client->request('GET', '/admin/newsletter/block-content', [...$query, 'reference' => '0']);
            self::assertResponseStatusCodeSame(404);
        } finally {
            $this->entityManager->getConnection()->delete('newsletter_email_block', ['id' => $id]);
        }
    }
}
