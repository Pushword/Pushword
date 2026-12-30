<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Controller;

use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Entity\LoginToken;
use Pushword\Core\Entity\User;
use Pushword\Core\Repository\LoginTokenRepository;
use Pushword\Core\Repository\UserRepository;
use Pushword\Core\Site\SiteRegistry;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[Group('integration')]
final class UserControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testLoginPageShowsEmailStep(): void
    {
        $this->client->request(Request::METHOD_GET, '/login');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="email"]');
    }

    #[DataProvider('authPages')]
    public function testLoginActionWearsTheSitePrimaryColor(string $path): void
    {
        self::getContainer()->get(SiteRegistry::class)->get('localhost.dev')
            ->setCustomProperty('css_var:color_primary', '#92400e');

        $this->client->request(Request::METHOD_GET, $path);

        self::assertSelectorExists('button.pw-auth-action');
        self::assertStringContainsString('--pw-auth-action: var(--primary);', (string) $this->client->getResponse()->getContent());
    }

    /** @return iterable<string, array{string}> */
    public static function authPages(): iterable
    {
        yield 'login' => ['/login'];
        yield 'forgot password' => ['/login/forgot-password'];
    }

    /** The default --primary is too light behind the button's white text. */
    public function testWithoutAPrimaryColorTheLoginActionKeepsAnAccessibleBlue(): void
    {
        $this->client->request(Request::METHOD_GET, '/login');

        self::assertStringContainsString('--pw-auth-action: oklch(50% 0.134 242.749);', (string) $this->client->getResponse()->getContent());
    }

    public function testHttpBasicCannotBypassTheLoginForm(): void
    {
        $credentials = base64_encode('admin@example.tld:mySecr3tpAssword');
        $this->client->request(Request::METHOD_GET, '/admin', server: [
            'HTTP_AUTHORIZATION' => 'Basic '.$credentials,
        ]);

        self::assertResponseRedirects('http://localhost/login');
        self::assertFalse($this->client->getResponse()->headers->has('WWW-Authenticate'));
    }

    public function testCheckEmailWithUnknownUser(): void
    {
        $this->client->request(Request::METHOD_GET, '/login');
        $crawler = $this->client->getCrawler();
        $form = $crawler->filter('form')->form();
        $form['email'] = 'unknown-user@example.tld';
        $this->client->submit($form);

        self::assertResponseRedirects('/login?step=password');
        $this->client->followRedirect();
        self::assertSelectorExists('input[name="password"][type="password"]');
    }

    public function testCheckEmailWithUserHavingPassword(): void
    {
        $user = $this->createTestUser('password-user@example.tld', 'testPassword123');

        $this->client->request(Request::METHOD_GET, '/login');
        $crawler = $this->client->getCrawler();
        $form = $crawler->filter('form')->form();
        $form['email'] = 'password-user@example.tld';
        $this->client->submit($form);

        self::assertResponseRedirects('/login?step=password');
        $this->client->followRedirect();

        self::assertSelectorExists('input[name="password"][type="password"]');
        self::assertSelectorExists('[data-password-toggle][aria-controls="inputPassword"]');
        self::assertCount(2, self::getContainer()->get(LoginTokenRepository::class)->findBy(['user' => $user]));
    }

    public function testCheckEmailWithUserWithoutPassword(): void
    {
        $user = $this->createTestUser('no-password-user@example.tld', null);

        $this->client->request(Request::METHOD_GET, '/login');
        $crawler = $this->client->getCrawler();
        $form = $crawler->filter('form')->form();
        $form['email'] = 'no-password-user@example.tld';
        $this->client->submit($form);

        self::assertResponseRedirects('/login?step=password');
        $this->client->followRedirect();
        self::assertSelectorExists('input[name="password"][type="password"]');
        self::assertCount(2, self::getContainer()->get(LoginTokenRepository::class)->findBy(['user' => $user]));
    }

    public function testEmailStepIsRateLimitedPerAddress(): void
    {
        $server = ['REMOTE_ADDR' => '192.0.2.42'];

        for ($attempt = 1; $attempt <= 6; ++$attempt) {
            $crawler = $this->client->request(Request::METHOD_GET, '/login', server: $server);
            $form = $crawler->filter('form')->form();
            $form['email'] = 'rate-limited@example.tld';
            $this->client->submit($form, serverParameters: $server);

            self::assertSame(
                6 === $attempt ? Response::HTTP_TOO_MANY_REQUESTS : Response::HTTP_FOUND,
                $this->client->getResponse()->getStatusCode(),
            );
        }
    }

    public function testEmailStepCountsAnIpv6NetworkAsOneClient(): void
    {
        self::getContainer()->get('limiter.login_email')->create('2001:db8:7:2::')->consume(20);
        $server = ['REMOTE_ADDR' => '2001:db8:7:2::5'];

        $crawler = $this->client->request(Request::METHOD_GET, '/login', server: $server);
        $form = $crawler->filter('form')->form();
        $form['email'] = 'ipv6-network@example.tld';
        $this->client->submit($form, serverParameters: $server);

        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $this->client->getResponse()->getStatusCode());
    }

    public function testMagicLoginWithInvalidToken(): void
    {
        $this->client->request(Request::METHOD_GET, '/login/magic/invalid-token');

        self::assertResponseRedirects('/login');
    }

    public function testIncorrectPasswordKeepsTheEmailAndPasswordStep(): void
    {
        $email = 'password-retry@example.tld';
        $this->createTestUser($email, 'correctPassword123');
        $crawler = $this->client->request('GET', '/login');
        $form = $crawler->filter('form')->form();
        $form['email'] = $email;
        $this->client->submit($form);
        $crawler = $this->client->followRedirect();
        $form = $crawler->filter('form')->form();
        $form['password'] = 'incorrectPassword';
        $this->client->submit($form);

        self::assertResponseRedirects('/login?step=password');
        $this->client->followRedirect();
        self::assertSelectorExists('input[name="email"][readonly][value="'.$email.'"]');
        self::assertSelectorExists('#inputPassword[aria-invalid="true"][aria-describedby="login-auth-error"]');
        self::assertSelectorExists('#login-auth-error[role="alert"]');
        self::assertSelectorNotExists('input[name="password"][value]');
    }

    public function testPasswordStepIsThrottledPerNetworkAndAccount(): void
    {
        $email = 'password-throttled@example.tld';
        $this->createTestUser($email, 'correctPassword123');
        $server = ['REMOTE_ADDR' => '2001:db8:7:3::1'];
        $crawler = $this->client->request(Request::METHOD_GET, '/login', server: $server);
        $form = $crawler->filter('form')->form();
        $form['email'] = $email;
        $this->client->submit($form, serverParameters: $server);
        $crawler = $this->client->followRedirect();

        for ($attempt = 1; $attempt <= 6; ++$attempt) {
            // Each attempt comes from another address of the same /64
            $server = ['REMOTE_ADDR' => '2001:db8:7:3::'.$attempt];
            $form = $crawler->filter('form')->form();
            $form['password'] = 'incorrectPassword';
            $this->client->submit($form, serverParameters: $server);
            $crawler = $this->client->followRedirect();
            self::assertSelectorTextContains(
                '#login-auth-error',
                6 === $attempt ? 'Too many failed login attempts' : 'Invalid credentials',
            );
        }
    }

    public function testEmailCsrfErrorHasAnExistingAccessibleDescription(): void
    {
        $this->client->request('POST', '/login/check-email', ['email' => 'someone@example.tld', '_csrf_token' => 'invalid']);
        $this->client->followRedirect();
        self::assertSelectorExists('#login-error[role="alert"]');
        self::assertSelectorExists('#inputEmail[aria-invalid="true"][aria-describedby="login-error"]');
    }

    public function testMagicLoginWithValidToken(): void
    {
        $user = $this->createTestUser('magic-login-user@example.tld', null);
        $plainToken = bin2hex(random_bytes(32));
        $this->createLoginToken($user, $plainToken, LoginToken::TYPE_LOGIN);

        $urlToken = base64_encode($user->id.':'.$plainToken);
        $crawler = $this->client->request(Request::METHOD_GET, '/login/magic/'.$urlToken);
        $this->client->submit($crawler->filter('form[data-magic-login]')->form());

        // Should redirect to admin after successful login
        self::assertResponseRedirects();
    }

    public function testSetPasswordPageWithValidToken(): void
    {
        $user = $this->createTestUser('set-password-user@example.tld', null);
        $plainToken = bin2hex(random_bytes(32));
        $this->createLoginToken($user, $plainToken, LoginToken::TYPE_SET_PASSWORD);

        $urlToken = base64_encode($user->id.':'.$plainToken);
        $this->client->request(Request::METHOD_GET, '/login/set-password/'.$urlToken);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="password"][type="password"]');
        self::assertSelectorExists('input[name="password_confirm"][type="password"]');
        self::assertSelectorCount(2, '[data-password-toggle]');
        self::assertSelectorExists('button.pw-auth-action');
    }

    public function testSetPasswordWithMismatchedPasswords(): void
    {
        $user = $this->createTestUser('mismatch-user@example.tld', null);
        $plainToken = bin2hex(random_bytes(32));
        $this->createLoginToken($user, $plainToken, LoginToken::TYPE_SET_PASSWORD);

        $urlToken = base64_encode($user->id.':'.$plainToken);
        $this->client->request(Request::METHOD_GET, '/login/set-password/'.$urlToken);

        $crawler = $this->client->getCrawler();
        $form = $crawler->filter('form')->form();
        $form['password'] = 'password123';
        $form['password_confirm'] = 'different456';
        $this->client->submit($form);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.bg-red-50');
    }

    public function testSetPasswordWithTooShortPassword(): void
    {
        $user = $this->createTestUser('short-password-user@example.tld', null);
        $plainToken = bin2hex(random_bytes(32));
        $this->createLoginToken($user, $plainToken, LoginToken::TYPE_SET_PASSWORD);

        $urlToken = base64_encode($user->id.':'.$plainToken);
        $this->client->request(Request::METHOD_GET, '/login/set-password/'.$urlToken);

        $crawler = $this->client->getCrawler();
        $form = $crawler->filter('form')->form();
        $form['password'] = 'short';
        $form['password_confirm'] = 'short';
        $this->client->submit($form);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.bg-red-50');
    }

    public function testSetPasswordSuccessfully(): void
    {
        $user = $this->createTestUser('success-user@example.tld', null);
        $plainToken = bin2hex(random_bytes(32));
        $this->createLoginToken($user, $plainToken, LoginToken::TYPE_SET_PASSWORD);

        $urlToken = base64_encode($user->id.':'.$plainToken);
        $this->client->request(Request::METHOD_GET, '/login/set-password/'.$urlToken);

        $crawler = $this->client->getCrawler();
        $form = $crawler->filter('form')->form();
        $form['password'] = 'newPassword123';
        $form['password_confirm'] = 'newPassword123';
        $this->client->submit($form);

        self::assertResponseRedirects();
    }

    public function testForgotPasswordPageReturnsForm(): void
    {
        $this->client->request(Request::METHOD_GET, '/login/forgot-password');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="email"]');
    }

    public function testForgotPasswordSubmitWithUnknownEmail(): void
    {
        $this->client->request(Request::METHOD_GET, '/login/forgot-password');

        $crawler = $this->client->getCrawler();
        $form = $crawler->filter('form')->form();
        $form['email'] = 'nonexistent@example.tld';
        $this->client->submit($form);

        // Should still show success (prevent email enumeration)
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.bg-green-100');
    }

    public function testForgotPasswordSubmitWithKnownEmail(): void
    {
        $this->createTestUser('forgot-pw-user@example.tld', 'somePassword');

        $this->client->request(Request::METHOD_GET, '/login/forgot-password');

        $crawler = $this->client->getCrawler();
        $form = $crawler->filter('form')->form();
        $form['email'] = 'forgot-pw-user@example.tld';
        $this->client->submit($form);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.bg-green-100');
    }

    public function testSetPasswordAcceptsPasswordResetToken(): void
    {
        $user = $this->createTestUser('reset-token-user@example.tld', 'oldPassword');
        $plainToken = bin2hex(random_bytes(32));
        $this->createLoginToken($user, $plainToken, LoginToken::TYPE_PASSWORD_RESET);

        $urlToken = base64_encode($user->id.':'.$plainToken);
        $this->client->request(Request::METHOD_GET, '/login/set-password/'.$urlToken);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="password"]');
    }

    public function testLoginPageShowsForgotLinkWhenEnabled(): void
    {
        $this->createTestUser('forgot-link-user@example.tld', 'testPassword');

        $this->client->request(Request::METHOD_GET, '/login');
        $crawler = $this->client->getCrawler();
        $form = $crawler->filter('form')->form();
        $form['email'] = 'forgot-link-user@example.tld';
        $this->client->submit($form);

        $this->client->followRedirect();
        self::assertSelectorExists('a[href="/login/forgot-password"]');
    }

    public function testFullPasswordResetFlow(): void
    {
        $user = $this->createTestUser('full-reset-flow@example.tld', 'oldPassword123');

        // Step 1: Visit forgot password page
        $this->client->request(Request::METHOD_GET, '/login/forgot-password');
        self::assertResponseIsSuccessful();

        // Step 2: Submit email
        $crawler = $this->client->getCrawler();
        $form = $crawler->filter('form')->form();
        $form['email'] = 'full-reset-flow@example.tld';
        $this->client->submit($form);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.bg-green-100');

        // Step 3: Re-fetch user (previous entity manager was reset by the client)
        /** @var UserRepository $userRepo */
        $userRepo = self::getContainer()->get(UserRepository::class);
        $user = $userRepo->findOneBy(['email' => 'full-reset-flow@example.tld']);
        self::assertInstanceOf(User::class, $user);

        // Create a token we know the plain value of for the flow test
        $plainToken = bin2hex(random_bytes(32));
        $this->createLoginToken($user, $plainToken, LoginToken::TYPE_PASSWORD_RESET);

        // Step 4: Visit set-password page with the token
        $urlToken = base64_encode($user->id.':'.$plainToken);
        $this->client->request(Request::METHOD_GET, '/login/set-password/'.$urlToken);
        self::assertResponseIsSuccessful();

        // Step 5: Submit new password
        $crawler = $this->client->getCrawler();
        $form = $crawler->filter('form')->form();
        $form['password'] = 'newSecurePassword123';
        $form['password_confirm'] = 'newSecurePassword123';
        $this->client->submit($form);

        // Step 6: Should redirect (authenticated)
        self::assertResponseRedirects();
    }

    public function testLoginRedirectsWhenAlreadyLoggedIn(): void
    {
        $user = $this->createTestUser('logged-in-user@example.tld', 'testPassword');
        $this->client->loginUser($user);

        $this->client->request(Request::METHOD_GET, '/login');

        self::assertResponseRedirects();
    }

    /**
     * Clear-Site-Data: "cache" makes Chrome scan its whole disk cache before it follows the
     * redirect, over ten seconds on a large one. Private pages are sent with no-store, so
     * nothing is left there for the Back button to show.
     */
    public function testLogoutEndsTheSessionWithoutClearingTheBrowserCache(): void
    {
        $this->client->loginUser($this->createTestUser('logout-user@example.tld', 'testPassword'));
        $this->client->request(Request::METHOD_GET, '/admin/page');
        self::assertResponseIsSuccessful();
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));

        $this->client->request(Request::METHOD_GET, '/logout');

        self::assertResponseRedirects();
        self::assertFalse($this->client->getResponse()->headers->has('Clear-Site-Data'));
        $this->client->request(Request::METHOD_GET, '/admin/page');
        self::assertResponseRedirects('http://localhost/login');
    }

    public function testUncheckedRememberMeDoesNotCreatePersistentCookie(): void
    {
        $email = 'no-remember-me@example.tld';
        $this->createTestUser($email, 'testPassword123');

        $crawler = $this->client->request(Request::METHOD_GET, '/login');
        $form = $crawler->filter('form')->form();
        $form['email'] = $email;
        $this->client->submit($form);

        $crawler = $this->client->followRedirect();
        $form = $crawler->filter('form')->form();
        $form['email'] = $email;
        $form['password'] = 'testPassword123';
        $rememberMe = $form['_remember_me'];
        self::assertInstanceOf(ChoiceFormField::class, $rememberMe);
        $rememberMe->untick();
        $this->client->submit($form);

        self::assertResponseRedirects();
        self::assertNull($this->client->getCookieJar()->get('REMEMBERME'));
        $session = $this->client->getCookieJar()->get('MOCKSESSID');
        self::assertNotNull($session);
        self::assertNull($session->getExpiresTime());
    }

    public function testTemporaryPasswordMustBeChangedBeforeAdminAccess(): void
    {
        $user = $this->createTestUser('temporary-login@example.tld', 'temporarySecret123');
        $user->requirePasswordChange();
        self::getContainer()->get('doctrine.orm.entity_manager')->flush();
        $this->client->loginUser($user);

        $this->client->request(Request::METHOD_GET, '/admin');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $crawler = $this->client->request(Request::METHOD_GET, '/login/change-password');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="_csrf_token"]');

        $form = $crawler->filter('form')->form();
        $form['password'] = 'replacementSecret123';
        $form['password_confirm'] = 'replacementSecret123';
        $this->client->submit($form);

        self::assertResponseRedirects();

        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'temporary-login@example.tld']);
        self::assertInstanceOf(User::class, $user);
        self::assertFalse($user->requiresPasswordChange());
    }

    private function createTestUser(string $email, ?string $password): User
    {
        /** @var UserRepository $userRepo */
        $userRepo = self::getContainer()->get(UserRepository::class);

        // Check if user already exists
        $existingUser = $userRepo->findOneBy(['email' => $email]);
        if ($existingUser instanceof User) {
            return $existingUser;
        }

        /** @var EntityManager $em */
        $em = self::getContainer()->get('doctrine.orm.entity_manager');

        /** @var class-string<User> $userClass */
        $userClass = self::getContainer()->getParameter('pw.entity_user');
        $user = new $userClass();
        $user->email = $email;
        $user->setRoles([User::ROLE_SUPER_ADMIN]);

        if (null !== $password) {
            $user->setPlainPassword($password);
        }

        $em->persist($user);
        $em->flush();

        return $user;
    }

    private function createLoginToken(User $user, string $plainToken, string $type): LoginToken
    {
        /** @var EntityManager $em */
        $em = self::getContainer()->get('doctrine.orm.entity_manager');

        $token = new LoginToken($user, $type);
        $token->setToken($plainToken);

        $em->persist($token);
        $em->flush();

        return $token;
    }
}
