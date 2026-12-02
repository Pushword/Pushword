<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Service;

use Pushword\Core\Collaboration\DraftExchange;
use Pushword\Newsletter\Entity\Campaign;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final readonly class CampaignLiveEditing
{
    public function __construct(private DraftExchange $exchange)
    {
    }

    public static function document(Campaign $campaign): string
    {
        return 'newsletter-campaign:'.$campaign->id;
    }

    public function sync(Request $request, Campaign $campaign): JsonResponse
    {
        return $this->exchange->sync(
            $request,
            self::document($campaign),
            $campaign,
            static fn (int $increment = 0): string => (string) ($campaign->version + $increment),
            static fn (): string => $campaign->bodyMarkdown,
            static function (string $content) use ($campaign): array {
                $campaign->bodyMarkdown = $content;

                return [];
            },
            carousel: false,
            isEditable: $campaign->isDraft(...),
        );
    }
}
