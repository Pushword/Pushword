<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Service;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pushword\Core\Router\PushwordRouteGenerator;
use Pushword\Core\Service\LinkProvider;
use Pushword\Core\Site\RequestContext;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Core\Template\TemplateResolver;
use ReflectionMethod;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\RouterInterface;
use Twig\Environment as Twig;

#[AllowMockObjectsWithoutExpectations]
final class LinkProviderTest extends TestCase
{
    public function testCurrentUserIsAdminReturnsFalseWithoutAnyRequest(): void
    {
        $security = $this->createMock(Security::class);
        $security->expects(self::never())->method('isGranted');

        $provider = $this->buildProvider($security, new RequestStack());

        self::assertFalse($this->invokeCurrentUserIsAdmin($provider));
    }

    public function testCurrentUserIsAdminReturnsFalseWhenRequestHasNoSession(): void
    {
        $security = $this->createMock(Security::class);
        $security->expects(self::never())->method('isGranted');

        $stack = new RequestStack([Request::create('http://example.com/')]);

        $provider = $this->buildProvider($security, $stack);

        self::assertFalse($this->invokeCurrentUserIsAdmin($provider));
    }

    public function testCurrentUserIsAdminDelegatesToSecurityWhenSessionAvailable(): void
    {
        $security = $this->createMock(Security::class);
        $security->expects(self::once())
            ->method('isGranted')
            ->with('ROLE_ADMIN')
            ->willReturn(true);

        $request = Request::create('http://example.com/');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $stack = new RequestStack([$request]);

        $provider = $this->buildProvider($security, $stack);

        self::assertTrue($this->invokeCurrentUserIsAdmin($provider));
    }

    public function testCurrentUserIsAdminReturnsFalseForNonAdminWithSession(): void
    {
        $security = $this->createMock(Security::class);
        $security->expects(self::once())
            ->method('isGranted')
            ->with('ROLE_ADMIN')
            ->willReturn(false);

        $request = Request::create('http://example.com/');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $stack = new RequestStack([$request]);

        $provider = $this->buildProvider($security, $stack);

        self::assertFalse($this->invokeCurrentUserIsAdmin($provider));
    }

    public function testNativeObfuscatedMarkdownLinksExcludeLiveAdmins(): void
    {
        $security = self::createStub(Security::class);
        $security->method('isGranted')->willReturn(true);
        $request = Request::create('http://example.com/');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $stack = new RequestStack([$request]);

        $site = $this->buildSiteRegistry();
        $provider = $this->buildProvider($security, $stack, $site);
        self::assertFalse($provider->canRenderObfuscatedMarkdownLinkNatively());

        $site->get()->setStatic(true);
        self::assertTrue($provider->canRenderObfuscatedMarkdownLinkNatively());

        $customSite = $this->buildSiteRegistry('@Custom');
        $customSite->get()->setStatic(true);
        self::assertTrue($this->buildProvider($security, $stack, $customSite)->canRenderObfuscatedMarkdownLinkNatively());
    }

    public function testContactMarkupUsesOnlyCoreTemplates(): void
    {
        $rendered = [];
        $twig = self::createStub(Twig::class);
        $twig->method('render')->willReturnCallback(static function (string $template, array $context) use (&$rendered): string {
            $rendered[] = [$template, $context];

            return '<span>contact</span>';
        });
        $provider = $this->buildProvider(self::createStub(Security::class), new RequestStack(), $this->buildSiteRegistry('@Custom'), $twig);

        $provider->renderLink('Contact', '/contact');
        $provider->renderEncodedMail('contact@example.com', 'mail-style');
        $provider->renderPhoneNumber('01 23 45 67 89', 'phone-style');

        self::assertSame([
            '@Pushword/component/link_js.html.twig',
            '@Pushword/component/encoded_mail.html.twig',
            '@Pushword/component/phone_number.html.twig',
        ], array_column($rendered, 0));
        self::assertSame('mail-style', $rendered[1][1]['class']);
        self::assertSame('phone-style', $rendered[2][1]['class']);
    }

