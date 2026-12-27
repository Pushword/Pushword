<?php

declare(strict_types=1);

namespace Pushword\Api\Security;

use Pushword\Core\Entity\ApiAccessToken;
use Symfony\Component\Routing\RouterInterface;

final readonly class ApiTokenSections
{
    private const array CORE_LABELS = [
        'pages' => 'adminLabelContent',
        'redirections' => 'adminLabelRedirection',
        'media' => 'adminLabelMedias',
        'users' => 'adminLabelUsers',
        'cheatsheet' => 'adminLabelCheatsheet',
        'App.Controller' => 'adminApiAccessApplication',
    ];

    public function __construct(private RouterInterface $router)
    {
    }

    /** @return array<string, string> */
    public function choices(): array
    {
        $choices = [];
        foreach ($this->router->getRouteCollection()->all() as $name => $route) {
            if (1 !== preg_match('~^/(?:admin|api)(?:/|$)~', $route->getPath())) {
                continue;
            }

            $section = $this->forRoute($name, $route->getDefault('_controller'));
            if (null !== $section) {
                $label = self::CORE_LABELS[$section] ?? preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', str_replace('.', ' · ', $section)) ?? $section;
                $choices[$label] = ApiAccessToken::SECTION_PREFIX.$section;
            }
        }

        ksort($choices, \SORT_NATURAL | \SORT_FLAG_CASE);

        return $choices;
    }

    public function forRoute(string $name, mixed $controller): ?string
    {
        if ('pushword_switch_user' === $name) {
            return 'users';
        }

        // These inherited PageCrudController actions can be registered on the
        // redirection subclass, depending on the order EasyAdmin loads routes.
        if (\in_array($name, ['pushword_page_toggle_publish', 'pushword_page_toggle_hold', 'pushword_page_inline_update'], true)) {
            return 'pages';
        }

        if (! \is_string($controller) || 1 !== preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\\\\([A-Za-z_][A-Za-z0-9_]*)\\\\/', $controller, $parts)) {
            return null;
        }

        if (\in_array($parts[1], ['EasyCorp', 'Symfony'], true)) {
            return null;
        }

        if ('Pushword' !== $parts[1]) {
            return $parts[1].'.'.$parts[2];
        }

        $module = $parts[2];
        if (! \in_array($module, ['Core', 'Admin', 'Api'], true)) {
            return $module;
        }

        $class = substr(strrchr(explode('::', $controller, 2)[0], '\\') ?: '', 1);

        return match (true) {
            str_starts_with($class, 'PageRedirection') => 'redirections',
            str_starts_with($class, 'PageCheatSheet'), str_starts_with($class, 'MarkdownCheatsheet') => 'cheatsheet',
            str_starts_with($class, 'Page'), 'AdminFragmentController' === $class, 'TranslationReviewController' === $class => 'pages',
            str_starts_with($class, 'Media') => 'media',
            'UserCrudController' === $class => 'users',
            default => null,
        };
    }
}
