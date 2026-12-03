<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Controller;

use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Exception;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToMoveFile;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Pushword\Admin\Tests\AbstractAdminTestClass;
use Pushword\Core\BackgroundTask\BackgroundTaskDispatcherInterface;
use Pushword\Core\Entity\Embeddable\ImageData;
use Pushword\Core\Entity\Media;
use Pushword\Core\EventListener\MediaStorageListener;
use Pushword\Core\Image\ExternalImageImporter;
use Pushword\Core\Image\ImageCacheGenerator;
use Pushword\Core\Image\ImageCacheManager;
use Pushword\Core\Image\ImageEncoder;
use Pushword\Core\Image\ImageReader;
use Pushword\Core\Service\MediaStorageAdapter;
use Pushword\Core\Service\SafeRemoteFileFetcher;
use Pushword\Core\Tests\PathTrait;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Vich\UploaderBundle\EventListener\Doctrine\CleanListener;
use Vich\UploaderBundle\FileAbstraction\ReplacingFile;

#[Group('integration')]
final class MediaListenerTest extends AbstractAdminTestClass // PantherTestCase // KernelTestCase
{
    use PathTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensureMediaFileExists();
    }

    public function testRenameMediaOnNameUpdate(): void
    {
        self::bootKernel();
        self::getContainer()->set(BackgroundTaskDispatcherInterface::class, self::createStub(BackgroundTaskDispatcherInterface::class));

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $mediaRepo = $em->getRepository(Media::class);

        $media = $mediaRepo->findOneBy(['fileName' => 'piedweb-logo.png']) ?? throw new Exception();
        $media->setHash(str_repeat('x', 20));
        $media->setFileName('piedweb.png');

        $em->flush();
        self::assertFileExists($this->getMediaDir().'/piedweb.png');
        $em->refresh($media);
        $hash = $media->getHash();
        self::assertSame(sha1_file($this->getMediaDir().'/piedweb.png', true), \is_resource($hash) ? stream_get_contents($hash, -1, 0) : $hash);

        $media->setFileName('piedweb-logo.png');
        $em->flush();
    }

    /**
     * A rename moves the file only once the row is committed. It used to move it in
     * preUpdate: when anything later in the same flush threw, the transaction rolled back
     * and left the DB naming a file that had already been renamed away — every reference
     * to it 404ing (production, 2026-08-16). Here the second rename is impossible, so the
     * flush dies; the first one must have touched nothing.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testAFlushThatThrowsMovesNoFile(bool $replaceFile): void
    {
        self::bootKernel();
        self::getContainer()->set(BackgroundTaskDispatcherInterface::class, self::createStub(BackgroundTaskDispatcherInterface::class));
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $suffix = getmypid().'.png';
        // Persisted first so Doctrine writes it first: the rename that dies has to come after
        // one that already "succeeded", the shape that used to leave disk and DB disagreeing.
        $movable = $this->probeMedia('movable-'.$suffix, onDisk: true);
        $ghost = $this->probeMedia('ghost-'.$suffix, onDisk: false);
        $em->persist($movable);
        $em->persist($ghost);
        $em->flush();

        $originalHash = sha1_file($this->getMediaDir().'/movable-'.$suffix);
        if ($replaceFile) {
            $movable->setMediaFile($this->upload());
        }
        $movable->setFileName('movable-renamed-'.$suffix);
        // No file behind this one: MediaStorageListener refuses the rename, aborting the flush.
        $ghost->setFileName('ghost-renamed-'.$suffix);

        try {
            $em->flush();
            self::fail('the flush must not survive an impossible rename');
        } catch (Exception) {
        }

        $connection = $em->getConnection();

        try {
            self::assertFileExists($this->getMediaDir().'/movable-'.$suffix);
            self::assertSame($originalHash, sha1_file($this->getMediaDir().'/movable-'.$suffix));
            if (! $replaceFile) {
                self::assertFileDoesNotExist($this->getMediaDir().'/movable-renamed-'.$suffix);
            }
            self::assertSame(
                'movable-'.$suffix,
                $connection->fetchOne('SELECT media FROM media WHERE id = ?', [$movable->id]),
                'the rolled-back row must still name the file that is on disk',
            );
        } finally {
            $connection->delete('media', ['id' => $movable->id]);
            $connection->delete('media', ['id' => $ghost->id]);
            @unlink($this->getMediaDir().'/movable-'.$suffix);
            @unlink($this->getMediaDir().'/movable-renamed-'.$suffix);
        }
    }

    /**
     * A rename already done on disk but not in the DB is what a crashed run leaves behind —
     * the state production was found in. The next save must adopt it, not fail on it.
     */
    public function testARenameAlreadyDoneOnDiskIsAdopted(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $suffix = getmypid().'.png';
        $old = 'adopted-'.$suffix;
        $new = 'adopted-target-'.$suffix;

        $media = $this->probeMedia($old, onDisk: true);
        $em->persist($media);
        $em->flush();

        rename($this->getMediaDir().'/'.$old, $this->getMediaDir().'/'.$new);

        $media->setFileName($new);
        $em->flush();

        try {
            self::assertFileExists($this->getMediaDir().'/'.$new);
            self::assertSame($new, $em->getConnection()->fetchOne('SELECT media FROM media WHERE id = ?', [$media->id]));
        } finally {
            $em->getConnection()->delete('media', ['id' => $media->id]);
            @unlink($this->getMediaDir().'/'.$new);
        }
    }

    /**
     * The destination is a file no row claims, so the conflict resolver — which only reads
     * the DB — waves the rename through. Only the disk knows, and it must refuse before the
     * commit rather than overwrite.
     */
    public function testARenameOntoAFileNoRowClaimsIsRefused(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $suffix = getmypid().'.png';
        $orphan = 'orphan-'.$suffix;
        imagepng(imagecreatetruecolor(4, 4), $this->getMediaDir().'/'.$orphan);

        $media = $this->probeMedia('claimant-'.$suffix, onDisk: true);
        $em->persist($media);
        $em->flush();

        $media->setFileName($orphan);

        try {
            $em->flush();
            self::fail('renaming onto an existing file must not be allowed');
        } catch (Exception) {
        }

        $connection = $em->getConnection();

        try {
            self::assertFileExists($this->getMediaDir().'/claimant-'.$suffix);
            self::assertSame(
                'claimant-'.$suffix,
                $connection->fetchOne('SELECT media FROM media WHERE id = ?', [$media->id]),
            );
        } finally {
            $connection->delete('media', ['id' => $media->id]);
            @unlink($this->getMediaDir().'/claimant-'.$suffix);
            @unlink($this->getMediaDir().'/'.$orphan);
        }
    }

    /**
     * Once stored, an upload is an ordinary media, and a rename later in the same request
     * moves the stored file. The media used to keep holding a file whose path led
     * nowhere, and the rename read its extension from it.
     */
    public function testAMediaUploadedEarlierInTheRequestCanBeRenamed(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $suffix = uniqid();
        $image = imagecreatetruecolor(2, 2);
        self::assertNotFalse($image);
        imagesetpixel($image, 0, 0, random_int(1, 0xFFFFFF));
        $path = sys_get_temp_dir().'/uploaded-'.$suffix.'.png';
        imagepng($image, $path);

        $media = new Media();
        $media->setMediaFile(new UploadedFile($path, basename($path), 'image/png', null, true));

        $em->persist($media);
        $em->flush();

        $uploaded = $media->getFileName();

        try {
            $media->setSlugForce('renamed-'.$suffix);
            $em->flush();

            self::assertSame('renamed-'.$suffix.'.png', $media->getFileName());
            self::assertFileExists($this->getMediaDir().'/renamed-'.$suffix.'.png');
            self::assertFileDoesNotExist($this->getMediaDir().'/'.$uploaded);
        } finally {
            $em->remove($media);
            $em->flush();
        }
    }

    /**
     * The incident of 2026-10-15 at its root: MediaConflictResolver judged an unnamed
     * upload by its raw alt — `Held 1a2b.png` — while the file went to the slug of it,
     * `held-1a2b.png`, another media's file, which Vich wrote over. Every form names the
     * upload before persisting now; this persists one unnamed, as any code still may.
     */
    public function testAnUploadNamedAfterAnotherMediaIsNotWrittenOverIt(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $suffix = uniqid();
        $held = $this->probeMedia('held-'.$suffix.'.png', onDisk: true);
        $em->persist($held);
        $em->flush();

        $heldBytes = sha1_file($this->getMediaDir().'/held-'.$suffix.'.png');

        $upload = new Media();
        $upload->setMediaFile($this->upload());
        $upload->setAlt('Held '.$suffix);

        $em->persist($upload);
        $em->flush();

        try {
            self::assertNotSame('held-'.$suffix.'.png', $upload->getFileName());
            self::assertSame($heldBytes, sha1_file($this->getMediaDir().'/held-'.$suffix.'.png'));
        } finally {
            $em->remove($held);
            $em->remove($upload);
            $em->flush();
        }
    }

    /** No row claims the file, so only the disk can tell the name is taken. */
    public function testAnUploadIsNotWrittenOverAFileNoRowClaims(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $orphan = 'unclaimed-'.uniqid().'.png';
        imagepng(imagecreatetruecolor(4, 4), $this->getMediaDir().'/'.$orphan);
        $orphanBytes = sha1_file($this->getMediaDir().'/'.$orphan);

        $upload = new Media();
        $upload->setMediaFile($this->upload());
        $upload->setSlugForce(basename($orphan, '.png'));

        $em->persist($upload);
        $em->flush();

        try {
            self::assertNotSame($orphan, $upload->getFileName());
            self::assertSame($orphanBytes, sha1_file($this->getMediaDir().'/'.$orphan));
        } finally {
            $em->remove($upload);
            $em->flush();
            @unlink($this->getMediaDir().'/'.$orphan);
        }
    }

    /**
     * An upload refused the name of another media used to keep that name as the one it
     * was "renamed from", so its next rename in the request moved the other media's file.
     */
    public function testRenamingAnUploadMovesItsOwnFileNotTheOneItWasRefused(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $suffix = uniqid();
        $held = $this->probeMedia('refused-'.$suffix.'.png', onDisk: true);
        $em->persist($held);
        $em->flush();

        $heldBytes = sha1_file($this->getMediaDir().'/refused-'.$suffix.'.png');

        $file = $this->upload();
        $uploadBytes = sha1_file($file->getPathname());
        $upload = new Media();
        $upload->setMediaFile($file);
        $upload->setSlugForce('refused-'.$suffix);

        $em->persist($upload);
        $em->flush();

        try {
            $upload->setSlugForce('moved-'.$suffix);
            $em->flush();

            self::assertSame($heldBytes, sha1_file($this->getMediaDir().'/refused-'.$suffix.'.png'));
            self::assertSame($uploadBytes, sha1_file($this->getMediaDir().'/moved-'.$suffix.'.png'));
            self::assertSame([], array_intersect(['refused-'.$suffix.'.png'], $upload->fileNameHistory));
        } finally {
            $em->remove($held);
            $em->remove($upload);
            $em->flush();
        }
    }

    /**
     * Two rows naming one file is what the overwrite left behind. Renaming the newer one
     * moved the file away from the older and purged its derivatives: refused instead.
     */
    public function testARenameDoesNotTakeTheFileOfAnotherMediaWithTheSameName(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $shared = 'shared-'.uniqid().'.png';
        $older = $this->probeMedia($shared, onDisk: true);
        $newer = $this->probeMedia($shared, onDisk: false);
        $newer->setAlt('newer '.$shared);

        $em->persist($older);
        $em->persist($newer);
        $em->flush();

        $newer->setFileName('unshared-'.$shared);

        try {
            $em->flush();
            self::fail('a rename must not take the file another media is named after');
        } catch (Exception $exception) {
            self::assertStringContainsString('is also the file of media #'.$older->id, $exception->getMessage());
        }

        $connection = $em->getConnection();

        try {
            self::assertFileExists($this->getMediaDir().'/'.$shared);
            self::assertFileDoesNotExist($this->getMediaDir().'/unshared-'.$shared);
            self::assertSame($shared, $connection->fetchOne('SELECT media FROM media WHERE id = ?', [$newer->id]));
        } finally {
            $connection->delete('media', ['id' => $older->id]);
            $connection->delete('media', ['id' => $newer->id]);
            @unlink($this->getMediaDir().'/'.$shared);
        }
    }

    /** Removing the wrong row of such a pair is the repair: the file stays with the other. */
    public function testRemovingAMediaKeepsTheFileAnotherMediaIsNamedAfter(): void
    {
        self::bootKernel();

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $shared = 'shared-removed-'.uniqid().'.png';
        $older = $this->probeMedia($shared, onDisk: true);
        $newer = $this->probeMedia($shared, onDisk: false);
        $newer->setAlt('newer '.$shared);

        $em->persist($older);
        $em->persist($newer);
        $em->flush();

        $em->remove($newer);
        $em->flush();

        try {
            self::assertFileExists($this->getMediaDir().'/'.$shared);
        } finally {
            $em->remove($older);
            $em->flush();
        }

        self::assertFileDoesNotExist($this->getMediaDir().'/'.$shared, 'the last holder takes the file with it');
    }

    /**
     * The edit form's "replace file" flow: a stored media uploads new bytes at its own
     * name. The disk check that protects new uploads must not make it take a suffix.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testReplacingAStoredMediaFileWithinTheSameSecondKeepsItsNameAndOverwritesItsFile(bool $useReplacingFile): void
    {
        self::bootKernel();
        self::getContainer()->set(BackgroundTaskDispatcherInterface::class, self::createStub(BackgroundTaskDispatcherInterface::class));

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $name = 'replaced-'.uniqid().'.png';
        $media = $this->probeMedia($name, onDisk: true);
        $em->persist($media);
        $em->flush();

        $updatedAt = $media->updatedAt;
        self::assertNotNull($updatedAt);

        $replacement = $this->upload();
        if ($useReplacingFile) {
            $replacement = new ReplacingFile($replacement->getPathname());
        }

        $replacementHash = sha1_file($replacement->getPathname());

        try {
            $media->setMediaFile($replacement);
            $media->setFileName(substr($name, 0, -4).'.jpg');
            $media->updatedAt = clone $updatedAt;
            $em->flush();

            self::assertSame($name, $media->getFileName());
            self::assertSame($replacementHash, sha1_file($this->getMediaDir().'/'.$name));
        } finally {
            $em->remove($media);
            $em->flush();
        }
    }

    /** A PNG with bytes of its own, as an editor would upload it. */
    private function upload(): UploadedFile
    {
        $image = imagecreatetruecolor(3, 3);
        self::assertNotFalse($image);
        imagesetpixel($image, 0, 0, random_int(1, 0xFFFFFF));
        $path = sys_get_temp_dir().'/upload-'.uniqid().'.png';
        imagepng($image, $path);

        return new UploadedFile($path, basename($path), 'image/png', null, true);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRenamePreservesMetadataVerifiedByThePersistedHash(bool $resourceHash): void
    {
        self::bootKernel();
        $name = 'verified-metadata-'.uniqid().'.png';
        $dispatcher = $this->createMock(BackgroundTaskDispatcherInterface::class);
        $dispatcher->expects(self::once())->method('dispatch')->with(
            'image-cache-'.md5('renamed-'.$name),
            ['php', 'bin/console', 'pw:image:cache', 'renamed-'.$name],
            'pw:image:cache',
        );
        self::getContainer()->set(BackgroundTaskDispatcherInterface::class, $dispatcher);
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $media = $this->probeMedia($name, onDisk: true);
        $media->setProjectDir($this->projectDir)->setStoreIn($this->getMediaDir());
        $media->setDimensions([4, 4])->setMainColor('#123456');
        $hash = sha1_file($this->getMediaDir().'/'.$name, true);
        self::assertIsString($hash);
        $media->setHash($hash);
        $em->persist($media);
        $em->flush();

        $stream = null;

        if ($resourceHash) {
            $stream = fopen('php://memory', 'r+');
            self::assertIsResource($stream);
            fwrite($stream, $hash);
            fseek($stream, 7);
            new ReflectionProperty(Media::class, 'hash')->setValue($media, $stream);
            $em->getUnitOfWork()->setOriginalEntityProperty(spl_object_id($media), 'hash', $stream);
            $media->setFileName('renamed-'.$name);
            $changes = ['fileName' => [$name, $media->getFileName()]];
            $listener = self::getContainer()->get(MediaStorageListener::class);
            $listener->preUpdate($media, new PreUpdateEventArgs($media, $em, $changes));
            self::assertSame(7, ftell($stream), 'capturing the persisted hash must not consume its database stream');
            $listener->reset();
            $media->setFileName($name);
        }

        try {
            $media->setFileName('renamed-'.$name);
            $em->flush();

            self::assertSame('#123456', $media->getMainColor(), 'complete persisted metadata must survive a byte-identical rename');
            self::assertSame([4, 4], [$media->getWidth(), $media->getHeight()]);
            self::assertFileDoesNotExist($this->getMediaDir().'/'.$name);
            self::assertSame($hash, sha1_file($this->getMediaDir().'/renamed-'.$name, true));
        } finally {
            $em->remove($media);
            $em->flush();
            if (\is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    #[TestWith(['hashAbsent'])]
    #[TestWith(['replacedFileAndDirtyHash'])]
    #[TestWith(['width'])]
    #[TestWith(['height'])]
    #[TestWith(['ratio'])]
    #[TestWith(['ratioLabel'])]
    #[TestWith(['mainColor'])]
    public function testRenameRefreshesMetadataThatIsNotVerified(string $reason): void
    {
        self::bootKernel();
        $name = 'unverified-metadata-'.uniqid().'.png';
        $dispatcher = $this->createMock(BackgroundTaskDispatcherInterface::class);
        $dispatcher->expects(self::once())->method('dispatch')->with(
            'image-cache-'.md5('renamed-'.$name),
            ['php', 'bin/console', 'pw:image:cache', 'renamed-'.$name],
            'pw:image:cache',
        );
        self::getContainer()->set(BackgroundTaskDispatcherInterface::class, $dispatcher);
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $path = $this->getMediaDir().'/'.$name;
        $media = $this->probeMedia($name, onDisk: true);
        $media->setProjectDir($this->projectDir)->setStoreIn($this->getMediaDir());
        $media->setDimensions([4, 4])->setMainColor('#123456');
        $hash = sha1_file($path, true);
        self::assertIsString($hash);
        $media->setHash($hash);
        $em->persist($media);
        $em->flush();

        $data = new ReflectionProperty(Media::class, 'imageData')->getValue($media);
        self::assertInstanceOf(ImageData::class, $data);

        if ('hashAbsent' === $reason) {
            $media->resetHash();
            $em->getUnitOfWork()->setOriginalEntityProperty(spl_object_id($media), 'hash', null);
        } elseif ('replacedFileAndDirtyHash' === $reason) {
            $replacement = imagecreatetruecolor(12, 9);
            imagefill($replacement, 0, 0, 0x0000FF);
            imagepng($replacement, $path);
            $replacementHash = sha1_file($path, true);
            self::assertIsString($replacementHash);
            $media->setHash($replacementHash);
        } else {
            match ($reason) {
                'width' => $data->width = 99,
                'height' => $data->height = 99,
                'ratio' => $data->ratio = 0.1,
                'ratioLabel' => $data->ratioLabel = 'dirty',
                'mainColor' => $data->mainColor = '#ffffff',
                default => self::fail('Unknown metadata case'),
            };
        }

        try {
            $media->setFileName('renamed-'.$name);
            $em->flush();

            $replaced = 'replacedFileAndDirtyHash' === $reason;
            self::assertSame($replaced ? [12, 9] : [4, 4], [$media->getWidth(), $media->getHeight()]);
            self::assertSame($replaced ? '#0000ff' : '#000000', $media->getMainColor());
            self::assertFileDoesNotExist($path);
            self::assertFileExists($this->getMediaDir().'/renamed-'.$name);
        } finally {
            $em->remove($media);
            $em->flush();
        }
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    #[TestWith([false, true, false])]
    #[TestWith([true, true, false])]
    #[TestWith([false, true, true, true])]
    #[TestWith([true, true, true, true])]
    public function testRenameAndVichReplacementInOneFlushKeepsUploadedBytes(bool $useReplacingFile, bool $precomputedHash, bool $cleanBeforeUpload = true, bool $crossFormat = false): void
    {
        self::bootKernel();
        $suffix = uniqid();
        $newName = 'vich-renamed-'.$suffix.'.png';
        $dispatcher = $this->createMock(BackgroundTaskDispatcherInterface::class);
        $dispatcher->expects(self::exactly(2))->method('dispatch')->with(
            'image-cache-'.md5($newName),
            ['php', 'bin/console', 'pw:image:cache', $newName],
            'pw:image:cache',
        );
        self::getContainer()->set(BackgroundTaskDispatcherInterface::class, $dispatcher);
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $name = 'vich-replaced-'.$suffix.($crossFormat ? '.jpg' : '.png');
        $media = $this->probeMedia($name, onDisk: true);
        if ($crossFormat) {
            imagejpeg(imagecreatetruecolor(4, 4), $this->getMediaDir().'/'.$name);
            $media->setMimeType('image/jpeg');
        }
        $media->setProjectDir($this->projectDir)->setStoreIn($this->getMediaDir());
        $media->setDimensions([4, 4])->setMainColor('#000000');
        $hash = sha1_file($this->getMediaDir().'/'.$name, true);
        self::assertIsString($hash);
        $media->setHash($hash);
        $em->persist($media);
        $em->flush();

        $path = sys_get_temp_dir().'/vich-replacement-'.$suffix.'.png';
        $image = imagecreatetruecolor(12, 9);
        imagefill($image, 0, 0, 0x0000FF);
        imagepng($image, $path);
        $hash = sha1_file($path, true);
        self::assertIsString($hash);
        $upload = $useReplacingFile ? new ReplacingFile($path) : new UploadedFile($path, basename($path), 'image/png', null, true);

        try {
            if (! $cleanBeforeUpload) {
                // Models a Vich mapping with delete_on_update disabled.
                foreach ($em->getEventManager()->getListeners(Events::preUpdate) as $listener) {
                    if ($listener instanceof CleanListener) {
                        $em->getEventManager()->removeEventListener([Events::preUpdate], $listener);
                    }
                }
            }
            if ($crossFormat) {
                $media->getSlug(); // A form can read the old slug before changing the filename directly.
                $media->setFileName('vich-renamed-'.$suffix.'.jpg');
            }
            $media->setMediaFile($upload);
            if ($precomputedHash) {
                $media->setHash($hash);
            }
            if (! $crossFormat) {
                $media->setSlugForce('vich-renamed-'.$suffix);
            }
            $em->flush();

            self::assertSame($newName, $media->getFileName());
            self::assertFileDoesNotExist($this->getMediaDir().'/'.$name);
            self::assertFileExists($this->getMediaDir().'/'.$newName);
            self::assertSame($hash, sha1_file($this->getMediaDir().'/'.$newName, true));
            self::assertSame($hash, sha1_file($this->getMediaCacheDir().'/md/'.$newName, true));
            $em->refresh($media);
            $persistedHash = $media->getHash();
            $persistedHash = \is_resource($persistedHash) ? stream_get_contents($persistedHash, -1, 0) : $persistedHash;
            self::assertIsString($persistedHash);
            self::assertSame(bin2hex($hash), bin2hex($persistedHash));
            self::assertSame([12, 9], [$media->getWidth(), $media->getHeight()]);
            self::assertSame('#0000ff', $media->getMainColor());
        } finally {
            $em->getConnection()->delete('media', ['id' => $media->id]);
            @unlink($this->getMediaDir().'/'.$media->getFileName());
            @unlink($path);
            @unlink($this->getMediaDir().'/'.$name);
            @unlink($this->getMediaDir().'/vich-renamed-'.$suffix.'.png');
            @unlink($this->getMediaCacheDir().'/md/'.$newName);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testFailedRenameFilesystemChangeKeepsRowAndFileConsistent(bool $replacement): void
    {
        self::bootKernel();
        $dispatcher = $this->createMock(BackgroundTaskDispatcherInterface::class);
        $dispatcher->expects(self::never())->method('dispatch');
        self::getContainer()->set(BackgroundTaskDispatcherInterface::class, $dispatcher);
        $oldName = 'cleanup-old-'.uniqid().'.png';
        $newName = 'cleanup-new-'.uniqid().'.png';
        $storage = $this->createMock(FilesystemOperator::class);
        $method = $replacement ? 'delete' : 'move';
        $arguments = $replacement ? [$oldName] : [$oldName, $newName];
        $failure = $replacement ? UnableToDeleteFile::atLocation($oldName) : UnableToMoveFile::fromLocationTo($oldName, $newName);
        $storage->expects(self::once())->method($method)->with(...$arguments)->willThrowException($failure);
        self::getContainer()->set(MediaStorageAdapter::class, new MediaStorageAdapter($storage, $this->getMediaDir()));
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        imagepng(imagecreatetruecolor(4, 4), $this->getMediaDir().'/'.$oldName);
        if ($replacement) {
            $image = imagecreatetruecolor(12, 9);
            imagefill($image, 0, 0, 0x0000FF);
            imagepng($image, $this->getMediaDir().'/'.$newName);
        }
        $fileNameOnDisk = $replacement ? $newName : $oldName;
        $dimensions = $replacement ? [12, 9] : [4, 4];
        $color = $replacement ? '#0000ff' : '#000000';
        $hash = sha1_file($this->getMediaDir().'/'.$fileNameOnDisk, true);
        self::assertIsString($hash);
        $media = $this->probeMedia($newName, onDisk: false);
        $media->setDimensions($dimensions)->setMainColor($color)->setHash($hash);
        $em->persist($media);
        $em->flush();

        $listener = self::getContainer()->get(MediaStorageListener::class);
        new ReflectionProperty(MediaStorageListener::class, 'pendingRenames')->setValue($listener, [[
            'media' => $media,
            'oldFileName' => $oldName,
            'newFileName' => $newName,
            'moveFrom' => $oldName,
            'replacementUploaded' => $replacement,
            'previousHash' => null,
        ]]);

        try {
            try {
                $listener->postFlush(new PostFlushEventArgs($em));
                self::fail('the failed filesystem change must be reported');
            } catch (UnableToDeleteFile|UnableToMoveFile) {
                $em->refresh($media);
                self::assertSame($fileNameOnDisk, $media->getFileName());
                self::assertSame($hash, sha1_file($this->getMediaDir().'/'.$fileNameOnDisk, true));
                self::assertSame($dimensions, [$media->getWidth(), $media->getHeight()]);
                self::assertSame($color, $media->getMainColor());
                self::assertFileExists($this->getMediaDir().'/'.$oldName);
                if (! $replacement) {
                    self::assertFileDoesNotExist($this->getMediaDir().'/'.$newName);
                }
            }
        } finally {
            $em->getConnection()->delete('media', ['id' => $media->id]);
            @unlink($this->getMediaDir().'/'.$oldName);
            @unlink($this->getMediaDir().'/'.$newName);
        }
    }

    public function testRenameOfStoredPlainFilePreservesItsExplicitJpegExtension(): void
    {
        self::bootKernel();
        $suffix = uniqid();
        $oldName = 'stored-plain-'.$suffix.'.jpeg';
        $newName = 'renamed-plain-'.$suffix.'.jpeg';
        $dispatcher = $this->createMock(BackgroundTaskDispatcherInterface::class);
        $dispatcher->expects(self::once())->method('dispatch')->with(
            'image-cache-'.md5($newName),
            ['php', 'bin/console', 'pw:image:cache', $newName],
            'pw:image:cache',
        );
        self::getContainer()->set(BackgroundTaskDispatcherInterface::class, $dispatcher);
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $media = $this->probeMedia($oldName, onDisk: true);
        imagejpeg(imagecreatetruecolor(4, 4), $this->getMediaDir().'/'.$oldName);
        $hash = sha1_file($this->getMediaDir().'/'.$oldName, true);
        self::assertIsString($hash);
        $media->setHash($hash)->setMimeType('image/jpeg')->setDimensions([4, 4])->setMainColor('#000000');
        $em->persist($media);
        $em->flush();

        try {
            $media->setMediaFile(new File($this->getMediaDir().'/'.$oldName));
            $media->setFileName($newName);
            $em->flush();

            self::assertSame($newName, $media->getFileName());
            self::assertFileExists($this->getMediaDir().'/'.$newName);
            self::assertFileDoesNotExist($this->getMediaDir().'/'.$oldName);
            self::assertSame($hash, sha1_file($this->getMediaDir().'/'.$newName, true));
        } finally {
            $em->getConnection()->delete('media', ['id' => $media->id]);
            @unlink($this->getMediaDir().'/'.$oldName);
            @unlink($this->getMediaDir().'/'.$media->getFileName());
            @unlink($this->getMediaCacheDir().'/md/'.$media->getFileName());
        }
    }

    private function probeMedia(string $fileName, bool $onDisk): Media
    {
        if ($onDisk) {
            imagepng(imagecreatetruecolor(4, 4), $this->getMediaDir().'/'.$fileName);
        }

        $media = new Media();
        $media->setFileName($fileName);
        // Unique: MediaConflictResolver renames a media whose alt another one already has.
        $media->setAlt($fileName);
        $media->setMimeType('image/png');
        $media->setHash(sha1($fileName, true));

        return $media;
    }

    /**
     * // This is not testing MediaListner bug ImageImport (ImageManager Service).
     */
    public function testRenameAndCo(): void
    {
        self::bootKernel();

        $url = 'https://fixture.invalid/media-listener-2.jpg';
        new Filesystem()->copy(__DIR__.'/media/2.jpg', sys_get_temp_dir().'/pushword-safe-image-'.sha1($url), true);

        $mediaEntity = $this->getImporter()->importExternal($url, '1', '', false);
        // $em->persist($mediaEntity);
        self::assertFileExists($this->getMediaDir().'/1-2.jpg');

        // If import twice, return the existing one and not create a new copy
        $mediaEntity = $this->getImporter()->importExternal($url, '1', '', false);
        self::assertFileDoesNotExist($this->getMediaDir().'/1-3.jpg');
        self::assertSame('1-2.jpg', $mediaEntity->getFileName());
        unlink($this->getMediaDir().'/1-2.jpg');
        self::assertFileDoesNotExist($this->getMediaDir().'/1-2.jpg');
    }

    // 1. A new image is properly renamed when another image with the same name already exists (no overwrite)
    public function testRenameNewMediaIfAnotherMediaHasSameName(): void
    {
        $file = __DIR__.'/media/2.jpg';
        $client = $this->loginUser();
        $client->catchExceptions(false);

        $crawler = $this->requestMediaCreateForm($client);
        $fileInput = $crawler->filter('[type="file"]');
        $formId = strtok($fileInput->getNode(0)->getAttribute('name'), '['); // @phpstan-ignore-line
        $form = $crawler->filter('form[method="post"]')->form([
            $formId.'[mediaFile]' => $this->distinctCopy($file),
        ]);
        $client->submit($form);
        self::assertSame(Response::HTTP_FOUND, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        self::assertFileExists($this->getMediaDir().'/2-2.jpg');

        $crawler = $this->requestMediaCreateForm($client);
        $fileInput = $crawler->filter('[type="file"]');
        $formId = strtok($fileInput->getNode(0)->getAttribute('name'), '['); // @phpstan-ignore-line
        $form = $crawler->filter('form[method="post"]')->form([
            $formId.'[mediaFile]' => $this->distinctCopy($file),
            $formId.'[alt]' => '1',
        ]);

        $client->submit($form);
        self::assertSame(Response::HTTP_FOUND, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        self::assertFileExists($this->getMediaDir().'/1-2.jpg');

        $crawler = $this->requestMediaCreateForm($client);
        $fileInput = $crawler->filter('[type="file"]');
        $formId = strtok($fileInput->getNode(0)->getAttribute('name'), '['); // @phpstan-ignore-line
        $form = $crawler->filter('form[method="post"]')->form([
            $formId.'[mediaFile]' => $this->distinctCopy($file),
            $formId.'[slugForce]' => '1',
        ]);

        $client->submit($form);
        self::assertSame(Response::HTTP_FOUND, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        self::assertFileExists($this->getMediaDir().'/1-3.jpg');

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');

        $mediaRepo = $em->getRepository(Media::class);

        $medias = $mediaRepo->findBy([], ['id' => 'DESC'], 3, 0);
        foreach ($medias as $m) {
            $em->remove($m);
        }

        $em->flush();
        self::assertFileDoesNotExist($this->getMediaDir().'/1-4.jpg');
        self::assertFileDoesNotExist($this->getMediaDir().'/1-3.jpg');
    }

    // Todo
    // 1. When I change a slug, the file is properly renamed
    // 2. When I replace a media, it keeps the same file path
    // 3. When I change a name, only the name is modified

    private ?ExternalImageImporter $importer = null;

    private function getImporter(): ExternalImageImporter
    {
        if ($this->importer instanceof ExternalImageImporter) {
            return $this->importer;
        }

        /** @var MediaStorageAdapter $mediaStorage */
        $mediaStorage = self::getContainer()->get(MediaStorageAdapter::class);
        $imageReader = new ImageReader($mediaStorage);
        $imageEncoder = new ImageEncoder();
        $imageCacheManager = new ImageCacheManager([], $this->publicMediaDir, $this->getMediaCacheDir(), $mediaStorage);
        $backgroundTaskDispatcher = self::getContainer()->get(BackgroundTaskDispatcherInterface::class);
        $imageCacheGenerator = new ImageCacheGenerator($imageReader, $imageEncoder, $imageCacheManager, $backgroundTaskDispatcher, $mediaStorage);

        return $this->importer = new ExternalImageImporter(
            $mediaStorage,
            $imageCacheGenerator,
            $this->getMediaDir(),
            $this->projectDir,
            self::getContainer()->get(SafeRemoteFileFetcher::class),
        );
    }

    /** The same picture under the same client name, with bytes of its own: identical bytes are reused, not renamed. */
    private function distinctCopy(string $file): string
    {
        $copy = sys_get_temp_dir().'/'.uniqid('copy-').'/'.basename($file);
        mkdir(\dirname($copy));
        file_put_contents($copy, file_get_contents($file).uniqid());

        return $copy;
    }

    private function requestMediaCreateForm(KernelBrowser $client): Crawler
    {
        $createUrl = $this->generateAdminUrl('admin_media_create');

        return $client->request(Request::METHOD_GET, $createUrl);
    }
}
