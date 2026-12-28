<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Controller\Api;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\Persistence\ManagerRegistry;
use Exception;
use InvalidArgumentException;
use LogicException;
use Pushword\Api\Controller\AbstractApiController;
use Pushword\Core\Collaboration\LivePresence;
use Pushword\Core\Service\EditorialTimezone;
use Pushword\Newsletter\Entity\Audience;
use Pushword\Newsletter\Entity\Campaign;
use Pushword\Newsletter\Enum\CampaignStatus;
use Pushword\Newsletter\Enum\EditorialStage;
use Pushword\Newsletter\Event\CampaignIssue;
use Pushword\Newsletter\Repository\AudienceRepository;
use Pushword\Newsletter\Repository\CampaignRepository;
use Pushword\Newsletter\Repository\ClickEventRepository;
use Pushword\Newsletter\Segment\SegmentCriteria;
use Pushword\Newsletter\Segment\SegmentException;
use Pushword\Newsletter\Segment\SegmentResolver;
use Pushword\Newsletter\Service\CampaignSender;
use Pushword\Newsletter\Service\EmailTemplateRegistry;
use Pushword\Newsletter\Service\NewsletterLiveEditing;
use Pushword\Newsletter\Service\NewsletterMailer;
use Pushword\Newsletter\Service\SenderProfileRegistry;
use Pushword\Newsletter\Sms\SmsCampaignSender;
use Pushword\Newsletter\Sms\SmsSettings;
use Pushword\Newsletter\Utm\UtmTag;
use Pushword\Newsletter\Validation\CampaignPreflight;
use Pushword\Newsletter\Validation\CampaignValidationFailed;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Throwable;

/**
 * Author, review and manage campaign delivery over HTTP.
 */
#[IsGranted('ROLE_EDITOR')]
final class CampaignApiController extends AbstractApiController
{
    public function __construct(
        private readonly CampaignRepository $campaignRepository,
        private readonly AudienceRepository $audienceRepository,
        private readonly ClickEventRepository $clickEventRepository,
        private readonly SegmentResolver $segmentResolver,
        private readonly CampaignSender $campaignSender,
        private readonly NewsletterMailer $mailer,
        private readonly EntityManagerInterface $entityManager,
        private readonly ValidatorInterface $validator,
        private readonly EditorialTimezone $timezone,
        private readonly CampaignPreflight $preflight,
        private readonly SenderProfileRegistry $senderProfiles,
        private readonly SmsCampaignSender $smsSender,
        private readonly SmsSettings $smsSettings,
        private readonly ManagerRegistry $doctrine,
        private readonly EmailTemplateRegistry $emailTemplates,
    ) {
    }

    #[Route('/api/newsletter/campaign', name: 'pushword_api_newsletter_campaign_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $pagination = $this->paginationParams($request);
        $queryBuilder = $this->campaignRepository->createQueryBuilder('c');

        if (null !== $request->query->get('audience')) {
            $audience = $this->audienceRepository->findOneBySlug($request->query->getString('audience'));
            if (! $audience instanceof Audience) {
                return $this->notFound('Audience not found');
            }

            $queryBuilder->andWhere('c.audience = :audience')->setParameter('audience', $audience);
        }

        if (null !== $request->query->get('status')) {
            $queryBuilder->andWhere('c.status = :status')->setParameter('status', $request->query->getString('status'));
        }

        $total = (int) (clone $queryBuilder)->select('COUNT(c.id)')->getQuery()->getSingleScalarResult();
        $queryBuilder->orderBy('c.id', 'DESC')
            ->setFirstResult($pagination['offset'])
            ->setMaxResults($pagination['perPage']);

        /** @var list<Campaign> $campaigns */
        $campaigns = $queryBuilder->getQuery()->getResult();

