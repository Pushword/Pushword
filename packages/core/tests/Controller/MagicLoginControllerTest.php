<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Controller;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Entity\LoginToken;
use Pushword\Core\Entity\User;
use Pushword\Core\Repository\LoginTokenRepository;
use Pushword\Core\Security\MagicLinkAuthenticator;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\CookieJar;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

#[Group('integration')]
final class MagicLoginControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use MailerAssertionsTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private LoginToken $token;

    private string $url;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();

        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        self::getContainer()->get('limiter.login_email')->create('127.0.0.1')->reset();
        /** @var class-string<User> $userClass */
        $userClass = self::getContainer()->getParameter('pw.entity_user');
        $user = new $userClass();
        $user->email = 'magic-scanner-'.bin2hex(random_bytes(8)).'@example.tld';
        $user->setRoles([User::ROLE_SUPER_ADMIN]);

        $raw = bin2hex(random_bytes(32));
        $this->token = new LoginToken($user)->setToken($raw);
        $this->em->persist($user);
        $this->em->persist($this->token);
        $this->em->flush();

        $this->url = '/login/magic/'.base64_encode($user->id.':'.$raw);
    }

    protected function tearDown(): void
    {
        $user = $this->em->find($this->token->user::class, $this->token->user->id);
        if ($user instanceof User) {
            $this->em->remove($user);
            $this->em->flush();
        }

        parent::tearDown();
    }

    public function testHeadAndRepeatedGetsNeverConsumeAuthenticateOrSendCodes(): void
    {
        $this->client->request('HEAD', $this->url);
        self::assertFalse($this->reload()->used);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $this->client->getCookieJar()->all());

        for ($i = 0; $i < 2; ++$i) {
            $this->client->request('GET', $this->url);
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
            self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
            self::assertSelectorExists('form[data-magic-login]');
            self::assertEmailCount(0);
            self::assertFalse($this->reload()->used);
            self::assertNull($this->token->loginCodeHash);
        }

        $this->client->request('GET', '/_pushword/auth-check');
        self::assertResponseStatusCodeSame(401);
    }

    public function testPostNeedsCsrfBeforeConsumingEitherCredential(): void
    {
        foreach (['connect', 'request_code', 'verify_code'] as $action) {
            $this->client->request('POST', $this->url, ['action' => $action, 'code' => '01234567']);
            self::assertResponseIsSuccessful();
            self::assertFalse($this->reload()->used);
            self::assertSame(0, $this->token->loginCodeAttempts);
            self::assertNull($this->token->loginCodeHash);
            self::assertEmailCount(0);
        }
    }

    public function testTheLinkSignsInFromAnotherBrowserAndIsSingleUse(): void
    {
        $this->client->request('GET', '/login');
        $this->client->getCookieJar()->clear();
        $this->connect();
        self::assertTrue($this->reload()->used);
        $this->client->request('GET', '/_pushword/auth-check');
        self::assertResponseStatusCodeSame(204);

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $this->url);
        self::assertSelectorNotExists('[data-magic-login]');
        self::assertSelectorExists('button[value="request_code"]');
        self::assertEmailCount(0);
        $this->client->request('GET', '/_pushword/auth-check');
        self::assertResponseStatusCodeSame(401);
    }

    public function testMagicSessionExpiresAfterOneHundredDays(): void
    {
        $clock = self::mockTime();
        $expiresAt = $clock->now()->getTimestamp() + 8_640_000;

        $this->connect();
        $cookie = $this->client->getCookieJar()->get('MOCKSESSID');
        self::assertNotNull($cookie);
        self::assertSame($expiresAt, (int) $cookie->getExpiresTime());
        $sessionOptions = self::getContainer()->getParameter('session.storage.options');
        self::assertSame(8_640_000, $sessionOptions['gc_maxlifetime']);
        $cookies = clone $this->client->getCookieJar();

        $clock->sleep(8_639_999);
        $this->client->request('GET', '/_pushword/auth-check');
        self::assertResponseStatusCodeSame(204);

        $clock->sleep(1);
        // BrowserKit still sends the cookie since only the application clock advanced.
        $this->client->request('GET', '/_pushword/auth-check');
        self::assertResponseRedirects('/login');
        $this->useCookies($cookies);
        $this->client->request('GET', '/_pushword/auth-check');
        self::assertResponseStatusCodeSame(401);
    }

    public function testAnExistingMagicSessionWithoutAnExpiryRemainsValid(): void
    {
        $this->markUsed();
        $this->client->loginUser($this->token->user, 'main', [
            MagicLinkAuthenticator::TOKEN_ID => $this->token->id,
            MagicLinkAuthenticator::TOKEN_VERSION => $this->token->sessionVersion,
            MagicLinkAuthenticator::TOKEN_CONTEXT => 'main',
        ]);

        $this->client->request('GET', '/_pushword/auth-check');
        self::assertResponseStatusCodeSame(204);
    }

    public function testASignedInReaderDoesNotNeedOrReceiveACode(): void
    {
        $this->connect();
        $this->client->request('GET', $this->url);
        self::assertResponseRedirects('/admin/dashboard');
        self::assertEmailCount(0);
    }

    public function testCodeIsSentOnlyOnRequestAndRecoversInAnotherSession(): void
    {
        $clock = self::mockTime();
        $this->markUsed();
        $code = $this->requestCode();
        self::assertNotSame($code, $this->reload()->loginCodeHash);
        self::assertTrue(password_verify($code, (string) $this->token->loginCodeHash));
        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', $this->url);
        self::assertEmailCount(0);
        $this->submitCode($crawler, $code);
        self::assertResponseRedirects();
        self::assertNull($this->reload()->loginCodeHash);
        $cookie = $this->client->getCookieJar()->get('MOCKSESSID');
        self::assertNotNull($cookie);
        self::assertSame($clock->now()->getTimestamp() + 8_640_000, (int) $cookie->getExpiresTime());

        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', $this->url);
        $this->client->request('POST', $this->url, [
            '_csrf_token' => $crawler->filter('input[name="_csrf_token"]')->attr('value'),
            'action' => 'verify_code', 'code' => $code,
        ]);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[role="alert"]');
        $this->client->request('GET', '/_pushword/auth-check');
        self::assertResponseStatusCodeSame(401);
    }

    public function testExpiredLinkStartsAFreshCodeChallenge(): void
    {
        $this->token->expiresAt = new DateTimeImmutable('-1 minute');
        $this->em->flush();
        $code = $this->requestCode();
        self::assertGreaterThan(new DateTimeImmutable('+9 minutes'), $this->reload()->loginCodeExpiresAt);
        $this->submitCode($this->client->getCrawler(), $code);
        self::assertResponseRedirects();
    }

    public function testAnExpiredCodeCannotAuthenticate(): void
    {
        $this->markUsed();
        $code = $this->requestCode();
        $csrf = $this->client->getCrawler()->filter('input[name="_csrf_token"]')->attr('value');
        $this->reload()->loginCodeExpiresAt = new DateTimeImmutable('-1 second');
        $this->em->flush();
        $this->client->request('POST', $this->url, ['action' => 'verify_code', 'code' => $code, '_csrf_token' => $csrf]);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->reload()->sessionVersion);
        self::assertSelectorExists('#magic-login-error[role="alert"]');
        self::assertSelectorNotExists('#loginCode');
    }

    public function testFiveWrongAttemptsCannotBeResetByChangingBrowser(): void
    {
        $this->markUsed();
        $code = $this->requestCode();
        $wrong = '00000000' === $code ? '11111111' : '00000000';
        for ($i = 0; $i < LoginToken::CODE_MAX_ATTEMPTS; ++$i) {
            $this->client->getCookieJar()->clear();
            $crawler = $this->client->request('GET', $this->url);
            $this->submitCode($crawler, $wrong);
            self::assertResponseIsSuccessful();
            self::assertSame($i + 1, $this->reload()->loginCodeAttempts);
        }

        $csrf = $this->client->getCrawler()->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', $this->url, ['action' => 'verify_code', 'code' => $code, '_csrf_token' => $csrf]);
        self::assertSame(0, $this->reload()->sessionVersion);
        self::assertSame(5, $this->token->loginCodeAttempts);
        self::assertSelectorExists('#magic-login-error[role="alert"]');
        self::assertSelectorNotExists('#loginCode');
    }

    public function testAFailedCsrfCheckDoesNotSpendACodeAttempt(): void
    {
        $this->markUsed();
        $code = $this->requestCode();
        $this->client->request('POST', $this->url, ['action' => 'verify_code', 'code' => $code, '_csrf_token' => 'invalid']);
        self::assertSame(0, $this->reload()->loginCodeAttempts);
        self::assertTrue($this->token->hasLoginCode());
        self::assertSelectorNotExists('input[aria-invalid="true"]');
        self::assertSelectorExists('#magic-login-error[role="alert"]');
    }

    public function testCodeValidationIsAssociatedWithTheField(): void
    {
        $this->markUsed();
        $code = $this->requestCode();
        $wrong = '00000000' === $code ? '11111111' : '00000000';
        $this->submitCode($this->client->getCrawler(), $wrong);
        self::assertSelectorExists('#magic-login-code-error[role="alert"]');
        self::assertSelectorExists('#loginCode[aria-invalid="true"][aria-describedby="magic-login-code-help magic-login-code-error"]');
        self::assertSelectorNotExists('#magic-login-error');
    }

    public function testResendingTooSoonKeepsTheExistingCode(): void
    {
        $this->markUsed();
        $code = $this->requestCode();
        $this->client->submit($this->client->getCrawler()->filter('button[value="request_code"]')->form());
        self::assertEmailCount(0);
        self::assertSelectorNotExists('[role="alert"], input[aria-invalid="true"]');
        self::assertSelectorExists('[data-magic-resend-status]');
        self::assertTrue(password_verify($code, (string) $this->reload()->loginCodeHash));
    }

    public function testCodeRequestsUseTheAccountLimitAcrossSessions(): void
    {
        $this->markUsed();
        self::getContainer()->get('limiter.login_address')->create(hash('sha256', $this->token->user->email))->consume(5);
        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', $this->url);
        $this->client->submit($crawler->filter('button[value="request_code"]')->form());
        self::assertResponseStatusCodeSame(429);
        self::assertEmailCount(0);
        self::assertNull($this->reload()->loginCodeHash);
    }

    public function testRateLimitedResendKeepsTheCodeUsableWithoutAFieldError(): void
    {
        $this->markUsed();
        $code = $this->requestCode();
        $this->reload()->loginCodeExpiresAt = new DateTimeImmutable('+8 minutes');
        $this->em->flush();
        self::getContainer()->get('limiter.login_address')->create(hash('sha256', $this->token->user->email))->consume(4);
        $crawler = $this->client->request('GET', $this->url);
        $this->client->submit($crawler->filter('button[value="request_code"]')->form());

        self::assertResponseStatusCodeSame(429);
        self::assertEmailCount(0);
        self::assertSelectorExists('#magic-login-error[role="alert"]');
        self::assertSelectorExists('#loginCode');
        self::assertSelectorNotExists('#loginCode[aria-invalid="true"], #magic-login-code-error');
        $this->submitCode($this->client->getCrawler(), $code);
        self::assertResponseRedirects();
    }

    public function testCodeRequestsCountAnIpv6NetworkAsOneClient(): void
    {
        $this->markUsed();
        self::getContainer()->get('limiter.login_email')->create('2001:db8:7:1::')->consume(20);
        $this->client->setServerParameter('REMOTE_ADDR', '2001:db8:7:1::99');
        $crawler = $this->client->request('GET', $this->url);
        $this->client->submit($crawler->filter('button[value="request_code"]')->form());
        self::assertResponseStatusCodeSame(429);
        self::assertEmailCount(0);
    }

    public function testCodeRequestsAlsoUseTheIpLimit(): void
    {
        $this->markUsed();
        self::getContainer()->get('limiter.login_email')->create('127.0.0.1')->consume(20);
        $crawler = $this->client->request('GET', $this->url);
        $this->client->submit($crawler->filter('button[value="request_code"]')->form());
        self::assertResponseStatusCodeSame(429);
        self::assertEmailCount(0);
        self::assertNull($this->reload()->loginCodeHash);
    }

    public function testTheRecoveryEmailUsesTheAccountLocale(): void
    {
        $this->token->user->locale = 'fr';
        $this->em->flush();
        $this->markUsed();
        $this->requestCode();
        $mail = self::getMailerMessage();
        self::assertInstanceOf(TemplatedEmail::class, $mail);
        self::assertStringStartsWith('Votre code de connexion', (string) $mail->getSubject());
        self::assertStringContainsString('Saisissez ce code', (string) $mail->getHtmlBody());
    }

    public function testRecoveryRevokesTheScannerSessionButPreservesOtherLogins(): void
    {
        $raw = bin2hex(random_bytes(32));
        $otherToken = new LoginToken($this->token->user)->setToken($raw);
        $this->em->persist($otherToken);
        $this->em->flush();

        $otherUrl = '/login/magic/'.base64_encode($this->token->user->id.':'.$raw);
        $this->client->loginUser($this->token->user);
        $otherLogin = clone $this->client->getCookieJar();
        $this->client->getCookieJar()->clear();
        $this->connect($otherUrl);
        $otherLink = clone $this->client->getCookieJar();
        $this->client->getCookieJar()->clear();
        $this->connect();
        $scanner = clone $this->client->getCookieJar();
        $this->client->getCookieJar()->clear();
        $code = $this->requestCode();
        $this->submitCode($this->client->getCrawler(), $code);
        self::assertResponseRedirects();
        $recipient = clone $this->client->getCookieJar();

        $this->useCookies($scanner);
        $this->client->request('POST', '/admin');
        self::assertResponseRedirects('/login');
        $this->client->request('GET', '/_pushword/auth-check');
        self::assertResponseStatusCodeSame(401);

        foreach ([$recipient, $otherLogin, $otherLink] as $cookies) {
            $this->useCookies($cookies);
            $this->client->request('GET', '/_pushword/auth-check');
            self::assertResponseStatusCodeSame(204);
        }
    }

    public function testRecoveryRevokesAScannerSessionThatSwitchedUser(): void
    {
        /** @var class-string<User> $userClass */
        $userClass = self::getContainer()->getParameter('pw.entity_user');
        $editor = new $userClass();
        $editor->email = 'magic-switch-'.bin2hex(random_bytes(8)).'@example.tld';
        $editor->setRoles(['ROLE_EDITOR']);

        $this->em->persist($editor);
        $this->em->flush();

        try {
            $this->connect();
            $crawler = $this->client->request('GET', '/admin/user');
            $form = $crawler->filter('input[name="_switch_user"][value="'.$editor->email.'"]')->ancestors()->filter('form')->first()->form();
            $this->client->submit($form);
            self::assertResponseRedirects('/admin');
            $scanner = clone $this->client->getCookieJar();
            $this->client->getCookieJar()->clear();
            $code = $this->requestCode();
            $this->submitCode($this->client->getCrawler(), $code);
            self::assertResponseRedirects();

            $this->useCookies($scanner);
            $this->client->request('GET', '/admin');
            self::assertResponseRedirects('/login');
            $this->client->request('GET', '/_pushword/auth-check');
            self::assertResponseStatusCodeSame(401);
        } finally {
            $stored = $this->em->find($editor::class, $editor->id);
            if ($stored instanceof User) {
                $this->em->remove($stored);
                $this->em->flush();
            }
        }
    }

    public function testAValidLinkCannotRequestACode(): void
    {
        $crawler = $this->client->request('GET', $this->url);
        $this->client->request('POST', $this->url, [
            '_csrf_token' => $crawler->filter('input[name="_csrf_token"]')->attr('value'),
            'action' => 'request_code',
        ]);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('button[value="connect"]');
        self::assertEmailCount(0);
        self::assertFalse($this->reload()->used);
        self::assertNull($this->token->loginCodeHash);
    }

    public function testCodeRecoveryStillWorksJustInsideTheWindow(): void
    {
        $this->sentAgo(LoginToken::RECOVERY_TTL_SECONDS - 60);
        $code = $this->requestCode();
        $this->submitCode($this->client->getCrawler(), $code);
        self::assertResponseRedirects();
        self::assertSame(1, $this->reload()->sessionVersion);
    }

    public function testJustPastTheWindowTheLinkCannotRequestACode(): void
    {
        $this->sentAgo(LoginToken::RECOVERY_TTL_SECONDS + 1);
        $this->client->request('GET', $this->url);
        $this->assertSentBackToRequestANewLink();

        $this->sentAgo(LoginToken::RECOVERY_TTL_SECONDS - 60);
        $crawler = $this->client->request('GET', $this->url);
        $this->sentAgo(LoginToken::RECOVERY_TTL_SECONDS + 1);
        $this->client->submit($crawler->filter('button[value="request_code"]')->form());
        $this->assertSentBackToRequestANewLink();
        self::assertEmailCount(0);
        self::assertNull($this->reload()->loginCodeHash);
    }

    public function testJustPastTheWindowAnIssuedCodeCannotSignIn(): void
    {
        $this->sentAgo(LoginToken::RECOVERY_TTL_SECONDS - 60);
        $code = $this->requestCode();
        $this->sentAgo(LoginToken::RECOVERY_TTL_SECONDS + 1);
        $this->submitCode($this->client->getCrawler(), $code);
        $this->assertSentBackToRequestANewLink();
        self::assertSame(0, $this->reload()->sessionVersion);
        $this->client->request('GET', '/_pushword/auth-check');
        self::assertResponseStatusCodeSame(401);
    }

    public function testUnknownAndWrongPurposeTokensCannotSendCodes(): void
    {
        $this->token->type = LoginToken::TYPE_SET_PASSWORD;
        $this->em->flush();
        foreach ([$this->url, '/login/magic/'.base64_encode($this->token->user->id.':wrong')] as $url) {
            $this->client->request('POST', $url, ['action' => 'request_code']);
            self::assertResponseRedirects('/login');
            self::assertEmailCount(0);
        }
    }

    private function reload(): LoginToken
    {
        $token = $this->em->find(LoginToken::class, $this->token->id);
        self::assertInstanceOf(LoginToken::class, $token);
        $this->em->refresh($token);

        return $this->token = $token;
    }

    private function sentAgo(int $seconds): void
    {
        $token = $this->reload();
        $token->createdAt = new DateTimeImmutable('-'.$seconds.' seconds');
        $token->expiresAt = $token->createdAt->modify('+'.LoginToken::TTL_SECONDS.' seconds');

        $this->em->flush();
    }

    private function assertSentBackToRequestANewLink(): void
    {
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorTextContains('#login-error', 'This link has expired or has already been used.');
    }

    private function markUsed(): void
    {
        self::assertTrue(self::getContainer()->get(LoginTokenRepository::class)->consumeLoginLink($this->token));
    }

    private function connect(?string $url = null): void
    {
        $crawler = $this->client->request('GET', $url ?? $this->url);
        $this->client->submit($crawler->filter('form[data-magic-login]')->form());
        self::assertResponseRedirects();
        self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
    }

    private function requestCode(): string
    {
        $crawler = $this->client->request('GET', $this->url);
        $this->client->submit($crawler->filter('button[value="request_code"]')->form());
        self::assertResponseIsSuccessful();
        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertInstanceOf(TemplatedEmail::class, $mail);
        self::assertSame($this->token->user->email, $mail->getTo()[0]->getAddress());
        self::assertSame(1, preg_match('/>\s*([0-9]{8})\s*</', (string) $mail->getHtmlBody(), $matches));
        self::assertStringNotContainsString('/login/magic/', (string) $mail->getHtmlBody());
        self::assertSelectorExists('input[autocomplete="one-time-code"]');

        return $matches[1];
    }

    private function submitCode(Crawler $crawler, string $code): void
    {
        $form = $crawler->filter('button[value="verify_code"]')->form();
        $form['code'] = $code;
        $this->client->submit($form);
    }

    private function useCookies(CookieJar $cookies): void
    {
        $this->client->getCookieJar()->clear();
        foreach ($cookies->all() as $cookie) {
            $this->client->getCookieJar()->set($cookie);
        }
    }
}
