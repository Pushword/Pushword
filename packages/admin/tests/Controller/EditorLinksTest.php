<?php

declare(strict_types=1);

namespace Pushword\Admin\Tests\Controller;

use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Entity\User;
use ReflectionMethod;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Exception\ExceptionInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Whatever the admin offers an editor, it lets them open. Every installed
 * extension is walked through, so one that links to a screen it reserves for
 * admins fails here: give its menu item a permission, or open the screen.
 */
#[Group('integration')]
final class EditorLinksTest extends WebTestCase
{
    private const array TOOLS = ['admin_page_scanner', 'admin_static_generator', 'admin_template_editor_list'];

    private KernelBrowser $client;

    private RouterInterface $router;

    /** @var list<string> */
    private array $editorRoles;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->router = self::getContainer()->get(RouterInterface::class);
        $this->editorRoles = self::getContainer()->get(RoleHierarchyInterface::class)->getReachableRoleNames(['ROLE_EDITOR']);
    }

    protected function tearDown(): void
    {
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        foreach ($em->getRepository($this->userClass())->findBy(['email' => ['links-editor@example.tld', 'links-admin@example.tld']]) as $user) {
            $em->remove($user);
        }

        $em->flush();

        parent::tearDown();
    }

    public function testNoScreenOffersAnEditorALinkThatIsRefused(): void
    {
        $this->logIn('ROLE_EDITOR');

        $queue = ['/admin/page', '/admin/media?view=table', '/admin/social-post?view=calendar'];
        $opened = [];
        $refused = [];
        while (null !== $url = array_shift($queue)) {
            $this->client->request(Request::METHOD_GET, $url);
            $response = $this->client->getResponse();
            if ($response->getStatusCode() >= Response::HTTP_BAD_REQUEST) {
                $refused[] = $url.' answers '.$response->getStatusCode();
            }

            foreach ($this->adminLinks($response) as $link => $isFollowed) {
                [$route, $method, $role] = $this->describe($link, $isFollowed);
                if (! \in_array($role, [null, ...$this->editorRoles], true)) {
                    $refused[] = \sprintf('%s links to %s, which asks for %s', $url, $route, $role);
                } elseif ($isFollowed && Request::METHOD_GET === $method && ! isset($opened[$route])) {
                    $opened[$route] = true;
                    $queue[] = $link;
                }
            }
        }

        self::assertSame([], array_values(array_unique($refused)));
        // The walk went as far as the screens an editor was once refused.
        foreach (['admin_media_multi_upload', 'admin_link_improver_page', 'admin_repurpose_from_page', 'repurpose_studio', 'repurpose_history_index', 'admin_version_log_index'] as $route) {
            self::assertArrayHasKey($route, $opened);
        }
    }

    public function testTheToolsOfAnAdminStayInTheirMenuAlone(): void
    {
        $offered = [];
        foreach (['ROLE_EDITOR', 'ROLE_ADMIN'] as $role) {
            $this->logIn($role);
            $this->client->request(Request::METHOD_GET, '/admin/page');
            self::assertResponseIsSuccessful();
            $routes = array_map(fn (string $link): string => $this->describe($link, true)[0], array_keys($this->adminLinks($this->client->getResponse())));
            $offered[$role] = array_values(array_intersect(self::TOOLS, $routes));
        }

        self::assertSame(['ROLE_EDITOR' => [], 'ROLE_ADMIN' => self::TOOLS], $offered);
    }

    /** @return array<string, bool> every address of the admin a screen holds => whether it is a link to follow */
    private function adminLinks(Response $response): array
    {
        preg_match_all('~\s(href|src|action|formaction|data-[\w-]*url)="(?:https?://localhost)?(/admin(?:[/?][^"]*)?)"~', (string) $response->getContent(), $matches, \PREG_SET_ORDER);
        $links = [];
        foreach ($matches as [, $attribute, $url]) {
            $links[html_entity_decode($url)] = 'href' === $attribute;
        }

        $target = $response->headers->get('Location', '');
        if (str_starts_with($target, '/admin/')) {
            $links[$target] = true;
        }

        return $links;
    }

    /** @return array{string, string, ?string} the route behind an address, the method it answers and the role it asks for */
    private function describe(string $url, bool $isLink): array
    {
        $path = str_replace('__ID__', '1', (string) parse_url($url, \PHP_URL_PATH));
        $methods = $isLink ? [Request::METHOD_GET, Request::METHOD_POST] : [Request::METHOD_POST, Request::METHOD_GET];
        foreach ($methods as $method) {
            $this->router->getContext()->setMethod($method);

            try {
                ['_route' => $route, '_controller' => $controller] = $this->router->match($path);
            } catch (ExceptionInterface) {
                continue;
            }

            self::assertIsString($route);
            self::assertIsString($controller);
            // A page of the site answers any address the admin does not.
            if (str_starts_with((string) $this->router->getRouteCollection()->get($route)?->getPath(), '/admin')) {
                return [$route, $method, $this->requiredRole($controller)];
            }
        }

        self::fail('No route of the admin answers '.$url);
    }

    private function requiredRole(string $controller): ?string
    {
        $method = new ReflectionMethod(...explode('::', str_contains($controller, '::') ? $controller : $controller.'::__invoke'));
        // The method narrows what its class allows.
        $attribute = $method->getAttributes(IsGranted::class)[0] ?? $method->getDeclaringClass()->getAttributes(IsGranted::class)[0] ?? null;
        $role = $attribute?->newInstance()->attribute;

        return \is_string($role) ? $role : null;
    }

    private function logIn(string $role): void
    {
        $userClass = $this->userClass();
        $user = new $userClass();
        $user->email = 'ROLE_ADMIN' === $role ? 'links-admin@example.tld' : 'links-editor@example.tld';
        $user->setPassword('hashed-password');
        $user->setRoles([$role]);

        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $em->persist($user);
        $em->flush();
        $this->client->loginUser($user);
    }

    /** @return class-string<User> */
    private function userClass(): string
    {
        /** @var class-string<User> */
        return self::getContainer()->getParameter('pw.entity_user');
    }
}
