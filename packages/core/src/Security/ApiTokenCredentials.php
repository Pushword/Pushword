<?php

declare(strict_types=1);

namespace Pushword\Core\Security;

use Pushword\Core\Entity\ApiAccessToken;
use Pushword\Core\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\HttpFoundation\Request;

#[Exclude]
final readonly class ApiTokenCredentials
{
    public const string LEGACY_NAME = 'Global API';

    public function __construct(
        public User $user,
        public ?ApiAccessToken $token = null,
    ) {
    }

    public static function fromRequest(?Request $request): ?self
    {
        $credentials = $request?->attributes->get(self::class);

        return $credentials instanceof self ? $credentials : null;
    }

    public function remember(Request $request): void
    {
        $request->attributes->set(self::class, $this);
    }

    public function name(): string
    {
        return $this->token->name ?? self::LEGACY_NAME;
    }

    public function actorLabel(): string
    {
        return $this->user->getUsername().' ('.$this->name().')';
    }
}
