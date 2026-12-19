<?php

declare(strict_types=1);

namespace Pushword\Api\Controller;

use Pushword\Api\Service\OpenApiBuilder;
use Pushword\Api\Service\OpenApiDiscovery;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Cache\CacheInterface;

final class DocsApiController extends AbstractApiController
{
    private const int ENCODING = JsonResponse::DEFAULT_ENCODING_OPTIONS | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR;

    public function __construct(
        private readonly OpenApiBuilder $builder,
        #[Autowire(service: 'cache.system')]
        private readonly CacheInterface $cache,
        #[Autowire(param: 'kernel.debug')]
        private readonly bool $debug,
    ) {
    }

    #[Route('/api/docs', name: 'pushword_api_docs', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $format = $request->query->get('format', 'openapi');
        if (! \in_array($format, ['openapi', 'agent'], true)) {
            return $this->badRequest('Invalid format');
        }

        $section = $request->query->get('section');
        $operation = $request->query->get('operation');
        // The installed routes and page schemas change with the Symfony build.
        $encode = fn (): string => json_encode($this->builder->build(), self::ENCODING);
        $json = $this->debug ? $encode() : $this->cache->get('pushword.api.openapi', $encode);

        if ('agent' === $format || null !== $section || null !== $operation) {
            $selection = OpenApiDiscovery::select($json, 'agent' === $format, $section, $operation);
            if (null === $selection) {
                return $this->notFound('No matching operation');
            }

            $json = json_encode($selection, self::ENCODING);
        }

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
                        'parameters' => [
                            ['name' => 'format', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['openapi', 'agent']], 'description' => 'Use agent to count operations by section or list methods by path within a section.'],
                            ['name' => 'section', 'in' => 'query', 'schema' => ['type' => 'string'], 'example' => 'pages'],
                            ['name' => 'operation', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => 'METHOD and path template, or operationId.', 'example' => 'PATCH /api/page/{host}/{slug}'],
                        ],
                        'responses' => [
                            '200' => ['description' => 'OpenAPI document or compact index', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]],
                            '400' => ['description' => 'Invalid format'],
                            '404' => ['description' => 'No matching operation'],
                        ],
                    ],
                ],
            ],
        ];
    }
}
