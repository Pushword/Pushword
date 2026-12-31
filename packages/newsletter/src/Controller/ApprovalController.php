<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Controller;

use Doctrine\ORM\OptimisticLockException;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Newsletter\Entity\Audience;
use Pushword\Newsletter\Entity\Campaign;
use Pushword\Newsletter\Repository\CampaignRepository;
use Pushword\Newsletter\Segment\SegmentResolver;
use Pushword\Newsletter\Service\ApprovalToken;
use Pushword\Newsletter\Service\CampaignSender;
use Pushword\Newsletter\Validation\CampaignValidationFailed;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * Where the link of a preview leads: one page to send a newsletter written by
 * mail, or to drop it.
 *
 * Opening it does nothing, whoever opens it. Mail scanners follow links, some of
 * them in a real browser, and here a mistaken click reaches a whole list.
 */
final class ApprovalController extends AbstractController
{
    public function __construct(
        private readonly ApprovalToken $approvalToken,
        private readonly CampaignRepository $campaignRepository,
        private readonly CampaignSender $campaignSender,
        private readonly SegmentResolver $segmentResolver,
        private readonly SiteRegistry $siteRegistry,
        private readonly LocaleSwitcher $localeSwitcher,
    ) {
    }

    #[Route(
        path: '/newsletter/approve/{token}',
        name: 'pushword_newsletter_approve',
        requirements: ['token' => ApprovalToken::PATTERN],
        methods: ['GET', 'POST'],
    )]
    public function approve(string $token, Request $request): Response
    {
        $claim = $this->approvalToken->read($token);
        $campaign = null !== $claim ? $this->campaignRepository->find($claim['campaign']) : null;

        if (! $campaign instanceof Campaign) {
            return $this->page($request, 'expired', null, Response::HTTP_NOT_FOUND);
        }

        if (! $campaign->isDraft()) {
            return $this->page($request, 'already', $campaign);
        }

        if ($campaign->version !== $claim['version']) {
            return $this->page($request, 'changed', $campaign, Response::HTTP_CONFLICT);
        }

        if (! $request->isMethod('POST')) {
            return $this->page($request, 'review', $campaign);
        }

        if ($request->request->has('delete')) {
            return $this->campaignRepository->deleteAtVersion($campaign)
                ? $this->page($request, 'deleted', $campaign)
                : $this->page($request, 'changed', $campaign, Response::HTTP_CONFLICT);
        }

        try {
            $this->campaignSender->send($campaign);
        } catch (CampaignValidationFailed) {
            return $this->page($request, 'blocked', $campaign, Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (OptimisticLockException) {
            // A second click, on its way while the first was being answered.
            return $this->page($request, 'already', $campaign);
        }

        return $this->page($request, 'sent', $campaign);
    }

    /** @param 'already'|'blocked'|'changed'|'deleted'|'expired'|'review'|'sent' $state */
    private function page(Request $request, string $state, ?Campaign $campaign, int $status = Response::HTTP_OK): Response
    {
        $audience = $campaign?->audience;
        $site = $this->siteRegistry->get($audience?->mainHost);
        $request->setLocale($site->locale);
        $this->localeSwitcher->setLocale($site->locale);

        return $this->render($site->getView('/newsletter/approval.html.twig', '@PushwordNewsletter'), [
            'state' => $state,
            'campaign' => $campaign,
            'audience' => $audience,
            // The layout reads the language off a contact, and nobody is one here.
            'contact' => null,
            'recipients' => 'review' === $state && $audience instanceof Audience
                ? $this->segmentResolver->countMailable($audience, $campaign->segment)
                : $campaign->recipientCount ?? 0,
        ], new Response(status: $status, headers: [
            'Cache-Control' => 'no-store',
            // The address of this page is what allows sending.
            'Referrer-Policy' => 'no-referrer',
        ]));
    }
}
