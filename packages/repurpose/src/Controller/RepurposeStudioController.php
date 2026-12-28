<?php

declare(strict_types=1);

namespace Pushword\Repurpose\Controller;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Pushword\Core\Collaboration\LivePresence;
use Pushword\Core\Entity\Media;
use Pushword\Core\Entity\Page;
use Pushword\Core\Repository\MediaRepository;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Repurpose\Entity\SocialPost;
use Pushword\Repurpose\Model\Carousel;
use Pushword\Repurpose\Model\Counter;
use Pushword\Repurpose\Model\FreeText;
use Pushword\Repurpose\Model\Slide;
use Pushword\Repurpose\Repository\SocialPostRepository;
use Pushword\Repurpose\Service\AudioAssetException;
use Pushword\Repurpose\Service\BackgroundEffectRegistry;
use Pushword\Repurpose\Service\CarouselFactory;
use Pushword\Repurpose\Service\ContrastAdvisor;
use Pushword\Repurpose\Service\CreatorAdvisor;
use Pushword\Repurpose\Service\CreatorResolverInterface;
use Pushword\Repurpose\Service\ExportBuilder;
use Pushword\Repurpose\Service\FontInstaller;
use Pushword\Repurpose\Service\FontPairingRegistry;
use Pushword\Repurpose\Service\FormatRegistry;
use Pushword\Repurpose\Service\MetadataStripper;
use Pushword\Repurpose\Service\NetworkRegistry;
use Pushword\Repurpose\Service\PinImageStore;
use Pushword\Repurpose\Service\PinterestShare;
use Pushword\Repurpose\Service\SlideRenderer;
use Pushword\Repurpose\Service\VideoBuilder;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The carousel studio: renders a stored SocialPost's deck to inlined SVG slides
 * for preview and export. The SVGs are the canonical artifact — the same bytes an
 * agent reads and the exporter rasterises.
 */
