<?php

declare(strict_types=1);

namespace Pushword\Repurpose\Controller;

use Pushword\Repurpose\Entity\SocialPost;
use Pushword\Repurpose\Repository\SocialPostRepository;
use Pushword\Repurpose\Repository\SocialPostRevisionRepository;
use Pushword\Repurpose\Service\CarouselFactory;
use Pushword\Repurpose\Service\CreatorResolverInterface;
use Pushword\Repurpose\Service\SlideRenderer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_EDITOR')]
final class SocialPostPreviewController extends AbstractController
{
    public function __construct(
        private readonly SocialPostRepository $repository,
        private readonly SocialPostRevisionRepository $revisions,
        private readonly CarouselFactory $factory,
        private readonly SlideRenderer $renderer,
        private readonly CreatorResolverInterface $creatorResolver,
    ) {
    }

    #[Route('/admin/repurpose/{id}/cover.svg', name: 'repurpose_cover', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function cover(int $id): Response
    {
        $post = $this->find($id);

        return $this->slideOf($post, $post->spec, 0);
    }

    /** A slide as a saved version draws it, for the history to set two of them side by side. */
    #[Route('/admin/repurpose/{id}/{version}/slide-{slide}.svg', name: 'repurpose_version_slide', requirements: ['id' => '\d+', 'version' => 'current|\d+', 'slide' => '\d+'], methods: ['GET'])]
    public function versionSlide(int $id, string $version, int $slide): Response
    {
        $post = $this->find($id);
        $spec = 'current' === $version ? $post->spec : $this->revisions->findFor($post, (int) $version)?->spec;

        return $this->slideOf($post, $spec ?? throw $this->createNotFoundException('Carousel revision not found.'), $slide);
    }

    private function find(int $id): SocialPost
    {
        return $this->repository->find($id) ?? throw $this->createNotFoundException('Carousel not found.');
    }

    /** @param array<string, mixed> $spec */
    private function slideOf(SocialPost $post, array $spec, int $index): Response
    {
        $carousel = $this->factory->fromArray($spec);
        $svg = $this->renderer->renderSlide($carousel, $index, $this->creatorResolver->resolve($carousel, $post->host));
        if ('' === $svg) {
            throw $this->createNotFoundException('Carousel has no such slide.');
        }

        return new Response($svg, Response::HTTP_OK, [
            'Content-Type' => 'image/svg+xml',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
