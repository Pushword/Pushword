<?php

declare(strict_types=1);

namespace Pushword\Api\Service;

use stdClass;

final class OpenApiDiscovery
{
    private const array METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];

    /** @return array<string, mixed>|null */
    public static function select(string $json, bool $agent, ?string $section, ?string $operation): ?array
    {
        /** @var array{paths: stdClass, components: stdClass, security: list<stdClass>, ...} $document */
        $document = (array) json_decode($json, flags: \JSON_THROW_ON_ERROR);
        $methodKeys = array_flip(self::METHODS);
        $counts = [];
        $paths = [];
        $index = [];
        $security = $document['security'];
        /** @var array<string, stdClass> $pathItems */
        $pathItems = (array) $document['paths'];
        foreach ($pathItems as $path => $item) {
            $fields = (array) $item;
            $methods = array_intersect_key($fields, $methodKeys);
            foreach ($methods as $method => $action) {
                /** @var array{operationId?: string, x-pushword-section?: ?string, x-pushword-admin-route?: string, security?: list<stdClass>} $details */
                $details = (array) $action;
                $name = isset($details['x-pushword-admin-route'])
                    ? 'admin.'.($details['x-pushword-section'] ?? 'full')
                    : self::resource($path);
                $verb = strtoupper($method);
                if (null !== $section && $name !== $section) {
                    continue;
                }

                if (null !== $operation && $operation !== $verb.' '.$path && $operation !== ($details['operationId'] ?? null)) {
                    continue;
                }

                $counts[$name] = ($counts[$name] ?? 0) + 1;
                if ($agent) {
                    $index[$path][] = $verb;

                    continue;
                }

                // Preserve shared path parameters and other Path Item fields.
                $paths[$path] ??= array_diff_key($fields, $methodKeys);
                $paths[$path][$method] = $action;
                array_push($security, ...($details['security'] ?? []));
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

        /** @var array<string, stdClass|array<array-key, mixed>> $components */
        $components = (array) $document['components'];
        $used = ['securitySchemes' => []];
        foreach ($security as $requirement) {
            $used['securitySchemes'] += array_fill_keys(array_keys((array) $requirement), true);
        }
        self::collectReferences($paths, $components, $used);
        $selectedComponents = [];
        foreach ($components as $group => $entries) {
            $selected = array_intersect_key((array) $entries, $used[$group] ?? []);
            if ([] !== $selected) {
                $selectedComponents[$group] = (object) $selected;
            }
        }

        $document['components'] = (object) $selectedComponents;

        return $document;
    }

    private static function resource(string $path): string
    {
        $resource = explode('/', $path)[2];

        return 'page' === $resource ? 'pages' : $resource;
    }

    /**
     * @param array<array-key, mixed>|stdClass                $node
     * @param array<string, stdClass|array<array-key, mixed>> $components
     * @param array<string, array<array-key, true>>           $used
     */
    private static function collectReferences(array|stdClass $node, array $components, array &$used): void
    {
        foreach ((array) $node as $key => $value) {
            if (\is_array($value) || $value instanceof stdClass) {
                self::collectReferences($value, $components, $used);

                continue;
            }

            if ('$ref' !== $key || ! \is_string($value) || 1 !== preg_match('~^#/components/([^/]+)/([^/]+)~', $value, $parts)) {
                continue;
            }

            [, $group, $name] = $parts;
            $target = ((array) ($components[$group] ?? []))[$name] ?? null;
            if ((\is_array($target) || $target instanceof stdClass) && ! isset($used[$group][$name])) {
                $used[$group][$name] = true;
                self::collectReferences($target, $components, $used);
            }
        }
    }
}
