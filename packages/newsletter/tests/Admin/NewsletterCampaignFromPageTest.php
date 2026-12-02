<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Admin;

use DOMElement;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Admin\Tests\AbstractAdminTestClass;
use Pushword\Core\Entity\Page;
use Pushword\Newsletter\Entity\Audience;
use Pushword\Newsletter\Entity\Campaign;
use Pushword\Newsletter\Entity\Contact;
use Pushword\Newsletter\Enum\CampaignStatus;
use Symfony\Component\HttpFoundation\Request;

#[Group('integration')]
final class NewsletterCampaignFromPageTest extends AbstractAdminTestClass
{
    public function testArticleActionPrefillsAnUnsavedCampaignInTheArticleLanguage(): void
    {
        $client = $this->loginUser();
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $page = new Page();
        $page->host = 'localhost.dev';
        $page->locale = 'fr';
        $page->slug = 'campaign-source-'.bin2hex(random_bytes(5));
        $page->h1 = 'News <em>from the article</em>';
        $page->mainContent = "The article’s opening.\n\n## Details\n\nThe full article.";

        $em->persist($page);
        $em->flush();

        $pageId = $page->id;
        $count = $em->getRepository(Campaign::class)->count([]);
        $draftId = null;

        try {
            $edit = $client->request(Request::METHOD_GET, $this->generateAdminUrl('admin_page_edit', ['id' => $pageId]));
            $entry = $edit->filter('a[href*="fromPage='.$pageId.'"]');
            self::assertCount(1, $entry);
            $compose = $client->click($entry->link());
            self::assertResponseIsSuccessful();
            self::assertSame('News from the article', $compose->filter('input[name="Campaign[subject]"]')->attr('value'));
            $body = $compose->filter('[name="Campaign[bodyMarkdown]"]')->getNode(0);
            self::assertNotNull($body);
            $value = $body instanceof DOMElement && 'input' === $body->tagName ? $body->getAttribute('value') : $body->textContent;
            self::assertStringContainsString('article’s opening.', $value);
            self::assertStringContainsString('[Lire l’article](', $value);
            self::assertStringContainsString('/'.$page->slug.')', $value);
            self::assertStringNotContainsString('The full article', $value);
            $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
            self::assertSame($count, $em->getRepository(Campaign::class)->count([]));

            $subject = 'Edited campaign '.$page->slug;
            $client->submit($compose->selectButton('Save draft')->form(['Campaign[subject]' => $subject]));
            self::assertResponseRedirects();
            $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
            $draft = $em->getRepository(Campaign::class)->findOneBy(['subject' => $subject]);
            self::assertInstanceOf(Campaign::class, $draft);
            $draftId = $draft->id;
            self::assertSame(CampaignStatus::Draft, $draft->status);
            self::assertSame(0, $draft->recipientCount);

            foreach ([2_147_483_647, \PHP_INT_MAX, \PHP_INT_MIN] as $missingPageId) {
                $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/new?fromPage='.$missingPageId);
                self::assertResponseStatusCodeSame(404);
            }
        } finally {
            $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
            $draft = null === $draftId ? null : $em->find(Campaign::class, $draftId);
            if ($draft instanceof Campaign) {
                $em->remove($draft);
            }
            $saved = $em->find(Page::class, $pageId);
            if ($saved instanceof Page) {
                $em->remove($saved);
            }
            $em->flush();
        }
    }

    public function testPreviewCountsReachableContactsForTheUnsavedSegment(): void
    {
        $client = $this->loginUser();
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $audience = new Audience();
        $audience->slug = 'reach-'.bin2hex(random_bytes(5));
        $audience->mainHost = 'localhost.dev';
        $audience->fromEmail = 'newsletter@example.tld';

        $em->persist($audience);
        $subscriber = new Contact($audience, 'reader@example.tld')->optIn(false);
        $em->persist($subscriber);
        $em->persist(new Contact($audience, 'pending@example.tld')->optIn(true));
        $em->persist(new Contact($audience, phone: '+33123456789')->optIn(false));
        $em->flush();

        $id = $audience->id;

        try {
            $composer = $client->request(Request::METHOD_GET, '/admin/newsletter/campaign/new');
            $token = $composer->filter('[data-pw-email-preview]')->attr('data-preview-token');
            foreach (['[]' => 1, '[{"field":"email","op":"=","value":"nobody@example.tld"}]' => 0, '[invalid' => null] as $segment => $expected) {
                $client->request(Request::METHOD_POST, '/admin/newsletter/campaign-preview', [
                    '_preview_token' => $token,
                    'Campaign' => ['audience' => (string) $id, 'bodyMarkdown' => '**Email preview**', 'segmentAsJson' => $segment],
                ]);
                self::assertResponseIsSuccessful();
                /** @var array{html: string, estimatedRecipients: int|null} $preview */
                $preview = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
                self::assertSame($expected, $preview['estimatedRecipients']);
                self::assertStringContainsString('Email preview', $preview['html']);
            }
        } finally {
            $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
            $saved = $em->find(Audience::class, $id);
            if ($saved instanceof Audience) {
                $em->remove($saved);
                $em->flush();
            }
        }
    }
}
