<?php

declare(strict_types=1);

namespace Pushword\Core\Security;

use KnpU\OAuth2ClientBundle\Client\ClientRegistry;
use KnpU\OAuth2ClientBundle\Client\OAuth2ClientInterface;
use KnpU\OAuth2ClientBundle\Client\Provider\GithubClient;
use KnpU\OAuth2ClientBundle\Security\Authenticator\OAuth2Authenticator;
use League\OAuth2\Client\Exception\HostedDomainException;
use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Token\AccessToken;
use Pushword\Core\Entity\User;
use Pushword\Core\Repository\UserRepository;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use TheNetworg\OAuth2\Client\Provider\Azure;

/**
 * Generic OAuth authenticator that works with any provider configured in knpu_oauth2_client.
 */
final class OAuthAuthenticator extends OAuth2Authenticator
{
    public function __construct(
        private readonly ClientRegistry $clientRegistry,
        private readonly RouterInterface $router,
        private readonly UserRepository $userRepository,
    ) {
    }

    public function supports(Request $request): bool
    {
        return 'pushword_oauth_check' === $request->attributes->get('_route');
    }

    public function authenticate(Request $request): SelfValidatingPassport
    {
        /** @var string $provider */
        $provider = $request->attributes->get('provider');

        $client = $this->clientRegistry->getClient($provider);
        $accessToken = $this->exchangeCode($client);

        return new SelfValidatingPassport(
            new UserBadge($accessToken->getToken(), function () use ($accessToken, $client): object {
                try {
                    $email = $client instanceof GithubClient
                        ? $this->fetchVerifiedGithubEmail($client, $accessToken)
                        : $this->fetchVerifiedEmail($client, $accessToken);
                } catch (IdentityProviderException $e) {
                    // A GitHub App, for instance, reads the addresses only with their permission.
                    throw new CustomUserMessageAuthenticationException('oauthNoEmail', previous: $e);
                }

                $user = $this->userRepository->findOneBy(['email' => $email]);

                if (null === $user) {
                    throw new CustomUserMessageAuthenticationException('oauthUserNotFound');
                }

                return $user;
            }),
            [new RememberMeBadge()],
        );
    }

    private function exchangeCode(OAuth2ClientInterface $client): AccessToken
    {
        $provider = $client->getOAuth2Provider();
        $tenant = $provider instanceof Azure ? $provider->tenant : null;

        try {
            return $this->fetchAccessToken($client);
        } finally {
            // Decoding an ID token replaces a configured `common` with the tenant that issued it.
            // Left in place, the next request of a worker would take that tenant for a pinned one.
            if ($provider instanceof Azure) {
                $provider->tenant = $tenant;
            }
        }
    }

    /**
     * The email is the only link to a Pushword account, so the provider must vouch for it:
     * anyone can type someone else's address in a profile.
     */
    private function fetchVerifiedEmail(OAuth2ClientInterface $client, AccessToken $accessToken): string
    {
        try {
            $claims = $client->fetchUserFromToken($accessToken)->toArray();
        } catch (HostedDomainException $e) {
            throw new CustomUserMessageAuthenticationException('oauthUserNotFound', previous: $e);
        }

        $email = $claims['email'] ?? null;

        if (! \is_string($email) || '' === $email) {
            throw new CustomUserMessageAuthenticationException('oauthNoEmail');
        }

        $oauthProvider = $client->getOAuth2Provider();
        $isVerified = $oauthProvider instanceof Azure
            ? $this->isPinnedTenant($oauthProvider->tenant) || $this->isTrue($claims['xms_edov'] ?? null)
            : $this->isTrue($claims['email_verified'] ?? $claims['verified_email'] ?? null);

        if (! $isVerified) {
            throw new CustomUserMessageAuthenticationException('oauthEmailNotVerified');
        }

        return $email;
    }

    /**
     * GitHub's profile carries no verification flag, only the list of addresses does.
     */
    private function fetchVerifiedGithubEmail(GithubClient $client, AccessToken $accessToken): string
    {
        $provider = $client->getOAuth2Provider();
        $emails = $provider->getParsedResponse($provider->getAuthenticatedRequest(
            AbstractProvider::METHOD_GET,
            $provider->getResourceOwnerDetailsUrl($accessToken).'/emails',
            $accessToken,
        ));

        /** @var array{email: string, primary: bool, verified: bool} $email */
        foreach (\is_array($emails) ? $emails : [] as $email) {
            if ($email['primary'] && $email['verified']) {
                return $email['email'];
            }
        }

        throw new CustomUserMessageAuthenticationException('oauthEmailNotVerified');
    }

    /**
     * Any Entra ID directory can sign in through the shared tenants, and its administrator
     * chooses the email of its users.
     */
    private function isPinnedTenant(mixed $tenant): bool
    {
        return \is_string($tenant) && ! \in_array($tenant, ['', 'common', 'organizations', 'consumers'], true);
    }

    /**
     * Providers send a boolean, "true" or "1".
     */
    private function isTrue(mixed $claim): bool
    {
        return filter_var($claim, \FILTER_VALIDATE_BOOL);
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): RedirectResponse
    {
        if (($user = $token->getUser()) instanceof User && $user->requiresPasswordChange()) {
            return new RedirectResponse($this->router->generate('pushword_login_change_password'));
        }

        /** @var string $targetUrl */
        $targetUrl = $request->getSession()->get('_security.main.target_path')
            ?? $this->router->generate('pushword_admin');

        return new RedirectResponse($targetUrl);
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): RedirectResponse
    {
        $request->getSession()->set('oauth_error', $exception->getMessageKey());

        return new RedirectResponse($this->router->generate('pushword_login'));
    }
}
