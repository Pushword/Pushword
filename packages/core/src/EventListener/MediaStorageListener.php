<?php

declare(strict_types=1);

namespace Pushword\Core\EventListener;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PreFlushEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Exception;
use LogicException;
use Pushword\Core\Entity\Media;
use Pushword\Core\Image\ImageCacheGenerator;
use Pushword\Core\Image\ImageCacheManager;
use Pushword\Core\Repository\MediaRepository;
use Pushword\Core\Service\MediaAuditLog;
use Pushword\Core\Service\MediaConflictResolver;
use Pushword\Core\Service\MediaStorageAdapter;
use Pushword\Core\Service\PdfOptimizer;
use Pushword\Core\Utils\Filepath;
use Pushword\Core\Utils\MediaFileName;

use function Safe\sha1_file;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;
use Vich\UploaderBundle\Event\Event;
use Vich\UploaderBundle\FileAbstraction\ReplacingFile;

#[AutoconfigureTag('doctrine.orm.entity_listener', ['entity' => '%pw.entity_media%', 'event' => 'postLoad'])]
#[AutoconfigureTag('doctrine.orm.entity_listener', ['entity' => '%pw.entity_media%', 'event' => 'postPersist'])]
#[AutoconfigureTag('doctrine.orm.entity_listener', ['entity' => '%pw.entity_media%', 'event' => 'preFlush'])]
#[AutoconfigureTag('doctrine.orm.entity_listener', ['entity' => '%pw.entity_media%', 'event' => 'preUpdate'])]
#[AutoconfigureTag('doctrine.orm.entity_listener', ['entity' => '%pw.entity_media%', 'event' => 'preRemove'])]
#[AutoconfigureTag('kernel.event_listener', ['event' => 'vich_uploader.post_upload'])]
#[AsDoctrineListener(event: Events::postFlush)]
final class MediaStorageListener implements ResetInterface
{
    /**
     * Renames whose row is written but whose file has not moved yet.
     *
     * @var list<array{media: Media, oldFileName: string, newFileName: string, moveFrom: string|null, previousHash: string|null, replacementUploaded: bool}>
     */
    private array $pendingRenames = [];

    public function __construct(
        private readonly string $projectDir,
        private readonly MediaStorageAdapter $mediaStorage,
        private readonly ImageCacheGenerator $imageCacheGenerator,
        private readonly ImageCacheManager $imageCacheManager,
        private readonly PdfOptimizer $pdfOptimizer,
        private readonly MediaConflictResolver $conflictResolver,
        private readonly MediaRepository $mediaRepository,
        private readonly MediaAuditLog $auditLog,
    ) {
    }

    public function postLoad(Media $media): void
    {
        $media->setProjectDir($this->projectDir);
    }

    public function postPersist(Media $media): void
    {
        $this->auditLog->created($media);
    }

    public function preFlush(Media $media, PreFlushEventArgs $event): void
    {
        $file = $media->getMediaFile();
        if (! $file instanceof UploadedFile && ! $file instanceof ReplacingFile) {
            return;
        }

        $unitOfWork = $event->getObjectManager()->getUnitOfWork();
        if ($unitOfWork->isScheduledForInsert($media)) {
            return;
        }

        // Vich needs preUpdate even when both timestamps convert to the same second.
        $unitOfWork->propertyChanged($media, 'updatedAt', $unitOfWork->getOriginalEntityData($media)['updatedAt'], $media->updatedAt);
        $unitOfWork->scheduleForUpdate($media);
    }

    /**
     * Only decides here; the filesystem work happens in {@see self::postFlush()}. What a
     * rename cannot survive is being half-done, so the checks that can refuse it — dest
     * taken, source gone — stay on this side of the commit, where throwing still rolls
     * the row back.
     */
    public function preUpdate(Media $media, PreUpdateEventArgs $preUpdateEventArgs): void
    {
        $file = $media->getMediaFile();
        if ($preUpdateEventArgs->hasChangedField('fileName')) {
            $oldFileName = $preUpdateEventArgs->getOldValue('fileName');
            if (! \is_string($oldFileName) || '' === $oldFileName) {
                throw new LogicException();
            }

            if ($file instanceof UploadedFile || $file instanceof ReplacingFile) {
                // Choose the upload extension before validating and planning its destination.
                $media->setSlugForce(Filepath::removeExtension($media->getFileName()));
            }
            if ($oldFileName !== $media->getFileName()) {
                $this->planRename($media, $oldFileName, $preUpdateEventArgs);
            }
        }

        if ($preUpdateEventArgs->hasChangedField('hash')) {
            $path = $file instanceof UploadedFile || $file instanceof ReplacingFile
                ? $file->getPathname()
                : $this->mediaStorage->getLocalPath($this->fileNameOnDisk($media));
            $newHash = sha1_file($path, true);
            $media->setHash($newHash);
            $preUpdateEventArgs->setNewValue('hash', $newHash);
        }
    }