#[IsGranted('ROLE_EDITOR')]
final class RepurposeStudioController extends AbstractController
{
    public function __construct(
        private readonly SocialPostRepository $repository,
        private readonly CarouselFactory $factory,
        private readonly SlideRenderer $renderer,
        private readonly ContrastAdvisor $contrastAdvisor,
        private readonly CreatorAdvisor $creatorAdvisor,
        private readonly CreatorResolverInterface $creatorResolver,
        private readonly ExportBuilder $exportBuilder,
        private readonly MetadataStripper $stripper,
        private readonly VideoBuilder $videoBuilder,
        private readonly PinImageStore $pinImageStore,
        private readonly PinterestShare $pinterestShare,
        private readonly NetworkRegistry $networks,
        private readonly FormatRegistry $formats,
        private readonly ValidatorInterface $validator,
        private readonly EntityManagerInterface $entityManager,
        private readonly SiteRegistry $siteRegistry,
        private readonly MediaRepository $mediaRepository,
        private readonly FontInstaller $fontInstaller,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/admin/repurpose/studio/{id}', name: 'repurpose_studio', requirements: ['id' => '\d+'])]
    public function studio(int $id, Request $request): Response
    {
        $post = $this->loadPost($id);

        $carousel = $this->factory->fromArray($post->spec);
        // A spec synced from another machine may name fonts not downloaded here yet.
        $this->fontInstaller->installPairing($carousel->fontPairing);
        $creator = $this->creatorResolver->resolve($carousel, $post->host);

        // Safe to embed inside a <script> block (escapes </script>, quotes, etc.).
        $scriptFlags = \JSON_HEX_TAG | \JSON_HEX_APOS | \JSON_HEX_QUOT | \JSON_HEX_AMP | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE;

        $networkUrls = [];
        foreach (NetworkRegistry::keys() as $network) {
            $networkUrls[$network] = $this->generateUrl('repurpose_studio_network', ['id' => $post->id, 'network' => $network]);
        }

        $limits = NetworkRegistry::NETWORKS[$carousel->network]['limits'] ?? [];

        return $this->render('@PushwordRepurpose/studio.html.twig', [
            'post' => $post,
            'carousel' => $carousel,
            // Slides preview at the network's mobile-feed width, so "is the text
            // big enough?" is judged at the size a scrolling viewer actually sees.
            'feedWidth' => $this->networks->mobileWidth($carousel->network),
            'slideLimit' => $limits['maxSlides'] ?? $limits['maxPages'] ?? null,
            'backUrl' => $this->backUrl($request),
            'specJs' => json_encode($post->spec, $scriptFlags),
            'videoJs' => json_encode($this->renderedVideo($carousel->video), $scriptFlags),
            'slidesJs' => json_encode($this->renderer->renderDeck($carousel, $creator), $scriptFlags),
            'vocabJs' => json_encode($this->vocabulary($carousel->network, $post->host), $scriptFlags),
            'backgroundEffectsJs' => json_encode($this->backgroundEffects(), $scriptFlags),
            'defaultsJs' => json_encode([
                'bg' => SlideRenderer::DEFAULT_BG,
                'text' => SlideRenderer::DEFAULT_TEXT,
                'accent' => SlideRenderer::DEFAULT_ACCENT,
            ], $scriptFlags),
            'networkUrlsJs' => json_encode($networkUrls, $scriptFlags),
            'pageSlugs' => $this->pageSlugsForHost($post->host),
        ]);
    }

    /** @return array{url: string, name: string}|null */
    private function renderedVideo(?string $filename): ?array
    {
        if (null === $filename) {
            return null;
        }

        $media = $this->mediaRepository->findOneByFileNameOrHistory($filename);
        if (! $media instanceof Media || ! \in_array($media->getMimeType(), ['video/mp4', 'video/webm'], true)) {
            return null;
        }

        return [
            'url' => $this->generateUrl('pushword_media_download', ['media' => $media->getFileName()]),
            'name' => $media->getFileName(),
        ];
    }

    /**
     * Create a page-less "standalone" carousel — a blank draft not derived from any
     * page — on the default host and open it in the studio. Standalone posts are
     * keyed by a generated `standalone/{token}` slug so identity, per-network
     * uniqueness and flat-file sync all keep working unchanged; the studio can later
     * link it to a real page (or detach it again).
     */
    #[Route('/admin/repurpose/studio/new', name: 'repurpose_studio_new', methods: ['GET', 'POST'])]
    public function create(Request $request): Response
    {
        if (! $request->isMethod('POST')) {
            return $this->renderConfirmation('Carousel', 'repurpose_create');
        }

        if (! $this->isCsrfTokenValid('repurpose_create', $request->request->getString('_csrf_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $post = new SocialPost();
        $post->host = $this->siteRegistry->getHosts()[0] ?? '';
        $post->spec = [
            'page' => $this->mintStandaloneSlug(),
            'network' => 'linkedin',
            'format' => 'linkedin-4-5',
            'status' => 'draft',
            'slides' => [['layout' => 'center', 'align' => 'center', 'title' => $this->translator->trans('repurposeStudioNewCarousel')]],
        ];

        $this->entityManager->persist($post);
        $this->entityManager->flush();

        return $this->redirectToRoute('repurpose_studio', ['id' => $post->id]);
    }

    /**
     * Switch the studio to another network for the same page: reuse that network's
     * existing carousel, or clone this one's content into a fresh draft (retargeted
     * to the network's primary format) so a page can be recut for every platform
     * from one starting point. A carousel's own network is fixed — this navigates
     * to a *sibling* post, it never re-keys the current one.
     */
    #[Route('/admin/repurpose/studio/{id}/network/{network}', name: 'repurpose_studio_network', requirements: ['id' => '\d+', 'network' => '[a-z]+'], methods: ['GET', 'POST'])]
    public function switchNetwork(int $id, string $network, Request $request): Response
    {
        $post = $this->loadPost($id);

        if (! \in_array($network, NetworkRegistry::keys(), true)) {
            throw new NotFoundHttpException('Unknown network.');
        }

        if ($network === $post->network) {
            return $this->redirectToRoute('repurpose_studio', ['id' => $id]);
        }

        $sibling = $this->repository->findOneBy(['host' => $post->host, 'page' => $post->page, 'network' => $network]);
        if (null !== $sibling) {
            return $this->redirectToRoute('repurpose_studio', ['id' => $sibling->id]);
        }

        $csrfId = 'repurpose_network_'.$id.'_'.$network;
        if (! $request->isMethod('POST')) {
            $note = match ($network) {
                'x' => 'X',
                'youtube', 'tiktok' => 'Vertical',
                default => null,
            };

            return $this->renderConfirmation(
                'Network',
                $csrfId,
                $this->generateUrl('repurpose_studio', ['id' => $id]),
                ['%network%' => NetworkRegistry::NETWORKS[$network]['label']],
                $note,
            );
        }

        if (! $this->isCsrfTokenValid($csrfId, $request->request->getString('_csrf_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $sibling = $this->createSiblingForNetwork($post, $network);

        return $this->redirectToRoute('repurpose_studio', ['id' => $sibling->id]);
    }

    /**
     * Re-renders an edited spec to SVG slides **without persisting** — the studio
     * calls this on every keystroke for a live preview. Invalid specs come back as
     * `{path, message}` violations so the editor lints as you type; the deck only
     * updates once the spec is valid.
     */
    #[Route('/admin/repurpose/studio/{id}/preview', name: 'repurpose_studio_preview', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function preview(int $id, Request $request): JsonResponse
    {
        $post = $this->loadPost($id);

        $spec = $this->decodePinnedSpec($post, $request);
        if (null === $spec) {
            return new JsonResponse(['error' => 'Expected a JSON carousel spec.'], Response::HTTP_BAD_REQUEST);
        }

        $carousel = $this->factory->fromArray($spec);
        $violations = $this->violations($carousel);
        if ([] !== $violations) {
            return new JsonResponse(['violations' => $violations], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse($this->deckPreview($carousel, $post->host));
    }

    #[Route('/admin/repurpose/studio/{id}/preview', name: 'repurpose_studio_saved_preview', requirements: ['id' => '\\d+'], methods: ['GET'])]
    public function savedPreview(int $id): JsonResponse
    {
        $post = $this->loadPost($id);
        $carousel = $this->factory->fromArray($post->spec);
        $this->fontInstaller->installPairing($carousel->fontPairing);

        return new JsonResponse([
            'revision' => $post->revision(),
            'spec' => $post->spec,
            ...$this->deckPreview($carousel, $post->host),
        ], headers: ['Cache-Control' => 'no-store']);
    }

    /** @return array{slides: array<int, string>, video: array{url: string, name: string}|null, warnings: list<array{path: string, message: string}>} */
    private function deckPreview(Carousel $carousel, string $host): array
    {
        return [
            'slides' => $this->renderer->renderDeck($carousel, $this->creatorResolver->resolve($carousel, $host)),
            'video' => $this->renderedVideo($carousel->video),
            'warnings' => [
                ...$this->contrastAdvisor->warnings($carousel),
                ...$this->creatorAdvisor->warnings($carousel, $host),
            ],
        ];
    }

    #[Route('/admin/repurpose/studio/{id}/revision', name: 'repurpose_studio_revision', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function revision(int $id, LivePresence $presence): JsonResponse
    {
        $post = $this->loadPost($id);

        return new JsonResponse([
            'revision' => $post->revision(),
            'collaborative' => $presence->isActive('repurpose:'.$post->id),
        ], headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/admin/repurpose/studio/{id}/save', name: 'repurpose_studio_save', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function save(int $id, Request $request): JsonResponse
    {
        $post = $this->loadPost($id);

        $expected = $request->headers->get('If-Match');
        if (null === $expected || '' === $expected) {
            return new JsonResponse(['error' => 'Missing If-Match header'], Response::HTTP_PRECONDITION_REQUIRED);
        }

        if ($expected !== $post->revision()) {
            return $this->saveConflict();
        }

        $spec = $this->decodePinnedSpec($post, $request);
        if (null === $spec) {
            return new JsonResponse(['error' => 'Expected a JSON carousel spec.'], Response::HTTP_BAD_REQUEST);
        }

        $violations = $this->violations($this->factory->fromArray($spec));
        if ([] !== $violations) {
            return new JsonResponse(['violations' => $violations], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $page = \is_string($spec['page'] ?? null) ? $spec['page'] : $post->page;
        $existing = $this->repository->findOneByKey($post->host, $page, $post->network);
        if ($existing instanceof SocialPost && $existing->id !== $post->id) {
            return $this->pageConflict();
        }

        $post->spec = $spec;

        try {
            $this->entityManager->flush();
        } catch (OptimisticLockException) {
            return $this->saveConflict();
        } catch (UniqueConstraintViolationException) {
            return $this->pageConflict();
        }

        return new JsonResponse(['ok' => true, 'revision' => $post->revision()]);
    }

    private function saveConflict(): JsonResponse
    {
        return new JsonResponse(['error' => 'revision_mismatch'], Response::HTTP_CONFLICT);
    }

    private function pageConflict(): JsonResponse
    {
        return new JsonResponse(['violations' => [['path' => 'page', 'message' => $this->translator->trans('repurposeStudioPageConflict')]]], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * Returns a downloadable `.zip`. Two payloads, one endpoint:
     *  - `{slides: [dataURL, …]}` — the browser-rasterised PNGs → PNGs + caption
     *    (plus a PDF for document networks);
     *  - `{svgs: [svg, …]}` — the on-screen self-contained SVGs → a vector archive
     *    of `.svg` files + caption, no rasterisation.
     */
    #[Route('/admin/repurpose/studio/{id}/export', name: 'repurpose_studio_export', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function export(int $id, Request $request): Response
    {
        $post = $this->loadPost($id);
        $carousel = $this->factory->fromArray($post->spec);

        $data = json_decode($request->getContent(), true);

        if (\is_array($data) && isset($data['svgs']) && \is_array($data['svgs'])) {
            $svgs = array_values(array_filter($data['svgs'], static fn (mixed $s): bool => \is_string($s) && '' !== $s));
            $zip = $this->exportBuilder->buildSvgArchive($svgs, $carousel->caption ?? '', array_values($carousel->hashtags));

            return $this->zipResponse($zip, $this->slugFilename($post->page, $carousel->network).'-svg');
        }

        if (! \is_array($data) || ! isset($data['slides']) || ! \is_array($data['slides'])) {
            return new JsonResponse(['error' => 'Expected {slides: [dataURL, …]} or {svgs: [svg, …]}.'], Response::HTTP_BAD_REQUEST);
        }

        $pngs = $this->decodeSlidePngs($data['slides']);

        $withPdf = 'pdf' === ($this->networks->get($carousel->network)['export'] ?? 'images');

        $zip = $this->exportBuilder->build($pngs, $carousel->caption ?? '', array_values($carousel->hashtags), $withPdf);

        return $this->zipResponse($zip, $this->slugFilename($post->page, $carousel->network));
    }

    private function zipResponse(string $zip, string $filename): Response
    {
        return new Response($zip, Response::HTTP_OK, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="'.$filename.'.zip"',
        ]);
    }

    /** @param array<string, string> $parameters */
    private function renderConfirmation(string $action, string $csrfId, string $cancelUrl = '/admin', array $parameters = [], ?string $note = null): Response
    {
        $key = 'repurposeConfirmation'.$action;

        return $this->render('@PushwordRepurpose/action_confirmation.html.twig', [
            'button' => $this->translator->trans($key.'Button'),
            'cancelUrl' => $cancelUrl,
            'csrfId' => $csrfId,
            'message' => $this->translator->trans($key, $parameters).(null === $note ? '' : ' '.$this->translator->trans($key.$note)),
            'title' => $this->translator->trans($key.'Title', $parameters),
        ]);
    }

    /**
     * Encodes the browser-rasterised slide PNGs into a single `.mp4` slideshow at
     * the carousel's output size — a shareable video (TikTok, Reels, Shorts…) from
     * the same frames the .zip export ships. ffmpeg is the site's own dependency:
     * without it this returns a 503 telling the user to install it, while every
     * other export keeps working.
     */
    #[Route('/admin/repurpose/studio/{id}/export-video', name: 'repurpose_studio_export_video', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function exportVideo(int $id, Request $request): Response
    {
        $post = $this->loadPost($id);
        $carousel = $this->factory->fromArray($post->spec);

        // Validate the request before reporting a server capability: a malformed
        // body (400) or invalid audio settings (422) are reported whether or not
        // ffmpeg is installed.
        $data = json_decode($request->getContent(), true);
        if (! \is_array($data) || ! isset($data['slides']) || ! \is_array($data['slides'])) {
            return new JsonResponse(['error' => 'Expected {slides: [dataURL, …]}.'], Response::HTTP_BAD_REQUEST);
        }

        $pngs = $this->decodeSlidePngs($data['slides']);
        if ([] === $pngs) {
            return new JsonResponse(['error' => 'No slides to encode.'], Response::HTTP_BAD_REQUEST);
        }

        // The PNGs represent the current editor state, including unsaved audio edits.
        if (\array_key_exists('audio', $data)) {
            $carousel->audio = $this->factory->fromArray(['audio' => $data['audio']])->audio;
        }

        $violations = $this->violations($carousel, 'audio');
        if ([] !== $violations) {
            return new JsonResponse(['violations' => $violations], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (! $this->videoBuilder->available()) {
            return new JsonResponse([
                'error' => $this->translator->trans('repurposeStudioFfmpegMissing'),
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $format = $carousel->format;

        try {
            $mp4 = $this->videoBuilder->build($pngs, $this->formats->width($format), $this->formats->height($format), $carousel->audio);
        } catch (AudioAssetException $audioAssetException) {
            return new JsonResponse(['violations' => [['path' => $audioAssetException->path, 'message' => $this->translator->trans('repurposeStudioAudioUnusable')]]], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (RuntimeException $runtimeException) {
            return new JsonResponse(['error' => $this->translator->trans('repurposeStudioVideoFailed', ['%error%' => $runtimeException->getMessage()])], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return new Response($mp4, Response::HTTP_OK, [
            'Content-Type' => 'video/mp4',
            'Content-Disposition' => 'attachment; filename="'.$this->slugFilename($post->page, $carousel->network).'.mp4"',
        ]);
    }

    /**
     * Decode the browser-posted slide URLs, dropping any that fail to decode. Shared
     * by the .zip and .mp4 exports.
     *
     * @param array<mixed> $slides
     *
     * @return list<string>
     */
    private function decodeSlidePngs(array $slides): array
    {
        $pngs = [];
        foreach ($slides as $dataUrl) {
            if (\is_string($dataUrl)) {
                $pngs[] = $this->decodePng($dataUrl);
            }
        }

        return array_values(array_filter($pngs, static fn (?string $png): bool => null !== $png));
    }

    /**
     * The picture of a browser-posted `data:image/png;base64,…` URL, or null when it is
     * not one. Some browsers add their own blocks to a canvas PNG, so it is stripped.
     */
    private function decodePng(string $dataUrl): ?string
    {
        return $this->stripper->strip((string) base64_decode((string) preg_replace('#^data:image/\w+;base64,#', '', $dataUrl), true));
    }

    /**
     * Stores the browser-rasterised cover slide as a public PNG and returns the
     * Pinterest "create pin" URL pre-filled with it (plus the page URL and caption).
     * The studio opens that URL so the user finishes the pin in Pinterest itself —
     * only Pinterest image Pins get this, since the widget takes one image.
     */
    #[Route('/admin/repurpose/studio/{id}/pin-image', name: 'repurpose_studio_pin_image', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function pinImage(int $id, Request $request): JsonResponse
    {
        $post = $this->loadPost($id);
        if ('pinterest' !== $post->network) {
            return new JsonResponse(['error' => 'Direct pinning is only available for Pinterest carousels.'], Response::HTTP_BAD_REQUEST);
        }

        $data = json_decode($request->getContent(), true);
        if (! \is_array($data)) {
            return new JsonResponse(['error' => 'Expected {png: dataURL, spec?: carousel}.'], Response::HTTP_BAD_REQUEST);
        }

        $dataUrl = $data['png'] ?? null;
        if (! \is_string($dataUrl)) {
            return new JsonResponse(['error' => 'Expected {png: dataURL, spec?: carousel}.'], Response::HTTP_BAD_REQUEST);
        }

        $spec = array_key_exists('spec', $data) ? $this->stringKeyedArray($data['spec']) : $post->spec;
        if (null === $spec) {
            return new JsonResponse(['error' => 'The current carousel spec is invalid.'], Response::HTTP_BAD_REQUEST);
        }

        $spec['page'] = $post->page;
        $spec['network'] = $post->network;
        $carousel = $this->factory->fromArray($spec);
        $violations = $this->violations($carousel);
        if ([] !== $violations) {
            return new JsonResponse(['violations' => $violations], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $png = $this->decodePng($dataUrl);
        if (null === $png) {
            return new JsonResponse(['error' => 'The pin image could not be decoded.'], Response::HTTP_BAD_REQUEST);
        }

        $mediaUrl = $request->getSchemeAndHttpHost().$this->pinImageStore->save($id, $png);
        $pinUrl = $this->pinterestShare->pinUrl($mediaUrl, $this->pageUrl($post), $carousel->caption, array_values($carousel->hashtags));

        return new JsonResponse(['url' => $mediaUrl, 'pinUrl' => $pinUrl]);
    }

    /**
     * The public URL of the carousel's source page (`https://{host}/{slug}`), or
     * null for a page-less standalone carousel — used as the pin's link-back.
     */
    private function pageUrl(SocialPost $post): ?string
    {
        $page = $post->page;
        if ('' === $page || str_starts_with($page, 'standalone/')) {
            return null;
        }

        return 'https://'.$post->host.'/'.ltrim($page, '/');
    }

    private function loadPost(int $id): SocialPost
    {
        return $this->repository->find($id) ?? throw new NotFoundHttpException('Social post not found.');
    }

    /**
     * A fresh slug for a page-less carousel. The `standalone/` prefix keeps these
     * out of any real page's namespace while giving sync a stable folder.
     */
    private function mintStandaloneSlug(): string
    {
        return 'standalone/'.bin2hex(random_bytes(4));
    }

    /**
     * The host's page slugs, for the studio's page-link datalist (capped — it is a
     * suggestion list, any slug can still be typed).
     *
     * @return list<string>
     */
    private function pageSlugsForHost(string $host): array
    {
        /** @var list<string> $slugs */
        $slugs = $this->entityManager
            ->createQuery('SELECT p.slug FROM '.Page::class.' p WHERE p.host = :host ORDER BY p.slug ASC')
            ->setParameter('host', $host)
            ->setMaxResults(500)
            ->getSingleColumnResult();

        return $slugs;
    }

    /**
     * Clone the current carousel's content into a sibling post for another network,
     * retargeting its format to that network's primary one.
     */
    private function createSiblingForNetwork(SocialPost $post, string $network): SocialPost
    {
        $spec = $post->spec;
        $spec['network'] = $network;

        $formats = NetworkRegistry::formatsFor($network);
        if ([] !== $formats) {
            $spec['format'] = $formats[0];
        }

        if ('x' === $network && \is_array($spec['slides'] ?? null)) {
            $spec['slides'] = \array_slice(array_values($spec['slides']), 0, NetworkRegistry::NETWORKS['x']['limits']['maxSlides']);
        }

        if ('pinterest' === $network) {
            $slides = \is_array($spec['slides'] ?? null) ? array_values($spec['slides']) : [];
            $firstSlide = $this->stringKeyedArray($slides[0] ?? null) ?? [];
            $firstSlide['swipe'] = false;
            $spec['slides'] = [$firstSlide];
            if (! \is_string($spec['caption'] ?? null) || '' === trim($spec['caption'])) {
                $spec['caption'] = $this->captionFromFirstSlide($firstSlide, $post->page);
            }
        }

        $sibling = new SocialPost();
        $sibling->host = $post->host;
        $sibling->spec = $spec;

        $this->entityManager->persist($sibling);
        $this->entityManager->flush();

        return $sibling;
    }

    /**
     * @param array<string, mixed> $slide
     */
    private function captionFromFirstSlide(array $slide, string $page): string
    {
        $parts = [];
        foreach (['title', 'paragraph'] as $field) {
            if (\is_string($slide[$field] ?? null) && '' !== trim($slide[$field])) {
                $parts[] = trim($slide[$field]);
            }
        }

        $caption = implode("\n\n", $parts);

        return '' !== $caption ? mb_substr($caption, 0, 500) : str_replace(['/', '-'], ' ', $page);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function stringKeyedArray(mixed $value): ?array
    {
        if (! \is_array($value)) {
            return null;
        }

        $array = [];
        foreach ($value as $key => $item) {
            if (! \is_string($key)) {
                return null;
            }

            $array[$key] = $item;
        }

        return $array;
    }

    /**
     * Where "← Back" returns: the page the user came from (the social-post list, a
     * page screen…), falling back to the admin home. A studio-to-studio referer is
     * ignored so Back never loops on itself.
     */
    private function backUrl(Request $request): string
    {
        $referer = $request->headers->get('referer');

        return \is_string($referer) && '' !== $referer && ! str_contains($referer, '/repurpose/studio/')
            ? $referer
            : '/admin';
    }

    /**
     * The controlled vocabularies the visual editor's dropdowns and sliders need:
     * the formats allowed for this network, plus every enum the validator enforces.
     * Sourced from the same registries and model constants, so the editor can only
     * offer choices the validator accepts. `creators` maps this host's configured
     * creator keys to display names for the byline picker.
     *
     * @return array<string, list<string>|array<string, string>>
     */
    private function vocabulary(string $network, string $host): array
    {
        $formats = NetworkRegistry::formatsFor($network);

        return [
            'networks' => NetworkRegistry::keys(),
            'networkLabels' => array_map(static fn (array $config): string => $config['label'], NetworkRegistry::NETWORKS),
            'formatLabels' => array_map(static fn (array $format): string => \sprintf('%s · %d × %d px', $format['ratio'], $format['width'], $format['height']), $this->formats->all()),
            'formats' => [] === $formats ? FormatRegistry::ids() : $formats,
            'fontPairings' => FontPairingRegistry::keys(),
            'layouts' => Slide::LAYOUTS,
            'aligns' => Slide::ALIGNS,
            'imageLayouts' => Slide::IMAGE_LAYOUTS,
            'textFonts' => FreeText::FONTS,
            'statuses' => Carousel::STATUSES,
            'counterStyles' => Counter::STYLES,
            'counterAligns' => Counter::ALIGNS,
            'creators' => $this->creatorResolver->available($host),
            'creatorOrientations' => Carousel::CREATOR_ORIENTATIONS,
            'creatorOnSlides' => Carousel::CREATOR_ON_SLIDES,
        ];
    }

    /**
     * The background-effect catalogue the studio's picker modal shows: each effect
     * with its category and a self-contained thumbnail SVG rendered by the same
     * painter the deck uses, so the preview always matches the real output.
     *
     * @return list<array{key: string, label: string, category: string, preview: string}>
     */
    private function backgroundEffects(): array
    {
        $effects = [];
        foreach (BackgroundEffectRegistry::EFFECTS as $key => $effect) {
            $effects[] = [
                'key' => $key,
                'label' => $this->translator->trans('repurposeEffect'.ucfirst($key)),
                'category' => $effect['category'],
                'preview' => $this->renderer->effectPreview($key),
            ];
        }

        return $effects;
    }

    /**
     * Decode the request body into a spec, or null when the body is not a JSON
     * object. The network is fixed here — switching network is a separate navigation
     * that spawns a sibling post, never an in-place re-key — so it is always forced
     * from the stored post. The `page` is editable (the studio can re-link a carousel
     * to another page or detach it to a standalone slug), so it comes from the edited
     * spec; an empty page falls back to the stored one to keep the row keyable.
     *
     * @return array<string, mixed>|null
     */
    private function decodePinnedSpec(SocialPost $post, Request $request): ?array
    {
        $spec = json_decode($request->getContent(), true);
        if (! \is_array($spec)) {
            return null;
        }

        /** @var array<string, mixed> $spec */
        $spec['network'] = $post->network;
        if (! isset($spec['page']) || ! \is_string($spec['page']) || '' === $spec['page']) {
            $spec['page'] = $post->page;
        }

        return $spec;
    }

    /**
     * @return list<array{path: string, message: string}>
     */
    private function violations(Carousel $carousel, ?string $property = null): array
    {
        if (null === $property) {
            $this->fontInstaller->installPairing($carousel->fontPairing);
        }

        $errors = [];
        $violations = null === $property ? $this->validator->validate($carousel) : $this->validator->validateProperty($carousel, $property);
        foreach ($violations as $violation) {
            $errors[] = ['path' => $violation->getPropertyPath(), 'message' => (string) $violation->getMessage()];
        }

        return $errors;
    }

    private function slugFilename(string $page, string $network): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/i', '-', $page.'-'.$network), '-') ?: 'carousel';
    }
}