    #[DataProvider('providePhoneNumbers')]
    public function testPhoneNumberTargetAndLabel(string $locale, string $number, string $target, string $label): void
    {
        $twig = self::createStub(Twig::class);
        $twig->method('render')->willReturnCallback(static fn (string $template, array $context): string => json_encode([$context['number'], $context['number_readable']], \JSON_THROW_ON_ERROR));
        $provider = $this->buildProvider(self::createStub(Security::class), new RequestStack(), $this->buildSiteRegistry(locale: $locale), $twig);

        self::assertSame([$target, $label], json_decode($provider->renderPhoneNumber($number), true, 2, \JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{string, string, string, string}> locale, number, target, label */
    public static function providePhoneNumbers(): iterable
    {
        yield 'French number in French' => ['fr', '+33 7 69 44 78 66', '+33769447866', '07&nbsp;69&nbsp;44&nbsp;78&nbsp;66'];
        yield 'French number abroad' => ['en', '+33 7 69 44 78 66', '+33769447866', '+33&nbsp;7&nbsp;69&nbsp;44&nbsp;78&nbsp;66'];
        yield 'foreign number in French' => ['fr', '+39 0165 84 40 80', '+390165844080', '+39&nbsp;0165&nbsp;84&nbsp;40&nbsp;80'];
        yield 'literal non-breaking spaces' => ['fr', "07\u{A0}69\u{A0}44\u{A0}78\u{A0}66", '0769447866', "07\u{A0}69\u{A0}44\u{A0}78\u{A0}66"];
    }

    #[DataProvider('provideObfuscationDebugTitleCases')]
    public function testObfuscationDebugTitleIsLimitedToLiveAdminRequests(
        bool $isStatic,
        ?string $expectedTitle,
    ): void {
        $security = self::createStub(Security::class);
        $security->method('isGranted')->willReturn(true);

        $request = Request::create('http://example.com/');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $siteRegistry = $this->buildSiteRegistry();
        $siteRegistry->get()->setStatic($isStatic);

        $twig = $this->createMock(Twig::class);
        $twig->expects(self::once())
            ->method('render')
            ->with(
                '@Pushword/component/link_js.html.twig',
                self::callback(static function (array $context) use ($expectedTitle): bool {
                    self::assertArrayHasKey('attr', $context);
                    self::assertIsArray($context['attr']);
                    self::assertSame($expectedTitle, $context['attr']['title'] ?? null);

                    return true;
                }),
            )
            ->willReturn('<span>Example</span>');

        $provider = $this->buildProvider(
            $security,
            new RequestStack([$request]),
            $siteRegistry,
            $twig,
        );

        $provider->renderLink('Example', 'https://example.com/');
    }

    /** @return iterable<string, array{bool, ?string}> */
    public static function provideObfuscationDebugTitleCases(): iterable
    {
        yield 'static export' => [true, null];
        yield 'live admin request' => [false, 'obf'];
    }

    private function buildProvider(
        Security $security,
        RequestStack $requestStack,
        ?SiteRegistry $siteRegistry = null,
        ?Twig $twig = null,
    ): LinkProvider {
        $siteRegistry ??= $this->buildSiteRegistry();

        return new LinkProvider(
            new PushwordRouteGenerator(self::createStub(RouterInterface::class), $siteRegistry),
            $siteRegistry,
            $twig ?? self::createStub(Twig::class),
            $security,
            $requestStack,
        );
    }

    private function invokeCurrentUserIsAdmin(LinkProvider $provider): bool
    {
        $method = new ReflectionMethod($provider, 'currentUserIsAdmin');

        return (bool) $method->invoke($provider);
    }

    private function buildSiteRegistry(string $template = '@Pushword', string $locale = 'en'): SiteRegistry
    {
        $sites = new SiteRegistry(
            ['example.com' => [
                'hosts' => ['example.com'],
                'locale' => $locale,
                'template' => $template,
                'template_dir' => \dirname(__DIR__, 2).'/src/templates',
            ]],
            new TemplateResolver(self::createStub(Twig::class), new ArrayAdapter()),
            new ParameterBag(),
        );
        $sites->setRequestContext(new RequestContext($sites));

        return $sites;
    }
}