        return $this->respond($this->paginated(array_map($this->toArray(...), $campaigns), $total, $pagination['page'], $pagination['perPage']));
    }

    #[Route('/api/newsletter/campaign', name: 'pushword_api_newsletter_campaign_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $data = $this->decodeJson($request);

        $campaign = new Campaign();

        $error = $this->apply($campaign, $data);
        if ($error instanceof JsonResponse) {
            return $error;
        }

        $violations = $this->validator->validate($campaign);
        if (\count($violations) > 0) {
            return $this->validationErrors($violations);
        }

        $this->entityManager->persist($campaign);
        $this->entityManager->flush();

        return $this->campaignResponse($campaign, Response::HTTP_CREATED);
    }

    #[Route('/api/newsletter/campaign/{id}', name: 'pushword_api_newsletter_campaign_item', requirements: ['id' => '\d+'], methods: ['GET', 'PATCH', 'DELETE'])]
    public function item(int $id, Request $request): JsonResponse
    {
        $campaign = $this->campaignRepository->find($id);
        if (! $campaign instanceof Campaign) {
            return $this->notFound('Campaign not found');
        }

        if ($request->isMethodSafe()) {
            return $this->campaignResponse($campaign, withEstimate: true);
        }

        $conflict = $this->checkIfMatch($request, $this->revision($campaign), fn (): array => $this->toArray($campaign));
        if ($conflict instanceof JsonResponse) {
            return $conflict;
        }

        return $request->isMethod(Request::METHOD_DELETE)
            ? $this->doDelete($campaign, $request)
            : $this->doUpdate($campaign, $request);
    }

    #[Route('/api/newsletter/campaign/{id}/draft', name: 'pushword_api_newsletter_campaign_draft', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function syncDraft(Campaign $campaign, Request $request, NewsletterLiveEditing $editing, LivePresence $presence): JsonResponse
    {
        return $presence->syncApi(NewsletterLiveEditing::document($campaign), $this->getApiUser(), static fn (): JsonResponse => $editing->sync($request, $campaign));
    }

    #[Route('/api/newsletter/campaign/{id}/duplicate', name: 'pushword_api_newsletter_campaign_duplicate', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function duplicate(int $id): JsonResponse
    {
        $original = $this->campaignRepository->find($id);
        if (! $original instanceof Campaign) {
            return $this->notFound('Campaign not found');
        }

        $copy = $original->duplicate();
        $this->entityManager->persist($copy);
        $this->entityManager->flush();

        return $this->campaignResponse($copy, Response::HTTP_CREATED);
    }

    #[Route('/api/newsletter/campaign/{id}/check', name: 'pushword_api_newsletter_campaign_check', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function check(int $id): JsonResponse
    {
        $campaign = $this->campaignRepository->find($id);
        if (! $campaign instanceof Campaign) {
            return $this->notFound('Campaign not found');
        }

        return $this->respond(['issues' => array_map(static fn (CampaignIssue $issue): array => $issue->toArray(), $this->preflight->check($campaign))]);
    }

    #[Route('/api/newsletter/campaign/{id}/schedule', name: 'pushword_api_newsletter_campaign_schedule', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function schedule(int $id, Request $request): JsonResponse
    {
        $campaign = $this->campaignRepository->find($id);
        if (! $campaign instanceof Campaign) {
            return $this->notFound('Campaign not found');
        }

        if (! $campaign->isDraft()) {
            return $this->badRequest('Only a draft can be scheduled');
        }

        $data = $this->decodeJson($request);
        $when = $this->parseDate(\is_string($data['scheduledAt'] ?? null) ? $data['scheduledAt'] : null);

        if (! $when instanceof DateTimeImmutable) {
            return $this->badRequest('Missing or invalid scheduledAt');
        }

        try {
            $this->campaignSender->schedule($campaign, $when);
        } catch (CampaignValidationFailed $failure) {
            return $this->respond(['issues' => array_map(static fn (CampaignIssue $issue): array => $issue->toArray(), $failure->issues)], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (LogicException $logicException) {
            return $this->badRequest($logicException->getMessage());
        }

        return $this->campaignResponse($campaign);
    }

    #[Route('/api/newsletter/campaign/{id}/send', name: 'pushword_api_newsletter_campaign_send', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function send(int $id): JsonResponse
    {
        $campaign = $this->campaignRepository->find($id);
        if (! $campaign instanceof Campaign) {
            return $this->notFound('Campaign not found');
        }

        if (! $campaign->isDraft() && ! $campaign->isScheduled()) {
            return $this->badRequest('Campaign is '.$campaign->getStatusLabel());
        }

        try {
            $this->campaignSender->send($campaign);
        } catch (CampaignValidationFailed $failure) {
            return $this->respond(['issues' => array_map(static fn (CampaignIssue $issue): array => $issue->toArray(), $failure->issues)], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (LogicException $logicException) {
            return $this->badRequest($logicException->getMessage());
        }

        return $this->campaignResponse($campaign);
    }

    #[Route('/api/newsletter/campaign/{id}/delivery/{operation}', name: 'pushword_api_newsletter_campaign_delivery', requirements: ['id' => '\d+', 'operation' => 'pause|resume'], methods: ['POST'])]
    public function delivery(int $id, string $operation, Request $request): JsonResponse
    {
        $campaign = $this->campaignRepository->find($id);
        if (! $campaign instanceof Campaign) {
            return $this->notFound('Campaign not found');
        }

        $conflict = $this->checkIfMatch($request, $this->revision($campaign), fn (): array => $this->toArray($campaign));
        if ($conflict instanceof JsonResponse) {
            return $conflict;
        }

        try {
            $this->campaignSender->setPaused($campaign, 'pause' === $operation, $campaign->version);
        } catch (CampaignValidationFailed) {
            return $this->campaignResponse($campaign, Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (OptimisticLockException) {
            return $this->writeConflict($request, $this->doctrine->resetManager()->find(Campaign::class, $id));
        } catch (LogicException $error) {
            return $this->respond(['error' => $error->getMessage()], Response::HTTP_CONFLICT);
        }

        return $this->campaignResponse($campaign);
    }

    #[Route('/api/newsletter/campaign/{id}/sms/{operation}', name: 'pushword_api_newsletter_campaign_sms', requirements: ['id' => '\\d+', 'operation' => 'test|refresh|cancel'], methods: ['POST'])]
    public function sms(int $id, string $operation, Request $request): JsonResponse
    {
        $campaign = $this->campaignRepository->find($id);
        if (! $campaign instanceof Campaign || ! $this->smsSettings->isConfigured()) {
            return $this->notFound('Campaign or SMS connector not found');
        }

        try {
            if ('test' === $operation) {
                $data = $this->decodeJson($request);
                $send = $this->smsSender->queueTest($campaign, \is_string($data['phone'] ?? null) ? $data['phone'] : '', \is_string($data['reference'] ?? null) ? $data['reference'] : '');

                return $this->respond(['reference' => $send->reference, 'state' => $send->state->value]);
            }

            if ('refresh' === $operation) {
                $this->smsSender->refresh($campaign);
            } else {
                $this->smsSender->cancel($campaign);
            }
        } catch (InvalidArgumentException $error) {
            return $this->badRequest($error->getMessage());
        } catch (Throwable) {
            return $this->respond(['error' => 'SMS operation failed'], Response::HTTP_BAD_GATEWAY);
        }

        return $this->respond($this->toArray($campaign));
    }

    #[Route('/api/newsletter/campaign/{id}/test', name: 'pushword_api_newsletter_campaign_test', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function test(int $id, Request $request): JsonResponse
    {
        $campaign = $this->campaignRepository->find($id);
        if (! $campaign instanceof Campaign) {
            return $this->notFound('Campaign not found');
        }

        $audience = $campaign->audience;
        if (! $audience instanceof Audience) {
            return $this->badRequest('Campaign has no audience');
        }

        $data = $this->decodeJson($request);
        $addresses = \is_array($data['emails'] ?? null) ? $data['emails'] : [];

        // Which language to proofread; the campaign's own text when unsaid.
        $locale = \is_string($data['locale'] ?? null) ? trim($data['locale']) : '';
        $content = $campaign->contentFor($locale);

        $sent = [];
        $failed = [];

        foreach ($addresses as $address) {
            if (! \is_string($address) || false === filter_var($address, \FILTER_VALIDATE_EMAIL)) {
                $failed[] = \is_string($address) ? $address : '';

                continue;
            }

            try {
                $this->mailer->sendTest($audience, $content['subject'], $content['bodyMarkdown'], $content['preheader'], $address, UtmTag::forCampaign($campaign), $locale, $campaign->isTransactional(), $campaign->emailLayout, $this->senderProfiles->resolve($campaign), $campaign->replyTo);
                $sent[] = $address;
            } catch (Throwable $throwable) {
                $failed[] = $address.' ('.$throwable->getMessage().')';
            }
        }

        return $this->respond(['sent' => $sent, 'failed' => $failed]);
    }

    private function doUpdate(Campaign $campaign, Request $request): JsonResponse
    {
        if (! $campaign->canEditEmail()) {
            return $this->badRequest('Only a draft or paused campaign can be edited');
        }

        $data = $this->decodeJson($request);
        if ($campaign->isPaused()) {
            $locked = array_diff(array_keys($data), ['subject', 'preheader', 'bodyMarkdown', 'emailLayout', 'translations', 'workingTitle', 'internalNotes']);
            if ([] !== $locked) {
                return $this->badRequest('Fields locked while delivery is paused: '.implode(', ', $locked));
            }
        }

        $error = $this->apply($campaign, $data);
        if ($error instanceof JsonResponse) {
            return $error;
        }

        $violations = $this->validator->validate($campaign);
        if (\count($violations) > 0) {
            return $this->validationErrors($violations);
        }

        try {
            $this->entityManager->flush();
        } catch (OptimisticLockException) {
            return $this->writeConflict($request, $this->doctrine->resetManager()->find(Campaign::class, $campaign->id));
        }

        return $this->campaignResponse($campaign);
    }

    private function doDelete(Campaign $campaign, Request $request): JsonResponse
    {
        if (! $this->campaignRepository->deleteAtVersion($campaign)) {
            return $this->writeConflict($request, $this->campaignRepository->find($campaign->id));
        }

        return $this->noContent();
    }

    private function writeConflict(Request $request, ?Campaign $current): JsonResponse
    {
        if (! $current instanceof Campaign) {
            return $this->notFound('Campaign not found');
        }

        return $this->respond([
            'error' => 'revision_mismatch',
            'your_revision' => $request->headers->get('If-Match'),
            'current_revision' => $this->revision($current),
            'current' => $this->toArray($current),
        ], Response::HTTP_CONFLICT);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return JsonResponse|null the error response, or null when everything applied
     */
    private function apply(Campaign $campaign, array $data): ?JsonResponse
    {
        foreach (['workingTitle', 'internalNotes'] as $field) {
            if (isset($data[$field]) && \is_string($data[$field])) {
                $campaign->{$field} = $data[$field];
            }
        }

        if (\array_key_exists('audience', $data)) {
            $audience = \is_string($data['audience']) ? $this->audienceRepository->findOneBySlug($data['audience']) : null;
            if (null !== $data['audience'] && ! $audience instanceof Audience) {
                return $this->notFound('Audience not found');
            }

            $campaign->audience = $audience;
        }

        if (\array_key_exists('senderProfile', $data)) {
            $profile = $data['senderProfile'];
            if (null !== $profile && ! \in_array($profile, $this->senderProfiles->choices(), true)) {
                return $this->badRequest('Unknown sender profile');
            }

            $campaign->senderProfile = \is_string($profile) ? $profile : null;
        }

        if (\array_key_exists('replyTo', $data)) {
            if (null !== $data['replyTo'] && ! \is_string($data['replyTo'])) {
                return $this->badRequest('Invalid replyTo');
            }

            $campaign->replyTo = $data['replyTo'];
        }

        if (\array_key_exists('emailLayout', $data)) {
            $layout = $data['emailLayout'];
            if (null !== $layout && ! \is_string($layout)) {
                return $this->badRequest('Invalid emailLayout');
            }

            if (null !== $layout && '' !== $layout) {
                try {
                    $this->emailTemplates->assertLayout($layout);
                } catch (InvalidArgumentException $exception) {
                    return $this->badRequest($exception->getMessage());
                }
            }

            $campaign->emailLayout = $layout;
        }

        if (\array_key_exists('editorialStage', $data)) {
            $stage = \is_string($data['editorialStage']) ? EditorialStage::tryFrom($data['editorialStage']) : null;
            if (null === $stage) {
                return $this->badRequest('Invalid editorialStage');
            }

            $campaign->editorialStage = $stage;
        }

        if (\array_key_exists('scheduledAt', $data)) {
            $when = \is_string($data['scheduledAt']) ? $this->parseDate($data['scheduledAt']) : null;
            if (null !== $data['scheduledAt'] && ! $when instanceof DateTimeImmutable) {
                return $this->badRequest('Invalid scheduledAt');
            }

            $campaign->scheduledAt = $when;
        }

        if (\array_key_exists('subject', $data) && \is_string($data['subject'])) {
            $campaign->subject = $data['subject'];
        }

        if (\array_key_exists('slug', $data)) {
            $campaign->slug = \is_string($data['slug']) ? $data['slug'] : null;
        }

        if (\array_key_exists('preheader', $data)) {
            $campaign->preheader = \is_string($data['preheader']) ? $data['preheader'] : null;
        }

        if (\array_key_exists('smsContent', $data)) {
            if (! $this->smsSettings->isConfigured()) {
                return $this->badRequest('SMS connector is not configured.');
            }

            if (null !== $data['smsContent'] && ! \is_string($data['smsContent'])) {
                return $this->badRequest('Invalid smsContent');
            }

            $campaign->smsContent = $data['smsContent'];
        }

        if (\array_key_exists('bodyMarkdown', $data) && \is_string($data['bodyMarkdown'])) {
            $campaign->bodyMarkdown = $data['bodyMarkdown'];
        }

        if (\array_key_exists('translations', $data) && \is_array($data['translations'])) {
            $campaign->mergeTranslations($data['translations']);
        }

        if (\array_key_exists('rateSeconds', $data)) {
            $campaign->rateSeconds = \is_int($data['rateSeconds']) ? $data['rateSeconds'] : null;
        }

        if (\array_key_exists('transactional', $data) && \is_bool($data['transactional'])) {
            $campaign->transactional = $data['transactional'];
        }

        if (\array_key_exists('segment', $data)) {
            try {
                SegmentCriteria::validate($data['segment']);
            } catch (SegmentException $segmentException) {
                return $this->badRequest($segmentException->getMessage());
            }

            /** @var array<mixed> $segment */
            $segment = $data['segment'];
            $campaign->segment = $segment;
        }

        return null;
    }

    private function parseDate(?string $value): ?DateTimeImmutable
    {
        if (null === $value || '' === $value) {
            return null;
        }

        try {
            return DateTimeImmutable::createFromMutable($this->timezone->parse($value));
        } catch (Exception) {
            return null;
        }
    }

    private function campaignResponse(Campaign $campaign, int $status = Response::HTTP_OK, bool $withEstimate = false): JsonResponse
    {
        return $this->respond($this->toArray($campaign, $withEstimate), $status, ['ETag' => $this->revision($campaign)]);
    }

    private function revision(Campaign $campaign): string
    {
        return '"'.$campaign->id.'-'.$campaign->version.'"';
    }

    /** @return array<string, mixed> */
    private function toArray(Campaign $campaign, bool $withEstimate = false): array
    {
        $audience = $campaign->audience;

        $payload = [
            'id' => $campaign->id,
            'revision' => $this->revision($campaign),
            'audience' => $audience?->slug,
            'subject' => $campaign->subject,
            'emailLayout' => $campaign->emailLayout,
            'senderProfile' => $campaign->senderProfile,
            'replyTo' => $campaign->replyTo,
            'workingTitle' => $campaign->workingTitle,
            'internalNotes' => $campaign->internalNotes,
            'editorialStage' => $campaign->editorialStage->value,
            'slug' => $campaign->slug,
            'preheader' => $campaign->preheader,
            'bodyMarkdown' => $campaign->bodyMarkdown,
            'smsContent' => $campaign->smsContent,
            'smsStats' => $this->smsSender->counts($campaign),
            'translations' => $campaign->translations,
            'segment' => $campaign->segment,
            'status' => $campaign->getStatusLabel(),
            'sendIssues' => $campaign->sendIssues,
            'rateSeconds' => $campaign->getEffectiveRateSeconds(),
            'transactional' => $campaign->isTransactional(),
            'scheduledAt' => $campaign->scheduledAt?->format(DateTimeInterface::ATOM),
            'sentAt' => $campaign->sentAt?->format(DateTimeInterface::ATOM),
            'stats' => [
                'recipients' => $campaign->recipientCount,
                'sent' => $campaign->sentCount,
                'failed' => $campaign->failedCount,
                'unsubscribed' => $campaign->unsubCount,
                'bounced' => $campaign->bounceCount,
                'clicks' => $campaign->clickCount,
            ],
        ];

        if ($withEstimate && $audience instanceof Audience && $campaign->isDraft()) {
            try {
                $payload['estimatedRecipients'] = $this->segmentResolver->countMailable($audience, $campaign->segment);
                $payload['estimatedSmsRecipients'] = \count($this->smsSender->recipients($campaign));
            } catch (SegmentException) {
                $payload['estimatedRecipients'] = null;
            }
        }

        // Which links pulled — item reads only, a list would repeat the group-by
        // per row for numbers nobody asked the list for.
        if ($withEstimate) {
            $payload['clicksByUrl'] = $this->clickEventRepository->byUrl($campaign);
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    public static function describe(): array
    {
        $ifMatch = [['name' => 'If-Match', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string']]];
        $etag = ['ETag' => ['description' => 'Current campaign revision for If-Match, including the quotes', 'schema' => ['type' => 'string']]];
        $conflicts = [
            '409' => ['description' => 'Revision mismatch. Review current and reapply changes using current_revision.'],
            '428' => ['description' => 'Missing If-Match header'],
        ];

        return [
            'paths' => [
                '/api/newsletter/campaign' => [
                    'get' => [
                        'summary' => 'List campaigns',
                        'parameters' => [
                            ['name' => 'audience', 'in' => 'query', 'schema' => ['type' => 'string']],
                            ['name' => 'status', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => array_column(CampaignStatus::cases(), 'value')]],
                        ],
                        'responses' => ['200' => ['description' => 'OK']],
                    ],
                    'post' => ['summary' => 'Create a draft campaign', 'responses' => ['201' => ['description' => 'Created', 'headers' => $etag]]],
                ],
                '/api/newsletter/campaign/{id}' => [
                    'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                    'get' => ['summary' => 'Get a campaign, with the size of its segment while it is a draft and its clicks per link (clicksByUrl) once click tracking recorded any', 'responses' => ['200' => ['description' => 'OK', 'headers' => $etag]]],
                    'patch' => ['summary' => 'Update a draft or correct the email of a paused campaign at its current revision', 'parameters' => $ifMatch, 'responses' => ['200' => ['description' => 'OK', 'headers' => $etag]] + $conflicts],
                    'delete' => ['summary' => 'Delete a campaign at its current revision', 'parameters' => $ifMatch, 'responses' => ['204' => ['description' => 'Deleted']] + $conflicts],
                ],
                '/api/newsletter/campaign/{id}/draft' => [
                    'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                    'post' => [
                        'summary' => 'Join or synchronize the collaborative Markdown body of a draft campaign',
                        'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => [
                            'type' => 'object',
                            'required' => ['after'],
                            'properties' => [
                                'room' => ['type' => 'string', 'nullable' => true],
                                'after' => ['type' => 'integer', 'minimum' => 0],
                                'snapshot' => ['type' => 'string', 'description' => 'Base64-encoded Yjs state of the body'],
                                'content' => ['type' => 'string', 'description' => 'Markdown projected from the snapshot'],
                            ],
                        ]]]],
                        'responses' => [
                            '200' => ['description' => 'Current draft room, cursor and revision, with the baseline or snapshot when needed'],
                            '409' => ['description' => 'The campaign is no longer a draft or the revision has changed'],
                        ],
                    ],
                ],
                '/api/newsletter/campaign/{id}/duplicate' => [
                    'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                    'post' => ['summary' => 'Copy authored settings into a new draft with independent delivery and tracking identity', 'responses' => ['201' => ['description' => 'Created'], '404' => ['description' => 'Campaign not found']]],
                ],
                '/api/newsletter/campaign/{id}/check' => [
                    'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                    'get' => ['summary' => 'Run shared preflight checks without sending; returns issues with code, message, field, severity, locale and block', 'responses' => ['200' => ['description' => 'Check report']]],
                ],
                '/api/newsletter/campaign/{id}/schedule' => [
                    'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                    'post' => ['summary' => 'Arm a draft for a date', 'responses' => ['200' => ['description' => 'OK'], '422' => ['description' => 'Preflight blocked; issues explain corrections']]],
                ],
                '/api/newsletter/campaign/{id}/send' => [
                    'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                    'post' => ['summary' => 'Authorize delivery: schedule at a future scheduledAt, otherwise start now; the tick delivers', 'responses' => ['200' => ['description' => 'OK'], '422' => ['description' => 'Preflight blocked; issues explain corrections']]],
                ],
                '/api/newsletter/campaign/{id}/delivery/{operation}' => [
                    'parameters' => [
                        ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        ['name' => 'operation', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'enum' => ['pause', 'resume']]],
                    ],
                    'post' => [
                        'summary' => 'Pause delivery or resume the existing queue at the current revision',
                        'parameters' => $ifMatch,
                        'responses' => [
                            '200' => ['description' => 'Updated campaign', 'headers' => $etag],
                            '409' => ['description' => 'Revision mismatch, incompatible campaign status or delivery run in progress'],
                            '422' => ['description' => 'Resume blocked; sendIssues explain corrections', 'headers' => $etag],
                        ] + $conflicts,
                    ],
                ],
                '/api/newsletter/campaign/{id}/sms/{operation}' => [
                    'parameters' => [
                        ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        ['name' => 'operation', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'enum' => ['test', 'refresh', 'cancel']]],
                    ],
                    'post' => ['summary' => 'Queue an SMS test (phone and UUID reference required), refresh SMS delivery, or cancel pending SMS only', 'responses' => ['200' => ['description' => 'OK']]],
                ],
                '/api/newsletter/campaign/{id}/test' => [
                    'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                    'post' => ['summary' => 'Mail a preview to arbitrary addresses; touches no contact and no counter. `locale` picks which translation to proofread', 'responses' => ['200' => ['description' => 'OK']]],
                ],
            ],
            'components' => [
                'schemas' => [
                    'NewsletterCampaign' => [
                        'type' => 'object',
                        'properties' => [
                            'revision' => ['type' => 'string', 'readOnly' => true, 'description' => 'Opaque ETag value'],
                            'audience' => ['type' => 'string', 'nullable' => true],
                            'senderProfile' => ['type' => 'string', 'nullable' => true, 'description' => 'Configured sender profile id, or null to inherit the audience'],
                            'replyTo' => ['type' => 'string', 'format' => 'email', 'nullable' => true, 'description' => 'Reply-To address of this campaign, or null to inherit the sender profile, then the audience'],
                            'scheduledAt' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true, 'description' => 'Planned date until Send explicitly authorizes delivery'],
                            'subject' => ['type' => 'string'],
                            'emailLayout' => ['type' => 'string', 'nullable' => true, 'description' => 'Simple, framed, personal or a configured twig: layout. Null inherits the audience design.'],
                            'workingTitle' => ['type' => 'string', 'description' => 'Internal title; either this or subject is required to save a draft'],
                            'internalNotes' => ['type' => 'string', 'description' => 'Private preparation notes, never rendered in mail'],
                            'editorialStage' => ['type' => 'string', 'enum' => ['draft', 'review', 'ready'], 'description' => 'Optional preparation labels; never authorize sending'],
                            'slug' => ['type' => 'string', 'description' => 'utm_campaign value; derived from the subject when omitted'],
                            'preheader' => ['type' => 'string'],
                            'bodyMarkdown' => ['type' => 'string'],
                            'smsContent' => ['type' => 'string', 'nullable' => true, 'maxLength' => 480, 'description' => 'Optional SMS alternative for contacts without email'],
                            'translations' => [
                                'type' => 'object',
                                'description' => 'The same campaign per locale — {"de": {"subject", "preheader", "bodyMarkdown"}}. Merged per locale on PATCH; a locale set to null drops it. A contact is sent their own locale, else its language part, else the campaign\'s own text',
                                'additionalProperties' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'subject' => ['type' => 'string'],
                                        'preheader' => ['type' => 'string'],
                                        'bodyMarkdown' => ['type' => 'string'],
                                        'smsContent' => ['type' => 'string', 'maxLength' => 480],
                                    ],
                                ],
                            ],
                            'segment' => ['description' => 'Contact criteria, ANDed; {"any": [...]} ORs them instead', 'oneOf' => [['type' => 'array', 'items' => ['type' => 'object']], ['type' => 'object']]],
                            'rateSeconds' => ['type' => 'integer'],
                            'transactional' => ['type' => 'boolean', 'description' => 'Sends this one with no unsubscribe link and no List-Unsubscribe header. Service messages only. Read back as the effective value, so an audience carrying the flag reports true here whatever was written'],
                        ],
                    ],
                ],
            ],
        ];
    }
}
