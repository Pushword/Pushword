<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Security;

use Doctrine\ORM\EntityManagerInterface;
use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use KnpU\OAuth2ClientBundle\Client\ClientRegistry;
use KnpU\OAuth2ClientBundle\Client\OAuth2Client;
use KnpU\OAuth2ClientBundle\Client\Provider\GithubClient;
use League\OAuth2\Client\Provider\GenericProvider;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\RequestInterface;
use Pushword\Core\Entity\User;
use ReflectionProperty;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Drives both OAuth routes with the real providers; only their outbound HTTP is faked.
 */
#[Group('integration')]
final class OAuthAuthenticatorTest extends WebTestCase
{
    private const string EMAIL = 'oauth-victim@example.tld';

    private const string FOREIGN_TENANT = '11111111-1111-1111-1111-111111111111';

    private const string HOME_TENANT = '22222222-2222-2222-2222-222222222222';

    private KernelBrowser $client;

    private int $userId;

    /** @var list<string> */
    private array $env = [];

    protected function tearDown(): void
    {
        foreach ($this->env as $name) {
            unset($_ENV[$name]);
        }

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = $em->find(User::class, $this->userId);
        self::assertInstanceOf(User::class, $user);
        $em->remove($user);
        $em->flush();

        parent::tearDown();
    }

