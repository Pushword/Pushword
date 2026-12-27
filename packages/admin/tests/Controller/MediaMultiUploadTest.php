<?php

declare(strict_types=1);

namespace Pushword\Admin\Tests\Controller;

use Pushword\Admin\Tests\AbstractAdminTestClass;
use Pushword\Core\Entity\EntityClassRegistry;
use Pushword\Core\Image\License\MediaLicense;
use Pushword\Core\Repository\MediaRepository;
use Pushword\Core\Tests\Image\License\ImageMetadataFixture;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class MediaMultiUploadTest extends AbstractAdminTestClass
{
    public function testSessionIsReleasedAfterAuthenticationAndCsrfValidation(): void
    {
        $client = $this->loginUser();
        $crawler = $client->request(Request::METHOD_GET, '/admin/multi-upload');
        $csrfToken = $crawler->filter('#pw-multi-upload')->attr('data-csrf-token');
        $client->disableReboot();
        $dispatcher = self::getContainer()->get('event_dispatcher');
        $observations = [];
        $dispatcher->addListener(KernelEvents::CONTROLLER_ARGUMENTS, static function (ControllerArgumentsEvent $event) use (&$observations): void {
            if (! $event->isMainRequest()) {
                return;
            }

            $observations['authenticated'] = null !== self::getContainer()->get(Security::class)->getUser();
            $observations['beforeController'] = $event->getRequest()->getSession()->isStarted();
        }, -30000);
        $dispatcher->addListener(KernelEvents::RESPONSE, static function (ResponseEvent $event) use (&$observations): void {
            if ($event->isMainRequest()) {
                $observations['afterCsrf'] = $event->getRequest()->getSession()->isStarted();
            }
        }, 1024);

        // A valid CSRF token, but no file: stop before any media processing can
        // touch the session again, while observing both release points.
        $client->request(Request::METHOD_POST, '/admin/multi-upload/upload', ['_token' => $csrfToken]);

        self::assertSame(Response::HTTP_BAD_REQUEST, $client->getResponse()->getStatusCode());
        self::assertSame([
            'authenticated' => true,
            'beforeController' => false,
            'afterCsrf' => false,
        ], $observations);

        $client->request(Request::METHOD_GET, '/admin/multi-upload');
        self::assertResponseIsSuccessful();
    }

    public function testTheTagBarUsesTheAdminsOwnControlStyles(): void
    {
        $client = $this->loginUser();
        $crawler = $client->request(Request::METHOD_GET, '/admin/multi-upload');
        self::assertResponseIsSuccessful();

        $bar = $crawler->filter('#pw-tag-all-bar');
        self::assertCount(1, $bar);

        // It was the only blue-outline button in the admin, and the only bold form label.
        $button = $bar->filter('#pw-tag-all-btn');
        self::assertStringContainsString('btn-secondary', (string) $button->attr('class'));
        self::assertStringNotContainsString('btn-outline-primary', (string) $button->attr('class'));
        self::assertCount(0, $bar->filter('label strong'));
    }

    public function testRejectsExecutableContentDisguisedAsAnImage(): void
    {
        $client = $this->loginUser();
        $crawler = $client->request(Request::METHOD_GET, '/admin/multi-upload');
        $csrfToken = $crawler->filter('#pw-multi-upload')->attr('data-csrf-token');
        $path = tempnam(sys_get_temp_dir(), 'pushword-shell-');
        self::assertIsString($path);
        file_put_contents($path, '<?php echo "owned";');

        $client->request(Request::METHOD_POST, '/admin/multi-upload/upload', [
            '_token' => $csrfToken,
            'originalHash' => sha1_file($path),
        ], ['file' => new UploadedFile($path, 'shell.png', 'image/png', null, true)]);

        self::assertSame(Response::HTTP_BAD_REQUEST, $client->getResponse()->getStatusCode());
    }

    public function testDuplicateJpgIsSkipped(): void
    {
        $this->assertDuplicateIsSkipped('test-dup.jpg', 'image/jpeg');
    }

    public function testDuplicatePngIsSkipped(): void
    {
        $this->assertDuplicateIsSkipped('test-dup.png', 'image/png');
    }

    private function assertDuplicateIsSkipped(string $fileName, string $mimeType): void
    {
        $client = $this->loginUser();
        $client->catchExceptions(false);

        // Load the multi-upload page to get CSRF token
        $crawler = $client->request(Request::METHOD_GET, '/admin/multi-upload');
        $csrfToken = $crawler->filter('#pw-multi-upload')->attr('data-csrf-token');

        $tempFile = $this->createTempImage($fileName, $mimeType);
        $originalHash = sha1_file($tempFile);

        // First upload — should succeed
        $file1 = new UploadedFile($tempFile, $fileName, $mimeType, null, true);
        $client->request(Request::METHOD_POST, '/admin/multi-upload/upload', [
            '_token' => $csrfToken,
            'originalHash' => $originalHash,
        ], ['file' => $file1]);

        self::assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
        /** @var array<string, mixed> $data1 */
        $data1 = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertArrayNotHasKey('skipped', $data1, 'First upload should not be skipped');
        self::assertArrayHasKey('id', $data1);

        // Second upload of the same content — should be skipped
        $tempFile2 = $this->createTempImage($fileName, $mimeType);
        $originalHash2 = sha1_file($tempFile2);
        self::assertSame($originalHash, $originalHash2, 'Same image content should produce same hash');

        $file2 = new UploadedFile($tempFile2, $fileName, $mimeType, null, true);
        $client->request(Request::METHOD_POST, '/admin/multi-upload/upload', [
            '_token' => $csrfToken,
            'originalHash' => $originalHash2,
        ], ['file' => $file2]);

        self::assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
        /** @var array<string, mixed> $data2 */
        $data2 = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertTrue($data2['skipped'] ?? false, 'Second upload of same content should be skipped');
        self::assertSame($data1['id'], $data2['id'], 'Skipped response should reference the original media');
    }

    /**
     * The upload hook now imports the rights a file carries, so a row whose file
     * claims third-party rights has to disclose them — hiding a photographer's name
     * in an invisible field would be worse than storing nothing.
     */
    public function testUploadDisclosesImportedThirdPartyRights(): void
    {
        $client = $this->loginUser();
        $client->catchExceptions(false);

        $crawler = $client->request(Request::METHOD_GET, '/admin/multi-upload');
        $csrfToken = $crawler->filter('#pw-multi-upload')->attr('data-csrf-token');
        self::assertNotEmpty($crawler->filter('#pw-multi-upload')->attr('data-license-labels'));

        $fileName = 'test-rights-'.uniqid().'.jpg';
        $tempFile = ImageMetadataFixture::write(
            sys_get_temp_dir().'/'.$fileName,
            ImageMetadataFixture::packet(
                '<rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/">'
                .'<dc:creator><rdf:Seq><rdf:li>Enrico Romanzi</rdf:li></rdf:Seq></dc:creator></rdf:Description>',
            ),
        );

        $client->request(Request::METHOD_POST, '/admin/multi-upload/upload', [
            '_token' => $csrfToken,
            'originalHash' => sha1_file($tempFile),
        ], ['file' => new UploadedFile($tempFile, $fileName, 'image/jpeg', null, true)]);

        self::assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
        /** @var array<string, mixed> $data */
        $data = json_decode((string) $client->getResponse()->getContent(), true);

        self::assertSame(MediaLicense::STATE_THIRD_PARTY, $data['licenseState']);
        self::assertIsArray($data['license']);
        // One input per key in a row, so the creators collapse to their compact form.
        // A file gives bare names, hence Person.
        self::assertSame('Enrico Romanzi (Person)', $data['license'][MediaLicense::CREATOR]);

        $mediaId = $data['id'];
        self::assertIsInt($mediaId);

        // The row's inline editing has to reach the license keys, not just alt/tags.
        $client->request(Request::METHOD_POST, '/admin/media/'.$mediaId.'/inline-update', [
            '_token' => $csrfToken,
            'field' => MediaLicense::CREDIT_TEXT,
            'value' => 'Enrico Romanzi photos',
        ]);

        self::assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
        /** @var array<string, mixed> $updated */
        $updated = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertTrue($updated['success']);
        self::assertSame(MediaLicense::STATE_OVERRIDDEN, $updated['licenseState']);
    }

    /** The media screens already let an editor add, change and remove a media: so does this one. */
    public function testAnEditorUploadsRenamesAndDeletes(): void
    {
        $client = self::createClient();
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $userClass = EntityClassRegistry::getUserClass();
        $editor = new $userClass();
        $editor->email = 'editor-'.uniqid().'@example.test';
        $editor->setRoles(['ROLE_EDITOR']);
        $em->persist($editor);
        $em->flush();
        $client->loginUser($editor);

        $crawler = $client->request(Request::METHOD_GET, '/admin/multi-upload');
        self::assertResponseIsSuccessful();
        $csrfToken = $crawler->filter('#pw-multi-upload')->attr('data-csrf-token');

        $fileName = 'test-editor-'.uniqid().'.jpg';
        $tempFile = ImageMetadataFixture::write(sys_get_temp_dir().'/'.$fileName);
        // Unique bytes past the EOI: another test's copy of the same image would be reused.
        file_put_contents($tempFile, uniqid(), \FILE_APPEND);
        $client->request(Request::METHOD_POST, '/admin/multi-upload/upload', ['_token' => $csrfToken, 'originalHash' => sha1_file($tempFile)], [
            'file' => new UploadedFile($tempFile, $fileName, 'image/jpeg', null, true),
        ]);
        self::assertResponseIsSuccessful();
        $media = self::getContainer()->get(MediaRepository::class)->findOneBy(['fileName' => $fileName]);
        self::assertNotNull($media);
        $id = $media->id;

        $client->request(Request::METHOD_POST, '/admin/media/'.$id.'/inline-update', ['_token' => $csrfToken, 'field' => 'alt', 'value' => 'Named by an editor']);
        self::assertResponseIsSuccessful();
        self::assertSame('Named by an editor', self::getContainer()->get(MediaRepository::class)->find($id)?->getAlt());

        $client->request(Request::METHOD_POST, '/admin/media/'.$id.'/multi-delete', ['_token' => $csrfToken]);
        self::assertResponseIsSuccessful();
        self::assertNull(self::getContainer()->get(MediaRepository::class)->find($id));

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $stored = $em->find($userClass, $editor->id);
        self::assertNotNull($stored);
        $em->remove($stored);
        $em->flush();
    }

    /** The other 99 % of rows: nothing to disclose, nothing rendered. */
    public function testUploadOfAPlainImageDisclosesNothing(): void
    {
        $client = $this->loginUser();
        $client->catchExceptions(false);

        $crawler = $client->request(Request::METHOD_GET, '/admin/multi-upload');
        $csrfToken = $crawler->filter('#pw-multi-upload')->attr('data-csrf-token');

        $fileName = 'test-plain-'.uniqid().'.jpg';
        $tempFile = ImageMetadataFixture::write(sys_get_temp_dir().'/'.$fileName);

        $client->request(Request::METHOD_POST, '/admin/multi-upload/upload', [
            '_token' => $csrfToken,
            'originalHash' => sha1_file($tempFile),
        ], ['file' => new UploadedFile($tempFile, $fileName, 'image/jpeg', null, true)]);

        /** @var array<string, mixed> $data */
        $data = json_decode((string) $client->getResponse()->getContent(), true);

        self::assertNotSame(MediaLicense::STATE_THIRD_PARTY, $data['licenseState']);
        self::assertIsArray($data['license']);
        self::assertSame('', $data['license'][MediaLicense::CREATOR]);
    }

    /**
     * What the browser actually posts: the file scaled down through a canvas, which
     * keeps no metadata, and the segments it lifted out beforehand beside it.
     *
     * The listener reads them off the current request, so nothing proves the endpoint
     * carries them except going through the endpoint.
     */
    public function testMetadataPostedBesideAStrippedFileIsImported(): void
    {
        $client = $this->loginUser();
        $client->catchExceptions(false);

        $crawler = $client->request(Request::METHOD_GET, '/admin/multi-upload');
        $csrfToken = $crawler->filter('#pw-multi-upload')->attr('data-csrf-token');

        $fileName = 'test-sidecar-'.uniqid().'.jpg';
        $tempFile = ImageMetadataFixture::write(sys_get_temp_dir().'/'.$fileName);
        // Unique bytes past the EOI: a genuinely stripped upload differs from every
        // other because its pixels were re-encoded, and a fixture repeating another
        // test's bytes is deduplicated by hash before the listener ever runs.
        file_put_contents($tempFile, uniqid(), \FILE_APPEND);

        $client->request(Request::METHOD_POST, '/admin/multi-upload/upload', [
            '_token' => $csrfToken,
            'originalHash' => sha1_file($tempFile),
            'embeddedMetadata' => json_encode([
                'xmp' => base64_encode(ImageMetadataFixture::packet(
                    '<rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/">'
                    .'<dc:creator><rdf:Seq><rdf:li>Enrico Romanzi</rdf:li></rdf:Seq></dc:creator></rdf:Description>',
                )),
            ], \JSON_THROW_ON_ERROR),
        ], ['file' => new UploadedFile($tempFile, $fileName, 'image/jpeg', null, true)]);

        self::assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
        /** @var array<string, mixed> $data */
        $data = json_decode((string) $client->getResponse()->getContent(), true);

        self::assertSame(MediaLicense::STATE_THIRD_PARTY, $data['licenseState']);
        self::assertIsArray($data['license']);
        self::assertSame('Enrico Romanzi (Person)', $data['license'][MediaLicense::CREATOR]);
    }

    private function createTempImage(string $fileName, string $mimeType): string
    {
        $tempFile = sys_get_temp_dir().'/'.$fileName;
        $img = imagecreatetruecolor(10, 10);
        $color = imagecolorallocate($img, 255, 0, 0);
        \assert(false !== $color);
        imagefilledrectangle($img, 0, 0, 9, 9, $color);

        if ('image/png' === $mimeType) {
            imagepng($img, $tempFile);
        } else {
            imagejpeg($img, $tempFile);
        }

        return $tempFile;
    }
}
