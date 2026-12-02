<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Controller\Api;

use Pushword\Api\Controller\AbstractApiController;
use Pushword\Core\Collaboration\LivePresence;
use Pushword\Newsletter\Entity\EmailBlock;
use Pushword\Newsletter\Service\NewsletterLiveEditing;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_EDITOR')]
final class EmailBlockApiController extends AbstractApiController
{
    #[Route('/api/newsletter/block/{id}/draft', name: 'pushword_api_newsletter_block_draft', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function syncDraft(EmailBlock $block, Request $request, NewsletterLiveEditing $editing, LivePresence $presence): JsonResponse
    {
        return $presence->syncApi(NewsletterLiveEditing::document($block), $this->getApiUser(), static fn (): JsonResponse => $editing->sync($request, $block));
    }

    /** @return array<string, mixed> */
    public static function describe(): array
    {
        return ['paths' => [
            '/api/newsletter/block/{id}/draft' => [
                'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                'post' => [
                    'summary' => 'Join or synchronize the collaborative Markdown body of a reusable email block',
                    'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => [
                        'type' => 'object',
                        'required' => ['after'],
                        'properties' => [
                            'room' => ['type' => ['string', 'null']],
                            'after' => ['type' => 'integer', 'minimum' => 0],
                            'snapshot' => ['type' => 'string', 'description' => 'Base64-encoded Yjs state of the body'],
                            'content' => ['type' => 'string', 'description' => 'Markdown projected from the snapshot'],
                        ],
                    ]]]],
                    'responses' => [
                        '200' => ['description' => 'Current draft room, cursor and revision, with the baseline or snapshot when needed'],
                        '409' => ['description' => 'Revision mismatch'],
                        '422' => ['description' => 'Invalid snapshot or empty content'],
                    ],
                ],
            ],
        ]];
    }
}
