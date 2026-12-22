<?php

declare(strict_types=1);

namespace Pushword\Version\Tests;

use PHPUnit\Framework\TestCase;
use Pushword\Conversation\Entity\Message;
use Pushword\Conversation\Entity\Review;
use Pushword\Core\Entity\ApiAccessToken;
use Pushword\Core\Entity\Media;
use Pushword\Core\Entity\Page;
use Pushword\Core\Entity\User;
use Pushword\Core\Security\ApiTokenCredentials;
use Pushword\Version\Change\ChangeActor;
use Pushword\Version\Change\ChangePolicy;
use Pushword\Version\Change\ChangeTracking;
use Pushword\Version\DependencyInjection\PushwordVersionExtension;
use Pushword\Version\Entity\ChangeLog;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class ChangePolicyTest extends TestCase
{
    public function testTheClosestConfiguredClassDecides(): void
    {
        $policy = $this->policy(new TokenStorage(), [Media::class => 'names', Page::class => 'off']);

        self::assertSame(ChangeTracking::Names, $policy->tracking(new class extends Media {}));
        self::assertSame(ChangeTracking::Off, $policy->tracking(new Page()), 'the site overrides the default');
        self::assertSame(ChangeTracking::Private, $policy->tracking(new Message()));
        self::assertSame(ChangeTracking::Full, $policy->tracking(new Review()), 'a review is a public message');
        self::assertSame(ChangeTracking::Off, $policy->tracking(new ChangeLog()));
        self::assertSame(ChangeTracking::Full, $policy->tracking(new User()));
    }

    public function testOnlyTheTeamIsNamed(): void
    {
        $tokens = new TokenStorage();
        $policy = $this->policy($tokens);
        self::assertNull($policy->actor(new Request()));

        $tokens->setToken($this->token('customer@example.test', 'ROLE_USER'));
        self::assertNull($policy->actor(new Request()));

        $admin = $this->token('admin@example.test', 'ROLE_ADMIN');
        $tokens->setToken($admin);
        self::assertEquals(new ChangeActor('admin@example.test'), $policy->actor(new Request()));

        $user = $this->token('editor@example.test', 'ROLE_EDITOR')->getUser();
        self::assertNotNull($user);
        $tokens->setToken(new SwitchUserToken($user, 'main', ['ROLE_EDITOR'], $admin));
        self::assertEquals(new ChangeActor('editor@example.test (via admin@example.test)'), $policy->actor(new Request()));
    }

    public function testAnApiWriteNamesItsToken(): void
    {
        $tokens = new TokenStorage();
        $security = $this->token('agent@example.test', 'ROLE_EDITOR');
        $tokens->setToken($security);
        $user = $security->getUser();
        self::assertInstanceOf(User::class, $user);
        $request = new Request();
        new ApiTokenCredentials($user)->remember($request);
        self::assertEquals(new ChangeActor($user->getUsername().' (Global API)'), $this->policy($tokens)->actor($request));

        $token = new ReflectionClass(ApiAccessToken::class)->newInstanceWithoutConstructor();
        $token->name = 'Connector';
        new ReflectionProperty(ApiAccessToken::class, 'id')->setValue($token, 7);
        new ApiTokenCredentials($user, $token)->remember($request);
        self::assertEquals(new ChangeActor($user->getUsername().' (Connector)', 7), $this->policy($tokens)->actor($request));
    }

    public function testClassNamesSurviveTheConfiguration(): void
    {
        $container = new ContainerBuilder();
        new PushwordVersionExtension()->load([['tracking' => [Media::class => 'private']]], $container);

        self::assertSame([Media::class => 'private'], $container->getParameter('pw.pushword_version.tracking'));
        self::assertSame(365, $container->getParameter('pw.pushword_version.retention_days'));
    }

    /** @param array<string, string> $tracking */
    private function policy(TokenStorage $tokens, array $tracking = []): ChangePolicy
    {
        return new ChangePolicy($tokens, new RoleHierarchy(['ROLE_ADMIN' => ['ROLE_EDITOR']]), $tracking);
    }

    private function token(string $email, string $role): UsernamePasswordToken
    {
        $user = new User();
        $user->email = $email;

        return new UsernamePasswordToken($user, 'main', [$role]);
    }
}
