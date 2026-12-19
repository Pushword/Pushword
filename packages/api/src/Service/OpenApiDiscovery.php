<?php

declare(strict_types=1);

namespace Pushword\Api\Service;

final class OpenApiDiscovery
{
    private const array METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];

    /** @return array<string, mixed>|null */
    public static function select(string $json, bool $agent, ?string $section, ?string $operation): ?array
    {
        /** @var array{paths: array<string, array<string, mixed>>, components: array<string, array<string, mixed>>, security: list<array<string, mixed>>, ...} $document */
        $document = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        $methodKeys = array_flip(self::METHODS);
        $counts = [];
        $paths = [];
        $index = [];
        $security = $document['security'];
        foreach ($document['paths'] as $path => $item) {
            $methods = array_intersect_key($item, $methodKeys);
            foreach ($methods as $method => $action) {
                /** @var array{operationId?: string, x-pushword-section?: ?string, x-pushword-admin-route?: string, security?: list<array<string, mixed>>} $action */
                $name = isset($action['x-pushword-admin-route'])
                    ? 'admin.'.($action['x-pushword-section'] ?? 'full')
                    : self::resource($path);
                $verb = strtoupper($method);
                if (null !== $section && $name !== $section) {
                    continue;
                }

                if (null !== $operation && $operation !== $verb.' '.$path && $operation !== ($action['operationId'] ?? null)) {
                    continue;
                }

                $counts[$name] = ($counts[$name] ?? 0) + 1;
                if ($agent) {
                    $index[$path][] = $verb;

                    continue;
                }

                // Preserve shared path parameters and other Path Item fields.
                $paths[$path] ??= array_diff_key($item, $methodKeys);
                $paths[$path][$method] = $action;
                array_push($security, ...($action['security'] ?? []));
            }
        }

        if ([] === $counts) {
            return null;
        }

        if ($agent) {
            if (null === $section && null === $operation) {
                ksort($counts);

                return ['sections' => $counts, 'usage' => 'Add section=NAME for paths and methods. Omit format for OpenAPI.'];
            }

            return [
                'paths' => array_map(static fn (array $verbs): string => implode(' ', $verbs), $index),
                'usage' => 'GET /api/docs?operation=METHOD%20/PATH for the OpenAPI contract. Use the path template as listed.',
            ];
        }

        $document['paths'] = $paths;
        if (! isset($counts['pages'])) {
            unset($document['x-pushword-page-properties']);
        }

        $used = ['securitySchemes' => array_merge(...$security)];
        self::collectReferences($paths, $document['components'], $used);
        foreach ($document['components'] as $group => $entries) {
            $selected = array_intersect_key($entries, $used[$group] ?? []);
            if ([] === $selected) {
                unset($document['components'][$group]);
            } else {
                $document['components'][$group] = $selected;
            }
        }

        return $document;
    }

    private static function resource(string $path): string
    {
        $resource = explode('/', $path)[2];

        return 'page' === $resource ? 'pages' : $resource;
    }

    /**
     * @param array<array-key, mixed>             $node
     * @param array<string, array<string, mixed>> $components
     * @param array<string, array<string, mixed>> $used
     */
    private static function collectReferences(array $node, array $components, array &$used): void
    {
        foreach ($node as $key => $value) {
            if (\is_array($value)) {
                self::collectReferences($value, $components, $used);

                continue;
            }

            if ('$ref' !== $key || ! \is_string($value) || 1 !== preg_match('~^#/components/([^/]+)/([^/]+)~', $value, $parts)) {
                continue;
            }

            [, $group, $name] = $parts;
            $target = $components[$group][$name] ?? null;
            if (\is_array($target) && ! isset($used[$group][$name])) {
                $used[$group][$name] = true;
                self::collectReferences($target, $components, $used);
            }
        }
    }
}
