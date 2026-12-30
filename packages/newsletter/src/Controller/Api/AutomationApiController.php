<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Controller\Api;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Exception;
use InvalidArgumentException;
use Pushword\Api\Controller\AbstractApiController;
use Pushword\Newsletter\Entity\Audience;
use Pushword\Newsletter\Entity\Automation;
use Pushword\Newsletter\Entity\AutomationStep;
use Pushword\Newsletter\Repository\AudienceRepository;
use Pushword\Newsletter\Repository\AutomationRepository;
use Pushword\Newsletter\Repository\EnrollmentRepository;
use Pushword\Newsletter\Repository\TriggerLogRepository;
use Pushword\Newsletter\Segment\SegmentCriteria;
use Pushword\Newsletter\Segment\SegmentException;
use Pushword\Newsletter\Segment\SegmentResolver;
use Pushword\Newsletter\Service\EmailTemplateRegistry;
use Pushword\Newsletter\Trigger\TriggerSource;
use Pushword\Newsletter\Trigger\TriggerSourceRegistry;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Automations over HTTP: wire something to a sequence of mails, change its
 * rules, watch it run.
 *
 * Steps travel as one array rather than as a sub-resource. They are ordered and
 * an automation without them does nothing, so a single round trip writes a
 * coherent sequence and the array's order is the sequence's order.
 *
 * A `GET` on one reports both sides of the rule — how many subjects are waiting
 * and how many contacts a broadcast would reach — because an automation nobody
 * can count is one nobody switches on.
 */
#[IsGranted('ROLE_EDITOR')]
final class AutomationApiController extends AbstractApiController
{
    public function __construct(
        private readonly AutomationRepository $automationRepository,
        private readonly AudienceRepository $audienceRepository,
        private readonly EnrollmentRepository $enrollmentRepository,
        private readonly TriggerLogRepository $logRepository,
        private readonly TriggerSourceRegistry $sources,
        private readonly SegmentResolver $segmentResolver,
        private readonly EmailTemplateRegistry $emailTemplates,
        private readonly EntityManagerInterface $entityManager,
        private readonly ValidatorInterface $validator,
    ) {
    }

    #[Route('/api/newsletter/automation', name: 'pushword_api_newsletter_automation_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $pagination = $this->paginationParams($request);
        $queryBuilder = $this->automationRepository->createQueryBuilder('a');

        if (null !== $request->query->get('audience')) {
            $audience = $this->audienceRepository->findOneBySlug($request->query->getString('audience'));
            if (! $audience instanceof Audience) {
                return $this->notFound('Audience not found');
            }

            $queryBuilder->andWhere('a.audience = :audience')->setParameter('audience', $audience);
        }

        if (null !== $request->query->get('enabled')) {
            $queryBuilder->andWhere('a.enabled = :enabled')
                ->setParameter('enabled', $request->query->getBoolean('enabled'));
        }

        $total = (int) (clone $queryBuilder)->select('COUNT(a.id)')->getQuery()->getSingleScalarResult();
        $queryBuilder->orderBy('a.id', 'DESC')
            ->setFirstResult($pagination['offset'])
            ->setMaxResults($pagination['perPage']);

        /** @var list<Automation> $automations */
        $automations = $queryBuilder->getQuery()->getResult();

