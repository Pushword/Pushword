<?php

declare(strict_types=1);

namespace Pushword\Repurpose\Controller;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Pushword\Repurpose\Entity\SocialPost;
use Pushword\Repurpose\Entity\SocialPostRevision;
use Pushword\Repurpose\Model\SpecDiff;
use Pushword\Repurpose\Repository\SocialPostRevisionRepository;
use Pushword\Repurpose\Service\FormatRegistry;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_EDITOR')]
#[Route('/admin/repurpose/studio/{id}/history', name: 'repurpose_history_', requirements: ['id' => '\d+'])]
final class RepurposeHistoryController extends AbstractController
{
    public function __construct(
        private readonly SocialPostRevisionRepository $revisions,
        private readonly EntityManagerInterface $entityManager,
        private readonly FormatRegistry $formats,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(#[MapEntity(id: 'id')] SocialPost $post, Request $request): Response
    {
        $versions = $this->revisions->datesFor($post);
        $version = $request->query->has('version') ? $request->query->getInt('version') : array_key_first($versions);
        $selected = null === $version ? null : $this->findRevision($post, $version);
        $compared = '' === $request->query->getString('compare') ? null : $this->findRevision($post, $request->query->getInt('compare'));

        return $this->render('@PushwordRepurpose/history.html.twig', [
            'post' => $post,
            'versions' => $versions,
            'restorations' => $this->revisions->restorationsFor($post),
            'selected' => $selected,
            'compared' => $compared,
            'sizes' => [
                'selected' => $this->sizeOf($selected->spec ?? []),
                'compared' => $this->sizeOf($compared->spec ?? $post->spec),
            ],
            'diff' => $selected instanceof SocialPostRevision ? new SpecDiff($selected->spec, $compared->spec ?? $post->spec) : null,
        ], new Response(headers: ['Cache-Control' => 'no-store']));
    }

    #[Route('/{version}/restore', name: 'restore', requirements: ['version' => '\d+'], methods: ['POST'])]
    public function restore(#[MapEntity(id: 'id')] SocialPost $post, int $version, Request $request): RedirectResponse
    {
        if (! $this->isCsrfTokenValid('repurpose_restore_'.$post->id.'_'.$version, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $selected = $this->findRevision($post, $version);
        if ($post->revision() !== $request->request->getString('revision')) {
            return $this->restoreFailed($selected, 'repurposeHistoryConflict');
        }

        if ($selected->spec === $post->spec) {
            return $this->restoreFailed($selected, 'repurposeHistoryNoChanges');
        }

        $replaced = $post->version;
        $post->restore($selected);

        try {
            $this->entityManager->flush();
        } catch (OptimisticLockException) {
            return $this->restoreFailed($selected, 'repurposeHistoryConflict');
        } catch (UniqueConstraintViolationException) {
            return $this->restoreFailed($selected, 'repurposeHistoryPageConflict');
        }

        $this->addFlash('repurpose_history_restored', ['message' => 'repurposeHistoryRestored', 'replaced' => $replaced]);

        return $this->redirectToRoute('repurpose_studio', ['id' => $post->id], Response::HTTP_SEE_OTHER);
    }

    /**
     * @param array<array-key, mixed> $spec
     *
     * @return array{width: int, height: int}
     */
    private function sizeOf(array $spec): array
    {
        $format = $spec['format'] ?? null;
        $format = \is_string($format) ? $format : '';

        return ['width' => $this->formats->width($format), 'height' => $this->formats->height($format)];
    }

    private function restoreFailed(SocialPostRevision $revision, string $message): RedirectResponse
    {
        $this->addFlash('repurpose_history_error', $message);

        return $this->redirectToRoute('repurpose_history_index', ['id' => $revision->post->id, 'version' => $revision->version], Response::HTTP_SEE_OTHER);
    }

    private function findRevision(SocialPost $post, int $version): SocialPostRevision
    {
        return $this->revisions->findFor($post, $version) ?? throw $this->createNotFoundException('Carousel revision not found.');
    }
}