    /** @param list<string> $scopes */
    #[DataProvider('authorizationRequests')]
    public function testStartSendsTheVisitorToTheProvider(string $provider, string $url, array $scopes): void
    {
        $this->boot();
        $this->fakeHttp($provider, []);

        $this->client->request('GET', '/login/oauth/'.$provider);

        self::assertResponseRedirects();
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith($url.'?', $location);
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $query);
        self::assertSame(implode(' ', $scopes), $query['scope'] ?? null);
        self::assertNotEmpty($query['state'] ?? null);
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function authorizationRequests(): iterable
    {
        yield 'google' => ['google', 'https://accounts.google.com/o/oauth2/v2/auth', ['openid', 'email', 'profile']];
        yield 'microsoft' => ['microsoft', 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize', ['openid', 'email', 'profile']];
        yield 'github' => ['github', 'https://github.com/login/oauth/authorize', ['user:email']];
        yield 'any other provider' => ['other', 'https://idp.example/authorize', ['email']];
    }

    /** @param array<mixed> $claims */
    #[DataProvider('verifiedIdentities')]
    public function testVerifiedEmailOpensTheMatchingAccount(string $provider, array $claims, string $tenant = 'common'): void
    {
        $this->boot($tenant);

        $this->signIn($provider, $claims);

        self::assertResponseRedirects('/admin/dashboard');
        self::assertNull($this->oauthError());
    }

    /** @return iterable<string, array{0: string, 1: array<mixed>, 2?: string}> */
    public static function verifiedIdentities(): iterable
    {
        yield 'google' => ['google', ['email' => self::EMAIL, 'email_verified' => true]];
        yield 'flag sent as a string' => ['other', ['email' => self::EMAIL, 'email_verified' => 'true']];
        yield 'flag of the older google endpoint' => ['other', ['email' => self::EMAIL, 'verified_email' => true]];
        yield 'microsoft, verified domain' => ['microsoft', ['email' => self::EMAIL, 'xms_edov' => true]];
        yield 'microsoft, verified domain as a string' => ['microsoft', ['email' => self::EMAIL, 'xms_edov' => '1']];
        yield 'microsoft, own directory' => ['microsoft', ['email' => self::EMAIL, 'tid' => self::HOME_TENANT], self::HOME_TENANT];
        yield 'github, primary address' => ['github', [
            ['email' => 'other@example.tld', 'primary' => false, 'verified' => true],
            ['email' => self::EMAIL, 'primary' => true, 'verified' => true],
        ]];
    }

    /** @param array<mixed> $claims */
    #[DataProvider('unprovenIdentities')]
    public function testUnprovenEmailIsRefused(string $provider, array $claims, string $error, string $tenant = 'common'): void
    {
        $this->boot($tenant);

        $this->signIn($provider, $claims);

        self::assertResponseRedirects('/login');
        self::assertSame($error, $this->oauthError());

        $this->client->request('GET', '/admin');
        self::assertResponseRedirects('http://localhost/login');
    }

    /** @return iterable<string, array{0: string, 1: array<mixed>, 2: string, 3?: string}> */
    public static function unprovenIdentities(): iterable
    {
        yield 'google, unverified' => ['google', ['email' => self::EMAIL, 'email_verified' => false], 'oauthEmailNotVerified'];
        yield 'google, flag missing' => ['google', ['email' => self::EMAIL], 'oauthEmailNotVerified'];
        yield 'contradictory flags' => ['other', ['email' => self::EMAIL, 'email_verified' => false, 'verified_email' => true], 'oauthEmailNotVerified'];
        yield 'verified, unknown account' => ['google', ['email' => 'nobody@example.tld', 'email_verified' => true], 'oauthUserNotFound'];
        yield 'no email' => ['google', ['email_verified' => true], 'oauthNoEmail'];
        yield 'empty email' => ['other', ['email' => '', 'email_verified' => true], 'oauthNoEmail'];
        yield 'microsoft, foreign directory' => ['microsoft', ['email' => self::EMAIL], 'oauthEmailNotVerified'];
        yield 'microsoft, unverified domain' => ['microsoft', ['email' => self::EMAIL, 'xms_edov' => false], 'oauthEmailNotVerified'];
        yield 'microsoft, flag it never issues' => ['microsoft', ['email' => self::EMAIL, 'email_verified' => true], 'oauthEmailNotVerified'];
        yield 'microsoft, user name only' => ['microsoft', ['preferred_username' => self::EMAIL, 'xms_edov' => true], 'oauthNoEmail'];
        yield 'github, no address' => ['github', [], 'oauthEmailNotVerified'];
        yield 'github, addresses the app may not read' => ['github', ['error' => 'Resource not accessible by integration'], 'oauthNoEmail'];
        yield 'profile the provider refuses' => ['other', ['error' => 'insufficient_scope'], 'oauthNoEmail'];
        yield 'github, unverified primary' => ['github', [['email' => self::EMAIL, 'primary' => true, 'verified' => false]], 'oauthEmailNotVerified'];
        yield 'github, unverified first address' => ['github', [
            ['email' => self::EMAIL, 'primary' => false, 'verified' => false],
            ['email' => 'attacker@example.tld', 'primary' => true, 'verified' => true],
        ], 'oauthUserNotFound'];
    }

    /**
     * The Azure provider lives as long as a worker and adopts the tenant of the tokens it decodes.
     */
    public function testForeignDirectoryIsStillRefusedOnTheNextRequestOfAWorker(): void
    {
        $this->boot();

        foreach (['first', 'second'] as $attempt) {
            $this->signIn('microsoft', ['email' => self::EMAIL]);

            self::assertResponseRedirects('/login', message: $attempt);
            self::assertSame('oauthEmailNotVerified', $this->oauthError(), $attempt);
        }
    }

    public function testRejectedTokenDoesNotPinItsTenant(): void
    {
        $this->boot();

        $this->signIn('microsoft', ['email' => self::EMAIL, 'iss' => 'https://issuer.example/']);
        self::assertResponseStatusCodeSame(500);

        $this->signIn('microsoft', ['email' => self::EMAIL]);
        self::assertSame('oauthEmailNotVerified', $this->oauthError());
    }

    public function testVisitorReturnsToTheRequestedPage(): void
    {
        $this->boot();
        $this->client->request('GET', '/admin/page');

        $this->signIn('google', ['email' => self::EMAIL, 'email_verified' => true]);

        self::assertResponseRedirects('http://localhost/admin/page');
    }

    public function testAccountWithATemporaryPasswordMustReplaceIt(): void
    {
        $this->boot();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->find(User::class, $this->userId)?->requirePasswordChange();
        $em->flush();

        $this->signIn('google', ['email' => self::EMAIL, 'email_verified' => true]);

        self::assertResponseRedirects('/login/change-password');
    }

    /** @param array<string, string> $query */
    #[DataProvider('brokenCallbacks')]
    public function testCallbackWithoutAValidExchangeReturnsToLogin(array $query): void
    {
        $this->boot();
        $this->fakeHttp('google', ['email' => self::EMAIL, 'email_verified' => true]);
        $this->client->request('GET', '/login/oauth/google');

        $this->client->request('GET', '/login/oauth/google/check', $query);

        self::assertResponseRedirects('/login');
        self::assertNotNull($this->oauthError());
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function brokenCallbacks(): iterable
    {
        yield 'forged state' => [['code' => 'code', 'state' => 'forged']];
        yield 'consent refused' => [['error' => 'access_denied']];
    }

    #[DataProvider('sharedTenants')]
    public function testSharedTenantIsNotPinned(string $tenant): void
    {
        $this->boot($tenant);

        // Microsoft issues these tokens under the very issuer the shared tenant advertises.
        $this->signIn('microsoft', ['email' => self::EMAIL, 'tid' => $tenant]);

        self::assertSame('oauthEmailNotVerified', $this->oauthError());
    }

    /** @return iterable<string, array{string}> */
    public static function sharedTenants(): iterable
    {
        yield 'organizations' => ['organizations'];
        yield 'consumers' => ['consumers'];
    }

    public function testAccountOutsideTheHostedDomainIsRefused(): void
    {
        $this->setEnv('OAUTH_GOOGLE_HOSTED_DOMAIN', 'example.tld');
        $this->boot();

        $this->signIn('google', ['email' => self::EMAIL, 'email_verified' => true]);

        self::assertResponseRedirects('/login');
        self::assertSame('oauthUserNotFound', $this->oauthError());
    }

    private function boot(string $tenant = 'common'): void
    {
        $this->setEnv('OAUTH_MICROSOFT_CLIENT_ID', 'app');
        $this->setEnv('OAUTH_MICROSOFT_TENANT', $tenant);

        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->registerPackagelessClients();

        /** @var class-string<User> $userClass */
        $userClass = self::getContainer()->getParameter('pw.entity_user');
        $user = new $userClass();
        $user->email = self::EMAIL;
        $user->setRoles([User::ROLE_SUPER_ADMIN]);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($user);
        $em->flush();
        $this->userId = (int) $user->id;
    }

    /**
     * The dev-app configures Google and Microsoft. GitHub has its client class in the bundle, but
     * its provider package is not installed: the generic one answers for it, and for any other.
     */
    private function registerPackagelessClients(): void
    {
        $stack = self::getContainer()->get(RequestStack::class);
        $registry = self::getContainer()->get(ClientRegistry::class);
        $clients = new Container();
        $clients->set('google', $registry->getClient('google'));
        $clients->set('microsoft', $registry->getClient('microsoft'));
        $clients->set('github', new GithubClient(new GenericProvider([
            'urlAuthorize' => 'https://github.com/login/oauth/authorize',
            'urlAccessToken' => 'https://github.com/login/oauth/access_token',
            'urlResourceOwnerDetails' => 'https://api.github.com/user',
        ]), $stack));
        $clients->set('other', new OAuth2Client(new GenericProvider([
            'urlAuthorize' => 'https://idp.example/authorize',
            'urlAccessToken' => 'https://idp.example/token',
            'urlResourceOwnerDetails' => 'https://idp.example/userinfo',
        ]), $stack));

        new ReflectionProperty(ClientRegistry::class, 'container')->setValue($registry, $clients);
        new ReflectionProperty(ClientRegistry::class, 'serviceMap')->setValue($registry, [
            'google' => 'google', 'microsoft' => 'microsoft', 'github' => 'github', 'other' => 'other',
        ]);
    }

    /** @param array<mixed> $claims */
    private function signIn(string $provider, array $claims): void
    {
        $this->fakeHttp($provider, $claims);

        $this->client->request('GET', '/login/oauth/'.$provider);
        parse_str((string) parse_url((string) $this->client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $query);

        $this->client->request('GET', '/login/oauth/'.$provider.'/check', ['code' => 'code', 'state' => $query['state'] ?? '']);
    }

    private function oauthError(): mixed
    {
        return $this->client->getRequest()->getSession()->get('oauth_error');
    }

    /** @param array<mixed> $claims */
    private function fakeHttp(string $provider, array $claims): void
    {
        $respond = static function (RequestInterface $request) use ($claims): Response {
            $url = (string) $request->getUri();
            $body = match (true) {
                str_starts_with($url, 'https://login.microsoftonline.com/') => self::microsoftResponse($request, $claims),
                \in_array($url, [
                    'https://oauth2.googleapis.com/token',
                    'https://github.com/login/oauth/access_token',
                    'https://idp.example/token',
                ], true) => ['access_token' => 'token'],
                \in_array($url, [
                    'https://openidconnect.googleapis.com/v1/userinfo',
                    'https://api.github.com/user/emails',
                    'https://idp.example/userinfo',
                ], true) => $claims,
                default => throw new RuntimeException('Unexpected request to '.$url),
            };

            return new Response(200, ['Content-Type' => 'application/json'], json_encode($body, \JSON_THROW_ON_ERROR));
        };

        self::getContainer()->get(ClientRegistry::class)->getClient($provider)->getOAuth2Provider()
            ->setHttpClient(new Client(['handler' => new MockHandler(array_fill(0, 10, $respond))]));
    }

    /**
     * @param array<mixed> $claims
     *
     * @return array<string, mixed>
     */
    private static function microsoftResponse(RequestInterface $request, array $claims): array
    {
        /** @var OpenSSLAsymmetricKey|null $key */
        static $key = null;
        $key ??= openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
        self::assertInstanceOf(OpenSSLAsymmetricKey::class, $key);

        $path = $request->getUri()->getPath();
        $tenant = explode('/', $path)[1];
        $base = 'https://login.microsoftonline.com/';

        if (str_ends_with($path, '/openid-configuration')) {
            return [
                'authorization_endpoint' => $base.$tenant.'/oauth2/v2.0/authorize',
                'token_endpoint' => $base.$tenant.'/oauth2/v2.0/token',
                'jwks_uri' => $base.$tenant.'/discovery/v2.0/keys',
                'issuer' => $base.('common' === $tenant ? '{tenantid}' : $tenant).'/v2.0',
            ];
        }

        if (str_ends_with($path, '/keys')) {
            /** @var array{rsa: array{n: string, e: string}} $details */
            $details = openssl_pkey_get_details($key);

            return ['keys' => [[
                'kid' => 'key', 'kty' => 'RSA',
                'n' => JWT::urlsafeB64Encode($details['rsa']['n']),
                'e' => JWT::urlsafeB64Encode($details['rsa']['e']),
            ]]];
        }

        $tid = $claims['tid'] ?? self::FOREIGN_TENANT;
        self::assertIsString($tid);

        return ['access_token' => 'token', 'id_token' => JWT::encode($claims + [
            'aud' => 'app', 'iss' => $base.$tid.'/v2.0', 'tid' => $tid, 'ver' => '2.0',
            'nbf' => time() - 5, 'exp' => time() + 600,
        ], $key, 'RS256', 'key')];
    }

    private function setEnv(string $name, string $value): void
    {
        $_ENV[$name] = $value;
        $this->env[] = $name;
    }
}
