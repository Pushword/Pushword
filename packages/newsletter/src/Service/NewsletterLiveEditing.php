<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Service;

use Pushword\Core\Collaboration\DraftExchange;
use Pushword\Newsletter\Entity\Campaign;
use Pushword\Newsletter\Entity\EmailBlock;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final readonly class NewsletterLiveEditing
{
    public function __construct(
        private DraftExchange $exchange,
        private ValidatorInterface $validator,
    ) {
    }

    public static function document(Campaign|EmailBlock $content): string
    {
        return ($content instanceof Campaign ? 'newsletter-campaign:' : 'newsletter-block:').$content->id;
    }

    public function sync(Request $request, Campaign|EmailBlock $content): JsonResponse
    {
        return $this->exchange->sync(
            $request,
            self::document($content),
            $content,
            static fn (int $increment = 0): string => (string) ($content->version + $increment),
            static fn (): string => $content->bodyMarkdown,
            fn (string $markdown): array => $this->apply($content, $markdown),
            carousel: false,
            isEditable: $content instanceof Campaign ? $content->isDraft(...) : null,
        );
    }

    /** @return list<array{path: string, message: string}> */
    private function apply(Campaign|EmailBlock $content, string $markdown): array
    {
        if ($content instanceof EmailBlock) {
            $errors = [];
            foreach ($this->validator->validatePropertyValue($content, 'bodyMarkdown', $markdown) as $violation) {
                $errors[] = ['path' => 'bodyMarkdown', 'message' => (string) $violation->getMessage()];
            }
            if ([] !== $errors) {
                return $errors;
            }
        }

        $content->bodyMarkdown = $markdown;

        return [];
    }
}