    /**
     * The old name is the one the row holds, read from the changeset. It used to be a name
     * the entity remembered itself, and a new media remembered the one MediaConflictResolver
     * had just refused it because another media held it.
     */
    private function planRename(Media $media, string $oldFileName, PreUpdateEventArgs $event): void
    {
        $this->conflictResolver->resolveConflicts($media);

        $moveFrom = $this->resolveMoveSource($oldFileName, $media->getFileName());
        $this->refuseToTakeAnotherMediaFile($media, $oldFileName);
        if (null !== $moveFrom && $moveFrom !== $oldFileName) {
            $this->refuseToTakeAnotherMediaFile($media, $moveFrom);
        }

        $this->pendingRenames[] = [
            'media' => $media,
            'oldFileName' => $oldFileName,
            'newFileName' => $media->getFileName(),
            'moveFrom' => $moveFrom,
            'previousHash' => $this->persistedImageHash($media, $event),
            'replacementUploaded' => false,
        ];
    }

    private function persistedImageHash(Media $media, PreUpdateEventArgs $event): ?string
    {
        foreach (['imageData.width', 'imageData.height', 'imageData.ratio', 'imageData.ratioLabel', 'imageData.mainColor'] as $field) {
            if ($event->hasChangedField($field)) {
                return null;
            }
        }

        // Doctrine's snapshot already contains current values during preUpdate.
        // A dirty hash must come from the changeset, before this listener recomputes it.
        // getHash() cannot be used: it fills an absent hash from the current file.
        $original = $event->getObjectManager()->getUnitOfWork()->getOriginalEntityData($media);
        $hash = $event->hasChangedField('hash') ? $event->getOldValue('hash') : ($original['hash'] ?? null);
        if (\is_resource($hash)) {
            $position = ftell($hash);
            $value = stream_get_contents($hash, -1, 0);
            if (false !== $position) {
                fseek($hash, $position);
            }

            $hash = $value;
        }

        return \is_string($hash) ? $hash : null;
    }

    /**
     * A rename moves the file at the old name and purges its derivatives. When that name is
     * also another media's current one, both belong to that media: two rows sharing a name
     * is how a media lost its file to a newer one renamed away from it (production,
     * 2026-10-15). Refused here, the row rolls back and neither file moves.
     */
    private function refuseToTakeAnotherMediaFile(Media $media, string $fileName): void
    {
        $holder = $this->mediaRepository->findOtherMediaNamed($fileName, $media->id);
        if (! $holder instanceof Media) {
            return;
        }

        throw new Exception(\sprintf('Cannot rename media #%d: `%s` is also the file of media #%d', $media->id, $fileName, $holder->id));
    }

    /**
     * The filesystem side of a rename, run once the row is committed.
     *
     * It used to run in preUpdate, inside the flush: the file was moved, the image work
     * that follows overran the memory limit, and the rolled-back transaction left the DB
     * naming a file that no longer existed — every reference to it 404ing until someone
     * noticed (production, 2026-08-16). Past the commit, nothing here can contradict the
     * row anymore; the one step that still could, the move, puts the old name back.
     *
     * Nothing here flushes — the revert goes to the connection directly — so this cannot
     * re-enter.
     */
    public function postFlush(PostFlushEventArgs $postFlushEventArgs): void
    {
        if ([] === $this->pendingRenames) {
            return;
        }

        $pending = $this->pendingRenames;
        $this->pendingRenames = [];

        foreach ($pending as $rename) {
            $this->applyRename($postFlushEventArgs->getObjectManager(), $rename);
        }
    }

    public function preRemove(Media $media): void
    {
        $this->auditLog->removed($media);

        // Rows an older version left naming one file: the file and its derivatives stay
        // with the other media, so removing the wrong row is how such a pair is repaired.
        if ($this->mediaRepository->findOtherMediaNamed($media->getFileName(), $media->id) instanceof Media) {
            return;
        }

        if ($this->mediaStorage->fileExists($media->getFileName())) {
            $this->mediaStorage->delete($media->getFileName());
        }

        $this->imageCacheManager->remove($media);
    }

