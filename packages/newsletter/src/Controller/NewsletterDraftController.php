<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Controller;

use Pushword\Core\Collaboration\LivePresence;
use Pushword\Core\Entity\User;
use Pushword\Newsletter\Entity\Campaign;
use Pushword\Newsletter\Entity\EmailBlock;
use Pushword\Newsletter\Service\NewsletterLiveEditing;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_EDITOR')]
final class NewsletterDraftController extends AbstractController
{
    public function __construct(
        private readonly NewsletterLiveEditing $editing,
        private readonly LivePresence $presence,
    ) {
    }

    #[Route('/admin/newsletter/campaign/{id}/draft', name: 'pushword_newsletter_campaign_draft', requirements: ['id' => '\d+'], methods: ['GET', 'POST', 'DELETE'])]
    public function campaign(Campaign $campaign, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->sync($campaign, $request, $user, 'newsletter-campaign-draft-'.$campaign->id);
    }

    #[Route('/admin/newsletter/block/{id}/draft', name: 'pushword_newsletter_block_draft', requirements: ['id' => '\d+'], methods: ['GET', 'POST', 'DELETE'])]
    public function block(EmailBlock $block, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->sync($block, $request, $user, 'newsletter-block-draft-'.$block->id);
    }

    private function sync(Campaign|EmailBlock $content, Request $request, User $user, string $csrfId): JsonResponse
    {
        $document = NewsletterLiveEditing::document($content);
        if ($request->isMethod(Request::METHOD_GET)) {
            return new JsonResponse([
                'revision' => (string) $content->version,
                ...$this->presence->snapshot($document, $user),
            ], headers: ['Cache-Control' => 'no-store']);
        }

        if (! $this->isCsrfTokenValid($csrfId, $request->headers->get('X-Collaboration-Token'))) {
            return new JsonResponse(['error' => 'invalid_token'], Response::HTTP_FORBIDDEN);
        }

        $request->getSession()->save();

        return $this->presence->sync($request, $document, fn (): JsonResponse => $this->editing->sync($request, $content), $user);
    }
}
