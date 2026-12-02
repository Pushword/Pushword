<?php

declare(strict_types=1);

use KnpU\OAuth2ClientBundle\KnpUOAuth2ClientBundle;
use Pushword\Admin\Controller\MediaCrudController;
use Pushword\Admin\Controller\PageCrudController;
use Pushword\Api\Security\ApiTokenAuthenticator;
use Pushword\Core\Security\ApiTokenAdminRequestMatcher;
use Pushword\Core\Security\LoginFormAuthenticator;
use Pushword\Core\Security\LoginRateLimiter;
use Pushword\Core\Security\OAuthAuthenticator;
use Pushword\Flat\Controller\Api\ContentSnapshotApiController;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $containerConfigurator): void {
    // Build authenticators list - only include OAuth if the bundle is installed
    $authenticators = [LoginFormAuthenticator::class];
    if (class_exists(KnpUOAuth2ClientBundle::class)) {
        $authenticators[] = OAuthAuthenticator::class;
    }

    // The optional pushword/api bundle exposes a token-authenticated REST mirror of the admin.
    $firewalls = [
        'dev' => [
            'pattern' => '^/(_(profiler|wdt)|css|images|js)/',
            'security' => false,
        ],
    ];
    $accessControl = [
        [
            'path' => '^/login',
            'roles' => 'PUBLIC_ACCESS',
        ],
        [
            'path' => '^/admin/fragment/',
            'roles' => 'PUBLIC_ACCESS',
        ],
    ];
    $logout = [
        'path' => 'pushword_logout',
        'clear_site_data' => ['cache'],
    ];
    $switchUser = [
        'path' => 'pushword_switch_user',
        'enable_csrf' => true,
    ];

    if (class_exists(ApiTokenAuthenticator::class)) {
        // The bearer header is required on every admin API request, including requests
        // carrying the separate session cookie used for the admin's CSRF tokens.
        $firewalls['admin_api'] = [
            'request_matcher' => ApiTokenAdminRequestMatcher::class,
            'provider' => 'pushword_user_provider',
            'custom_authenticators' => [ApiTokenAuthenticator::class],
            'logout' => $logout,
            'switch_user' => $switchUser,
        ];
        $firewalls['api'] = [
            'pattern' => '^/api(/|$)',
            'stateless' => true,
            // Explicit provider: required when a downstream app registers a second
            // provider, otherwise the authenticator's provider is ambiguous. API
            // tokens live on the User entity, so the user provider is the right one.
            'provider' => 'pushword_user_provider',
            'custom_authenticators' => [ApiTokenAuthenticator::class],
        ];
        $accessControl[] = ['path' => '^/api/docs', 'roles' => 'PUBLIC_ACCESS'];
        $accessControl[] = ['path' => '^/api/flat/(lock|unlock|status)', 'roles' => 'PUBLIC_ACCESS'];
        if (class_exists(ContentSnapshotApiController::class)) {
            $accessControl[] = ['path' => '^/api/content/snapshot\\.tar\\.gz$', 'roles' => 'PUBLIC_ACCESS'];
        }

        $accessControl[] = ['path' => '^/api/', 'roles' => 'ROLE_EDITOR'];
    }

    $firewalls['main'] = [
        'lazy' => true,
        'provider' => 'pushword_user_provider',
        'custom_authenticators' => $authenticators,
        'entry_point' => LoginFormAuthenticator::class,
        'login_throttling' => [
            'limiter' => LoginRateLimiter::class,
        ],
        'logout' => $logout,
        'remember_me' => [
            'lifetime' => 31_536_000,
            'always_remember_me' => false,
            'secret' => '%kernel.secret%',
        ],
        'switch_user' => $switchUser,
    ];

    $accessControl[] = [
        'path' => '^/admin',
        'roles' => 'ROLE_EDITOR',
    ];

    $containerConfigurator->extension('security', [
        'password_hashers' => [
            '%pw.entity_user%' => [
                'algorithm' => 'auto',
            ],
        ],
        'role_hierarchy' => [
            'ROLE_EDITOR' => [
                0 => 'ROLE_USER',
                1 => 'ROLE_'.strtoupper(PageCrudController::class).'_ALL',
                2 => 'ROLE_'.strtoupper(MediaCrudController::class).'_ALL',
            ],
            'ROLE_ADMIN' => [
                0 => 'ROLE_EDITOR',
                1 => 'ROLE_PUSHWORD_ADMIN',
                2 => 'ROLE_PUSHWORD_ADMIN_THEME',
            ],
            'ROLE_SUPER_ADMIN' => [
                0 => 'ROLE_ADMIN',
                1 => 'ROLE_ALLOWED_TO_SWITCH',
            ],
        ],
        'access_decision_manager' => [
            'strategy' => 'unanimous',
        ],
        'providers' => [
            'pushword_user_provider' => [
                'entity' => [
                    'class' => '%pw.entity_user%',
                    'property' => 'email',
                ],
            ],
        ],
        'firewalls' => $firewalls,
        'access_control' => $accessControl,
    ]);
};
