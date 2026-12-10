<?php

declare(strict_types=1);

namespace Pushword\Admin\Tests\Controller;

use PHPUnit\Framework\Attributes\Group;
use Pushword\Admin\Tests\AbstractAdminTestClass;
use Pushword\Core\Entity\Page;
use Symfony\Component\HttpFoundation\Request;

#[Group('integration')]
final class PagePreviewControllerTest extends AbstractAdminTestClass
{
    public function testRendersUnsavedContentInsideTheSiteLayoutWithoutWritingThePage(): void
    {
        $client = $this->loginUser();
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $page = new Page();
        $page->host = 'admin-block-editor.test';
        $page->locale = 'fr';
        $page->slug = 'preview-'.bin2hex(random_bytes(5));
        $page->h1 = 'Saved heading';
        $page->title = 'Saved title';
        $page->mainContent = 'Saved body';

        $em->persist($page);
        $em->flush();

        $id = $page->id;

        try {
            $panel = $client->request(Request::METHOD_GET, $this->generateAdminUrl('admin_page_edit', ['id' => $id]))
                ->filter('[data-pw-page-preview]');
            $url = (string) $panel->attr('data-url');
            $token = (string) $panel->attr('data-token');
            self::assertSelectorExists('[data-pw-page-preview] iframe[sandbox="allow-same-origin"]');

            $data = [
                'h1' => 'Unsaved heading',
                'title' => 'Unsaved title',
                'mainContent' => "Unsaved **body**\n\n```text\nHost-specific preview\n```\n\nPreview locale {{ app.request.locale }}",
            ];
            $client->jsonRequest(Request::METHOD_POST, $url, $data);
            self::assertResponseStatusCodeSame(403);
            $client->jsonRequest(Request::METHOD_POST, $url, $data, ['HTTP_X_CSRF_TOKEN' => $token]);
            self::assertResponseIsSuccessful();
            self::assertSame('no-store, private', $client->getResponse()->headers->get('Cache-Control'));
            /** @var array{html: string} $result */
            $result = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertStringContainsString('<title>Unsaved title', $result['html']);
            self::assertStringContainsString('Unsaved heading', $result['html']);
            self::assertStringContainsString('Unsaved <strong>body</strong>', $result['html']);
            self::assertStringContainsString('class="microlight"', $result['html']);
            self::assertStringContainsString('Preview locale fr', $result['html']);
            self::assertStringNotContainsString('Saved body', $result['html']);

            $saved = self::getContainer()->get('doctrine.orm.default_entity_manager')->find(Page::class, $id);
            self::assertInstanceOf(Page::class, $saved);
            self::assertSame('Saved heading', $saved->h1);
            self::assertSame('Saved title', $saved->title);
            self::assertSame('Saved body', $saved->mainContent);
        } finally {
            $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
            $saved = $em->find(Page::class, $id);
            if ($saved instanceof Page) {
                $em->remove($saved);
                $em->flush();
            }
        }
    }
}
