<?php

declare(strict_types=1);

namespace Pushword\Admin\Tests\Controller;

use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Admin\Tests\AbstractAdminTestClass;
use Pushword\Core\Entity\Media;
use Pushword\Core\Repository\MediaRepository;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[Group('integration')]
final class MediaCrudControllerTest extends AbstractAdminTestClass
{
    public function testRotateActionRotatesImage(): void
    {
        $client = $this->loginUser();

        /** @var EntityManager $em */
        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        $projectDir = self::getContainer()->getParameter('kernel.project_dir');
        $mediaDir = self::getContainer()->getParameter('pw.media_dir');

        $fileName = 'test-rotate-action-'.uniqid().'.png';
        $tempFile = $mediaDir.'/'.$fileName;
        $img = imagecreatetruecolor(4, 2);
        \assert(false !== $img);
        imagepng($img, $tempFile);

        $alt = 'A "quoted" filename with a backslash: C:\\Photos';
        $media = new Media()
            ->setProjectDir($projectDir)
            ->setStoreIn($mediaDir)
            ->setMimeType('image/png')
            ->setDimensions([4, 2])
            ->setSize(1)
            ->setFileName($fileName)
            ->setAlt($alt);
        $em->persist($media);
        $em->flush();

        $id = $media->id;

        $editUrl = $this->generateAdminUrl('admin_media_edit', ['id' => $id]);
        $crawler = $client->request(Request::METHOD_GET, $editUrl);
        self::assertResponseIsSuccessful();
        $rotateButton = $crawler->filter('form[action*="/rotate-right/"] button');
        self::assertCount(1, $rotateButton);
        $rotation = $rotateButton->form();
        self::assertSame(Request::METHOD_POST, $rotation->getMethod());
        $url = $rotation->getUri();

        $preview = $this->previewImageUrl($crawler);
        self::assertStringEndsWith('?v='.sha1_file($tempFile), $preview);
        $json = $crawler->filter('[aria-labelledby="media-preview-title"] pre code')->text(normalizeWhitespace: false);
        self::assertSame([$fileName => $alt], json_decode($json, true, flags: \JSON_THROW_ON_ERROR));

        $sameMedia = $client->request(Request::METHOD_GET, $editUrl);
        self::assertSame($preview, $this->previewImageUrl($sameMedia));
        $client->request(Request::METHOD_GET, $url);
        self::assertContains($client->getResponse()->getStatusCode(), [Response::HTTP_NOT_FOUND, Response::HTTP_METHOD_NOT_ALLOWED]);

        $client->request(Request::METHOD_POST, $url, ['_token' => 'invalid']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $client->submit($rotation);
        self::assertResponseRedirects();
        $rotatedPage = $client->followRedirect();
        self::assertResponseIsSuccessful();
        $rotatedPreview = $this->previewImageUrl($rotatedPage);
        self::assertNotSame($preview, $rotatedPreview);
        self::assertStringEndsWith('?v='.sha1_file($tempFile), $rotatedPreview);

        /** @var EntityManager $em */
        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        /** @var MediaRepository $mediaRepo */
        $mediaRepo = self::getContainer()->get(MediaRepository::class);
        $rotated = $mediaRepo->find($id);
        self::assertInstanceOf(Media::class, $rotated);
        self::assertSame(2, $rotated->getWidth(), 'rotate-right must swap width/height');
        self::assertSame(4, $rotated->getHeight());

        $em->remove($rotated);
        $em->flush();
        @unlink($tempFile);
    }

    private function previewImageUrl(Crawler $crawler): string
    {
        $url = $crawler->filter('[aria-labelledby="media-preview-title"] img')->attr('src');
        self::assertIsString($url);

        return $url;
    }

    public function testMediaEditFieldsKeepTheirExpectedKeyboardControls(): void
    {
        $client = $this->loginUser();
        $client->request(Request::METHOD_GET, $this->generateAdminUrl('admin_media_edit', ['id' => 1]));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#Media_alt[type="text"][required]:not([data-ea-textarea-field])');
        self::assertSelectorExists('[data-pw-help-id="Media_alt_reference_help"] .form-help br');
        self::assertSelectorExists('#Media_tagsVirtual:not([autofocus])');
        self::assertSelectorExists('#Media_slugForce[disabled]');
        self::assertSelectorTextSame('button#disabledLinkSlug[type="button"]', 'Edit URL identifier');
        self::assertSelectorTextContains('#disabledLinkSlug ~ small', 'may break existing links');

        $client->request(Request::METHOD_GET, $this->generateAdminUrl('admin_media_create'));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#Media_alt:not([required])');
        self::assertSelectorExists('#Media_tagsVirtual[autofocus]');
    }

    public function testHiddenFromAdminIsExcludedFromIndex(): void
    {
        $client = $this->loginUser();

        /** @var EntityManager $em */
        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        $projectDir = self::getContainer()->getParameter('kernel.project_dir');
        $mediaDir = self::getContainer()->getParameter('pw.media_dir');

        $tempFile = $mediaDir.'/test-hidden-avatar.png';
        $img = imagecreatetruecolor(1, 1);
        \assert(false !== $img);
        imagepng($img, $tempFile);

        $hidden = new Media()
            ->setProjectDir($projectDir)
            ->setStoreIn($mediaDir)
            ->setMimeType('image/png')
            ->setSize(1)
            ->setFileName('test-hidden-avatar.png')
            ->setAlt('__hidden_avatar_test__');
        $hidden->hiddenFromAdmin = true;

        $em->persist($hidden);
        $em->flush();

        $client->request(Request::METHOD_GET, $this->generateAdminUrl('admin_media_list'));
        self::assertResponseIsSuccessful();

        $content = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('__hidden_avatar_test__', $content, 'Hidden media must not appear in admin index');
        self::assertStringContainsString('Pied Web Logo', $content, 'Normal media must still appear');

        // Re-fetch after HTTP request rebuilt the container
        /** @var EntityManager $em */
        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        /** @var MediaRepository $mediaRepo */
        $mediaRepo = self::getContainer()->get(MediaRepository::class);
        $toRemove = $mediaRepo->findOneBy(['alt' => '__hidden_avatar_test__']);
        if (null !== $toRemove) {
            $em->remove($toRemove);
            $em->flush();
        }

        @unlink($tempFile);
    }
}