        return $this->respond($this->paginated(array_map($this->toArray(...), $automations), $total, $pagination['page'], $pagination['perPage']));
    }

    #[Route('/api/newsletter/automation', name: 'pushword_api_newsletter_automation_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $data = $this->decodeJson($request);

        $audience = $this->audienceRepository->findOneBySlug(\is_string($data['audience'] ?? null) ? $data['audience'] : '');
        if (! $audience instanceof Audience) {
            return $this->notFound('Audience not found');
        }

        $automation = new Automation();
        $automation->audience = $audience;

        $error = $this->apply($automation, $data);
        if ($error instanceof JsonResponse) {
            return $error;
        }

        $violations = $this->validator->validate($automation);
        if (\count($violations) > 0) {
            return $this->validationErrors($violations);
        }

        $this->entityManager->persist($automation);
        $this->entityManager->flush();

        return $this->respond($this->toArray($automation), Response::HTTP_CREATED);
    }

    #[Route('/api/newsletter/automation/{id}', name: 'pushword_api_newsletter_automation_item', requirements: ['id' => '\d+'], methods: ['GET', 'PATCH', 'DELETE'])]
    public function item(int $id, Request $request): JsonResponse
    {
        $automation = $this->automationRepository->find($id);
        if (! $automation instanceof Automation) {
            return $this->notFound('Automation not found');
        }

        return match ($request->getMethod()) {
            'GET', 'HEAD' => $this->respond($this->toArray($automation, withProgress: true)),
            'PATCH' => $this->doUpdate($automation, $request),
            'DELETE' => $this->doDelete($automation),
            default => $this->respond(['error' => 'Method not allowed'], Response::HTTP_METHOD_NOT_ALLOWED),
        };
    }

    private function doUpdate(Automation $automation, Request $request): JsonResponse
    {
        $error = $this->apply($automation, $this->decodeJson($request));
        if ($error instanceof JsonResponse) {
            return $error;
        }

        $violations = $this->validator->validate($automation);
        if (\count($violations) > 0) {
            return $this->validationErrors($violations);
        }

        try {
            $this->entityManager->flush();
        } catch (OptimisticLockException) {
            return $this->respond(['error' => 'revision_mismatch'], Response::HTTP_CONFLICT);
        }

        return $this->respond($this->toArray($automation, withProgress: true));
    }

    private function doDelete(Automation $automation): JsonResponse
    {
        // Enrollments point at the automation without being mapped back from
        // it, so nothing cascades on the ORM side. Dropping them here rather
        // than through the database's own cascade keeps the deletion whole on
        // SQLite, and keeps an already-loaded enrollment from blocking it.
        foreach ($this->enrollmentRepository->findBy(['automation' => $automation]) as $enrollment) {
            $this->entityManager->remove($enrollment);
        }

        // The markers go the same way. The campaigns they produced are left
        // alone: they are ordinary campaigns, and some of them have been sent —
        // their link back to the automation is nullable for exactly this.
        foreach ($this->logRepository->findBy(['automation' => $automation]) as $log) {
            $this->entityManager->remove($log);
        }

        $this->entityManager->remove($automation);
        $this->entityManager->flush();

        return $this->noContent();
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return JsonResponse|null the error response, or null when everything applied
     */
    private function apply(Automation $automation, array $data): ?JsonResponse
    {
        if (\array_key_exists('name', $data) && \is_string($data['name'])) {
            $automation->name = $data['name'];
        }

        if (\array_key_exists('enabled', $data) && \is_bool($data['enabled'])) {
            $automation->enabled = $data['enabled'];
        }

        if (\array_key_exists('transactional', $data) && \is_bool($data['transactional'])) {
            $automation->transactional = $data['transactional'];
        }

        // Before the criteria: which vocabulary `triggerWhen` is read in depends
        // on it, so a request changing both has to change the source first.
        if (\array_key_exists('source', $data)) {
            if (! \is_string($data['source']) || ! $this->sources->find($data['source']) instanceof TriggerSource) {
                return $this->badRequest('Unknown source; known sources: '.implode(', ', $this->sources->names()));
            }

            $automation->source = $data['source'];
        }

        if (\array_key_exists('hosts', $data)) {
            if (! \is_array($data['hosts'])) {
                return $this->badRequest('hosts must be a list');
            }

            $automation->hosts = array_values(array_filter($data['hosts'], is_string(...)));
        }

        $error = $this->applyCriteria($automation, $data);
        if ($error instanceof JsonResponse) {
            return $error;
        }

        if (\array_key_exists('activeFrom', $data)) {
            $activeFrom = $this->parseDate(\is_string($data['activeFrom']) ? $data['activeFrom'] : null);
            if (! $activeFrom instanceof DateTimeImmutable) {
                return $this->badRequest('Invalid activeFrom');
            }

            $automation->activeFrom = $activeFrom;
        }

        if (! \array_key_exists('steps', $data)) {
            return null;
        }

        if (! \is_array($data['steps'])) {
            return $this->badRequest('steps must be a list');
        }

        return $this->applySteps($automation, $data['steps']);
    }

    /**
     * `triggerWhen` is read in the source's vocabulary; the other two are contact
     * criteria whatever the source is.
     *
     * @param array<string, mixed> $data
     */
    private function applyCriteria(Automation $automation, array $data): ?JsonResponse
    {
        $source = $this->sources->for($automation);

        if (! $source instanceof TriggerSource) {
            return $this->badRequest('Unknown source; known sources: '.implode(', ', $this->sources->names()));
        }

        $languages = [
            'triggerWhen' => $source->criteria(),
            'recipientWhen' => SegmentCriteria::class,
            'stopWhen' => SegmentCriteria::class,
        ];

        foreach ($languages as $key => $criteriaClass) {
            if (! \array_key_exists($key, $data)) {
                continue;
            }

            try {
                $criteriaClass::validate($data[$key]);
            } catch (SegmentException $segmentException) {
                return $this->badRequest($key.': '.$segmentException->getMessage());
            }

            /** @var array<mixed> $criteria */
            $criteria = $data[$key];

            match ($key) {
                'triggerWhen' => $automation->triggerWhen = $criteria,
                'recipientWhen' => $automation->recipientWhen = $criteria,
                default => $automation->stopWhen = $criteria,
            };
        }

        return null;
    }

    /**
     * The array is the sequence: a caller reorders, adds or drops a step by
     * sending the list it wants.
     *
     * A step keeps its identity — the clicks and deliveries already reported
     * under it — when it names its `utmId`, or by its place in a list of the
     * same length, which is what correcting a text sends.
     *
     * @param array<mixed> $steps
     */
    private function applySteps(Automation $automation, array $steps): ?JsonResponse
    {
        $current = $automation->getOrderedSteps();
        $known = [];
        foreach ($current as $step) {
            $known[$step->getUtmId()] = $step;
        }

        $sameLength = \count($steps) === \count($current);
        $sequence = [];

        foreach (array_values($steps) as $position => $step) {
            if (! \is_array($step) || ! \is_string($step['subject'] ?? null)) {
                return $this->badRequest(\sprintf('Step #%d needs a subject', $position));
            }

            $layout = $step['emailLayout'] ?? null;
            if (null !== $layout && ! \is_string($layout)) {
                return $this->badRequest(\sprintf('Step #%d: invalid emailLayout', $position));
            }

            if (null !== $layout && '' !== $layout) {
                try {
                    $this->emailTemplates->assertLayout($layout);
                } catch (InvalidArgumentException $exception) {
                    return $this->badRequest(\sprintf('Step #%d: %s', $position, $exception->getMessage()));
                }
            }

            $utmId = $step['utmId'] ?? ($sameLength ? $current[$position]->getUtmId() : null);
            if (null !== $utmId && (! \is_string($utmId) || ! isset($known[$utmId]) || isset($sequence[$utmId]))) {
                return $this->badRequest(\sprintf('Step #%d: unknown or repeated utmId', $position));
            }

            $sequence[$utmId ?? 'new-'.$position] = [
                'step' => null !== $utmId ? $known[$utmId] : new AutomationStep(),
                'position' => $position,
                'delayMinutes' => \is_int($step['delayMinutes'] ?? null) ? $step['delayMinutes'] : 0,
                'subject' => $step['subject'],
                'bodyMarkdown' => \is_string($step['bodyMarkdown'] ?? null) ? $step['bodyMarkdown'] : '',
                'emailLayout' => $layout,
            ];
        }

        foreach ($known as $utmId => $step) {
            if (! isset($sequence[$utmId])) {
                $automation->removeStep($step);
            }
        }

        foreach ($sequence as $wanted) {
            $step = $wanted['step'];
            $step->position = $wanted['position'];
            $step->delayMinutes = $wanted['delayMinutes'];
            $step->subject = $wanted['subject'];
            $step->bodyMarkdown = $wanted['bodyMarkdown'];
            $step->emailLayout = $wanted['emailLayout'];
            $automation->addStep($step);
        }

        return null;
    }

    private function parseDate(?string $value): ?DateTimeImmutable
    {
        if (null === $value || '' === $value) {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (Exception) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    private function toArray(Automation $automation, bool $withProgress = false): array
    {
        $audience = $automation->audience;

        $payload = [
            'id' => $automation->id,
            'audience' => $audience?->slug,
            'name' => $automation->name,
            'enabled' => $automation->enabled,
            'transactional' => $automation->isTransactional(),
            'source' => $automation->source,
            'triggerWhen' => $automation->triggerWhen,
            'hosts' => $automation->hosts,
            'recipientWhen' => $automation->recipientWhen,
            'stopWhen' => $automation->stopWhen,
            'activeFrom' => $automation->activeFrom->format(DateTimeInterface::ATOM),
            'steps' => array_map(static fn (AutomationStep $step): array => [
                'utmId' => $step->getUtmId(),
                'position' => $step->position,
                'delayMinutes' => $step->delayMinutes,
                'subject' => $step->subject,
                'bodyMarkdown' => $step->bodyMarkdown,
                'emailLayout' => $step->emailLayout,
            ], $automation->getOrderedSteps()),
        ];

        if (! $withProgress) {
            return $payload;
        }

        $payload['stats'] = $this->enrollmentRepository->countByStatus($automation);
        $payload['handled'] = $this->logRepository->countFor($automation);

        $source = $this->sources->for($automation);

        try {
            $payload['waiting'] = $source?->count($automation, new DateTimeImmutable());
        } catch (SegmentException) {
            $payload['waiting'] = null;
        }

        if ($audience instanceof Audience) {
            try {
                $payload['matchingContacts'] = $this->segmentResolver->countMailable($audience, $automation->recipientWhen);
            } catch (SegmentException) {
                $payload['matchingContacts'] = null;
            }
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    public static function describe(): array
    {
        return [
            'paths' => [
                '/api/newsletter/automation' => [
                    'get' => [
                        'summary' => 'List automations',
                        'parameters' => [
                            ['name' => 'audience', 'in' => 'query', 'schema' => ['type' => 'string']],
                            ['name' => 'enabled', 'in' => 'query', 'schema' => ['type' => 'boolean']],
                        ],
                        'responses' => ['200' => ['description' => 'OK']],
                    ],
                    'post' => ['summary' => 'Create an automation with its steps', 'responses' => ['201' => ['description' => 'Created']]],
                ],
                '/api/newsletter/automation/{id}' => [
                    'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                    'get' => ['summary' => 'Get an automation, with its enrollment counts, the subjects waiting for it and how many contacts recipientWhen reaches', 'responses' => ['200' => ['description' => 'OK']]],
                    'patch' => ['summary' => 'Update an automation; sending steps replaces the whole sequence. A step keeps its statistics when it carries its utmId, or its place in a list of the same length', 'responses' => ['200' => ['description' => 'OK'], '409' => ['description' => 'Concurrent edit. Reload the automation before retrying.']]],
                    'delete' => ['summary' => 'Delete an automation, its enrollments and its markers; the campaigns it created are kept', 'responses' => ['204' => ['description' => 'Deleted']]],
                ],
            ],
            'components' => [
                'schemas' => [
                    'NewsletterAutomation' => [
                        'type' => 'object',
                        'properties' => [
                            'audience' => ['type' => 'string'],
                            'name' => ['type' => 'string'],
                            'enabled' => ['type' => 'boolean'],
                            'transactional' => ['type' => 'boolean', 'description' => 'Sends this sequence with no unsubscribe link and no List-Unsubscribe header. Service messages only. Read back as the effective value, so an audience carrying the flag reports true here whatever was written'],
                            'source' => ['type' => 'string', 'description' => 'What this watches: "contact", "page", or any source a bundle registered'],
                            'triggerWhen' => ['description' => "Criteria in the source's own vocabulary, ANDed; {\"any\": [...]} ORs them instead. Empty matches every subject. A contact source speaks tag, locale, createdAt, confirmedAt, prop.<key>; a page source slug, template, parent, ancestor, tag, prop.<key>", 'oneOf' => [['type' => 'array', 'items' => ['type' => 'object']], ['type' => 'object']]],
                            'hosts' => ['type' => 'array', 'description' => 'Hosts to watch, for the sources scoped to one; empty watches every one', 'items' => ['type' => 'string']],
                            'recipientWhen' => ['description' => 'Contact criteria for the mails an occurrence broadcasts. Ignored when the occurrence names its own contact — a drip is addressed to whoever triggered it', 'oneOf' => [['type' => 'array', 'items' => ['type' => 'object']], ['type' => 'object']]],
                            'stopWhen' => ['type' => 'array', 'description' => 'Re-checked before each step of a drip', 'items' => ['type' => 'object']],
                            'activeFrom' => ['type' => 'string', 'format' => 'date-time', 'description' => 'Nothing that occurred before this ever triggers; defaults to now'],
                            'steps' => [
                                'type' => 'array',
                                'description' => 'The whole sequence, in order',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'delayMinutes' => ['type' => 'integer', 'description' => 'After the occurrence for the first step, after the previous one otherwise'],
                                        'subject' => ['type' => 'string', 'description' => 'May quote what the source lends: {{ page.h1 }}, {{ page.excerpt }}, {{ page.url }}, {{ page.mainImage }}, {{ contact.name }}'],
                                        'bodyMarkdown' => ['type' => 'string', 'description' => 'Markdown, same placeholders'],
                                        'emailLayout' => ['type' => 'string', 'nullable' => true, 'description' => 'Simple, framed, personal or a configured twig: layout. Null or omitted inherits the audience design.'],
                                        'utmId' => ['type' => 'string', 'description' => 'Identity its clicks and deliveries are reported under. Send back the one you read to keep it when adding, removing or reordering steps; an unknown or repeated one is refused'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}