    public function onVichUploaderPostUpload(Event $event): void
    {
        $media = $this->getMediaFromEvent($event);

        // Stored: Vich has swapped the upload for a File named by its storage path, which
        // is not a local one. Release it, or anything reading it later in the request — a
        // second validation, a rename — fails on it.
        $media->setMediaFile();

        foreach ($this->pendingRenames as $index => $rename) {
            if ($rename['media'] === $media) {
                $this->pendingRenames[$index]['newFileName'] = $media->getFileName();
                $this->pendingRenames[$index]['replacementUploaded'] = true;
                $this->pendingRenames[$index]['previousHash'] = null;
            }
        }

        if ($media->isImage()) {
            $this->imageCacheManager->remove($media);
            $this->imageCacheGenerator->generateQuickPreview($media);
            $this->imageCacheGenerator->runBackgroundCacheGeneration($media->getFileName());

            return;
        }

        $this->imageCacheManager->ensurePublicSymlink($media);

        if ('application/pdf' === $media->getMimeType()) {
            $this->pdfOptimizer->runBackgroundOptimization($media->getFileName());
        }
    }

    /** A flush that threw between the decision and the move must not leave it to the next one. */
    public function reset(): void
    {
        $this->pendingRenames = [];
    }

    /**
     * Where the bytes are *now*. Deferring the move split the name the row carries from the
     * name on disk for the length of a flush, so anything reading the file from inside one —
     * the hash above — has to ask, not assume.
     */
    private function fileNameOnDisk(Media $media): string
    {
        foreach ($this->pendingRenames as $rename) {
            if ($rename['media'] === $media && null !== $rename['moveFrom']) {
                return $rename['moveFrom'];
            }
        }

        return $media->getFileName();
    }

    /**
     * @return string|null the name to move from, or null when the file already sits at its
     *                     new name — a previous run renamed it and crashed before the DB caught up
     */
    private function resolveMoveSource(string $oldFileName, string $newFileName): ?string
    {
        $sourceExists = $this->mediaStorage->fileExists($oldFileName);
        $destExists = $this->mediaStorage->fileExists($newFileName);

        if ($destExists && $sourceExists) {
            throw new Exception('Impossible to rename '.$oldFileName.' to '.$newFileName.'. File already exists');
        }

        if ($sourceExists) {
            return $oldFileName;
        }

        if ($destExists) {
            return null;
        }

        // A previous run may have renamed the source to its normalized form but crashed
        // before the DB was updated. The conflict resolver may now pick a different dest
        // (e.g. with a -2 suffix for an alt conflict), so check the normalized source too.
        $normalizedOldFileName = MediaFileName::normalizeFromString($oldFileName);
        if ($normalizedOldFileName !== $oldFileName && $this->mediaStorage->fileExists($normalizedOldFileName)) {
            return $normalizedOldFileName;
        }

        throw new Exception('Cannot rename '.$oldFileName.': file not found on disk');
    }

    /** @param array{media: Media, oldFileName: string, newFileName: string, moveFrom: string|null, previousHash: string|null, replacementUploaded: bool} $rename */
    private function applyRename(EntityManagerInterface $entityManager, array $rename): void
    {
        $media = $rename['media'];

        if (null !== $rename['moveFrom']) {
            if ($rename['replacementUploaded']) {
                // Vich already published the new bytes; failed cleanup must keep the new row.
                $this->mediaStorage->delete($rename['moveFrom']);
            } else {
                try {
                    $this->mediaStorage->move($rename['moveFrom'], $rename['newFileName']);
                } catch (Throwable $throwable) {
                    $this->revertFileName($entityManager, $media, $rename['oldFileName']);

                    throw $throwable;
                }
            }
        }

        $this->auditLog->renamed($media, $rename['oldFileName'], $rename['newFileName']);
        $this->imageCacheManager->remove($rename['oldFileName']);
        $this->imageCacheGenerator->generateQuickPreview($media, $rename['previousHash']);
        $this->imageCacheGenerator->runBackgroundCacheGeneration($rename['newFileName']);
    }

    /**
     * The row is committed, so keeping it honest means writing the old name straight back.
     * fileNameHistory keeps the name it gained: it is a resolution index, and an entry
     * pointing at the media that already answers to that name resolves to the same row.
     */
    private function revertFileName(EntityManagerInterface $entityManager, Media $media, string $oldFileName): void
    {
        if (null === $media->id) {
            return;
        }

        $classMetadata = $entityManager->getClassMetadata($media::class);

        $entityManager->getConnection()->update(
            $classMetadata->getTableName(),
            [$classMetadata->getColumnName('fileName') => $oldFileName],
            [$classMetadata->getColumnName('id') => $media->id],
        );
    }

    private function getMediaFromEvent(Event $event): Media
    {
        $media = $event->getObject();
        if (! $media instanceof Media) {
            throw new LogicException();
        }

        return $media;
    }
}
