<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Entity;

use PHPUnit\Framework\TestCase;
use Pushword\Core\Entity\User;

final class UserTest extends TestCase
{
    public function testListPinsArePersonalAndKeptOutOfEditableYaml(): void
    {
        $user = new User();
        $user->registerManagedPropertyKey('timezone');
        $user->registerManagedPropertyKey('dashboard');
        self::assertContains('timezone', $user->getManagedPropertyKeys());
        self::assertContains('dashboard', $user->getManagedPropertyKeys());
        self::assertContains(User::PASSWORD_CHANGE_REQUIRED, $user->getManagedPropertyKeys());
        $user->setCustomProperty('color', 'blue');
        $user->setListPin('pages', 5, true);
        $user->setListPin('pages', 5, true);
        $user->setListPin('pages', 8, true);
        $user->setListPin('media', 5, true);
        self::assertSame([5, 8], $user->getListPins('pages'));
        self::assertSame([], new User()->getListPins('pages'));
        self::assertSame('color: blue', trim($user->getUnmanagedPropertiesAsYaml()));

        $user->setListPin('pages', 5, false);
        self::assertSame([8], $user->getListPins('pages'));
        self::assertSame(['pages' => [8], 'media' => [5]], $user->getCustomProperty('adminListPins'));
        $user->setListPin('pages', 8, false);
        self::assertSame([], $user->getListPins('pages'));
        self::assertSame([5], $user->getListPins('media'));

        $user->setListPin('media', 5, false);
        self::assertSame(['color' => 'blue'], $user->customProperties);
    }

    public function testMalformedListPinsDoNotBreakTheAdmin(): void
    {
        $user = new User();
        $user->setCustomProperty('adminListPins', 'old value');
        self::assertSame([], $user->getListPins('pages'));
        $user->setCustomProperty('adminListPins', ['pages' => [null, 8], 'media' => false]);
        self::assertSame([8], $user->getListPins('pages'));
        self::assertSame([], $user->getListPins('media'));
    }

    public function testBasics(): void
    {
        $user = new User();
        self::assertEmpty($user->email);

        $user->email = 'test@example.tld';
        self::assertSame('test@example.tld', (string) $user);
    }

    public function testBlankPlainPasswordPreservesExistingHash(): void
    {
        $user = new User()->setPassword('existing-hash');

        $user->setPlainPassword('');

        self::assertSame('existing-hash', $user->getPassword());
        self::assertSame('', $user->getPlainPassword());
    }

    public function testEmailRemainsSecurityIdentifierWhenUsernameExists(): void
    {
        $user = new User();
        $user->email = 'remember-me@example.tld';
        $user->username = 'Display name';

        self::assertSame('remember-me@example.tld', $user->getUserIdentifier());
        self::assertSame('Display name', $user->getUsername());
    }

    public function testTemporaryPasswordRestrictsRolesUntilChanged(): void
    {
        $user = new User()->setRoles([User::ROLE_SUPER_ADMIN])->requirePasswordChange();

        self::assertSame([User::ROLE_PASSWORD_CHANGE], $user->getRoles());
        self::assertTrue($user->requiresPasswordChange());

        $user->completePasswordChange();

        self::assertContains(User::ROLE_SUPER_ADMIN, $user->getRoles());
        self::assertFalse($user->requiresPasswordChange());
    }
}
