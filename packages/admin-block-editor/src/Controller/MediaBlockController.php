<?php

declare(strict_types=1);

namespace Pushword\AdminBlockEditor\Controller;

use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use LogicException;
use Psr\Log\LoggerInterface;
use Pushword\Core\Entity\Media;
use Pushword\Core\Image\ImageCacheManager;
use Pushword\Core\Service\MediaUploadValidator;
use Pushword\Core\Service\SafeRemoteFileFetcher;
use Pushword\Core\Utils\Entity;

use function Safe\json_decode;
use function Safe\json_encode;
use function Safe\mime_content_type;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

#[IsGranted('ROLE_EDITOR')]
final class MediaBlockController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        #[Autowire(param: 'pw.public_media_dir')]
        private readonly string $publicMediaDir,
        private readonly ImageCacheManager $imageCacheManager,
        private readonly MediaUploadValidator $mediaUploadValidator,
        private readonly SafeRemoteFileFetcher $remoteFileFetcher,
        private readonly LoggerInterface $logger,
        private readonly Filesystem $filesystem = new Filesystem(),
    ) {
    }

    #[Route('/admin/media/block', name: 'admin_media_block', methods: ['POST'])]
    public function manage(Request $request, string $publicMediaDir): Response
    {
        // The endpoint is ROLE_EDITOR-gated, so surfacing the real reason (bad
        // mime, dedup lookup, image processing, disk write…) to the editor is
        // safe and spares them the opaque "Veuillez réessayer." generic message.
        try {
            return $this->upload($request, $publicMediaDir);
        } catch (Throwable $throwable) {
            $this->logger->error('Media block upload failed: {message}', [
                'message' => $throwable->getMessage(),
                'exception' => $throwable,
            ]);

            return new JsonResponse([
                'success' => 0,
                'error' => $throwable->getMessage(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    private function upload(Request $request, string $publicMediaDir): Response
    {
        /** @var Media|UploadedFile|null $mediaFile */
        $mediaFile = '' !== $request->getContent() && '0' !== $request->getContent() ? $this->getMediaFrom($request->getContent())
            : $request->files->get('image');

        if (! $mediaFile instanceof File && ! $mediaFile instanceof Media) {
            throw new LogicException('No image received (empty upload or unsupported field).');
        }

        if ($mediaFile instanceof Media) {
            $media = $mediaFile;
        } else {
            $this->mediaUploadValidator->validate($mediaFile);
            $media = new Media();
            $media->setMediaFile($mediaFile);

            $duplicate = $this->em->getRepository(Media::class)->findOneBy(['hash' => $media->getHash()]);
            if ($duplicate instanceof Media) {
                $media = $duplicate;
            } else {
                // A refusal is the editor's to read, not a failure to log: the image
                // tool shows `error` in its notice.
                $violations = $this->mediaUploadValidator->validateMedia($media);
                if (\count($violations) > 0) {
                    return new JsonResponse([
                        'success' => 0,
                        'error' => (string) $violations->get(0)->getMessage(),
                    ], Response::HTTP_UNPROCESSABLE_ENTITY);
                }

                $this->em->persist($media);
                $this->em->flush();
            }
        }

        $url = $media->isImage() ? $this->imageCacheManager->getBrowserPath($media->getFileName())
            : '/'.$publicMediaDir.'/'.$media->getFileName();

        return new Response(json_encode([
            'success' => 1,
            'file' => $this->exportMedia($media, $url),
        ]));
    }

    #[Route('/admin/media/resolve/{fileName}', name: 'admin_media_resolve', requirements: ['fileName' => Requirement::CATCH_ALL], methods: ['GET'])]
    public function resolve(string $fileName): JsonResponse
    {
        $fileName = urldecode($fileName);

        $media = $this->em->getRepository(Media::class)->findOneByFileNameOrHistory($fileName);

        if (null === $media) {
            throw $this->createNotFoundException();
        }

        return new JsonResponse(['fileName' => $media->getFileName()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function exportMedia(Media $media, string $url): array
    {
        $properties = Entity::getProperties($media);

        $data = [];
        foreach ($properties as $property) {
            if (\in_array($property, ['hash', 'storeIn'], true)) { // properties to ignore for export  'id',
                continue;
            }

            $getter = 'get'.ucfirst($property);
            $data[$property] = $media->{$getter}(); // @phpstan-ignore-line
        }

        $data['url'] = $url;
        // Aliases matching the editor's UploadResponse shape (file.media / file.name).
        $data['media'] = $media->getFileName();
        $data['name'] = $media->getAlt();

        return $data;
    }

    private function getMediaFrom(string $content): Media|UploadedFile
    {
        $content = json_decode($content, true);

        if (! \is_array($content) || (! isset($content['url']) && ! isset($content['id']))) {
            throw new LogicException('URL not sent by editor.js ?!');
        }

        if (isset($content['id'])) {
            if (! \is_scalar($content['id'])) {
                throw new InvalidArgumentException('Content ID must be a scalar value');
            }

            return $this->getMediaFileFromId((string) $content['id']);
        }

        if (! \is_string($content['url'])) {
            throw new InvalidArgumentException('Content URL must be a string');
        }

        if (str_starts_with($content['url'], '/'.$this->publicMediaDir.'/default/')) {
            return $this->getMediaFromMedia(substr($content['url'], \strlen('/'.$this->publicMediaDir.'/default/')));
        }

        return $this->getMediaFileFromUrl($content['url']);
    }

    private function getMediaFromMedia(string $media): Media
    {
        if (($media = $this->em->getRepository(Media::class)->findOneBy(['fileName' => $media])) === null) {
            throw new LogicException('Media not found');
        }

        return $media;
    }

    /**
     * Store in tmp system dir a cache from dist URL.
     */
    private function getMediaFileFromUrl(string $url): UploadedFile
    {
        $path = parse_url($url, \PHP_URL_PATH);
        if (! \is_string($path) || '' === basename($path)) {
            throw new LogicException("URL doesn't contain file name");
        }

        $fileContent = $this->remoteFileFetcher->fetch($url);

        $originalName = rawurldecode(basename($path));
        $filePath = tempnam(sys_get_temp_dir(), 'pushword-media-');
        if (false === $filePath) {
            throw new LogicException('Could not create a temporary upload file.');
        }

        $this->filesystem->dumpFile($filePath, $fileContent);

        $mimeType = mime_content_type($filePath);

        return new UploadedFile($filePath, $originalName, $mimeType, null, true);
    }

    private function getMediaFileFromId(string $id): Media
    {
        $id = (int) $id;
        if (($media = $this->em->getRepository(Media::class)->findOneBy(['id' => $id])) === null) {
            throw new LogicException('Media not found');
        }

        return $media;
    }
}
