<?php

declare(strict_types=1);

namespace Pushword\Api\Controller;

use Pushword\Api\Service\OpenApiBuilder;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Cache\CacheInterface;

final class DocsApiController extends AbstractApiController
{
    public function __construct(
        private readonly OpenApiBuilder $builder,
        #[Autowire(service: 'cache.system')]
        private readonly CacheInterface $cache,
        #[Autowire(param: 'kernel.debug')]
        private readonly bool $debug,
    ) {
    }

    #[Route('/api/docs', name: 'pushword_api_docs', methods: ['GET'])]
    public function index(): JsonResponse
    {
        // The installed routes and page schemas change with the Symfony build.
        $encode = fn (): string => json_encode($this->builder->build(), JsonResponse::DEFAULT_ENCODING_OPTIONS | \JSON_THROW_ON_ERROR);
        $json = $this->debug ? $encode() : $this->cache->get('pushword.api.openapi', $encode);

        return JsonResponse::fromJsonString($json, headers: [
            'Cache-Control' => 'public, max-age=60',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function describe(): array
    {
        return [
            'paths' => [
                '/api/docs' => [
                    'get' => [
                        'summary' => 'Self-describing OpenAPI 3.1 document',
                        'security' => [],
                        'responses' => [
                            '200' => ['description' => 'OpenAPI document', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]],
                        ],
                    ],
                ],
            ],
        ];
    }
}
