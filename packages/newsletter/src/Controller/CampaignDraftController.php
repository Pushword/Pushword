<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Controller;

use Pushword\Core\Collaboration\LivePresence;
use Pushword\Core\Entity\User;
use Pushword\Newsletter\Entity\Campaign;
use Pushword\Newsletter\Service\CampaignLiveEditing;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_EDITOR')]
final class CampaignDraftController extends AbstractController
{
    #[Route('/admin/newsletter/campaign/{id}/draft', name: 'pushword_newsletter_campaign_draft', requirements: ['id' => '\d+'], methods: ['GET', 'POST', 'DELETE'])]
    public function sync(Campaign $campaign, Request $request, CampaignLiveEditing $editing, LivePresence $presence, #[CurrentUser] User $user): JsonResponse
    {
        $document = CampaignLiveEditing::document($campaign);
        if ($request->isMethod(Request::METHOD_GET)) {
            return new JsonResponse($presence->snapshot($document, $user), headers: ['Cache-Control' => 'no-store']);
        }

        if (! $this->isCsrfTokenValid('newsletter-campaign-draft-'.$campaign->id, $request->headers->get('X-Collaboration-Token'))) {
            return new JsonResponse(['error' => 'invalid_token'], Response::HTTP_FORBIDDEN);
        }

        $request->getSession()->save();

        return $presence->sync($request, $document, static fn (): JsonResponse => $editing->sync($request, $campaign), $user);
    }
}
