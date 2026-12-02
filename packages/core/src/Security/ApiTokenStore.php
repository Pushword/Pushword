<?php

declare(strict_types=1);

namespace Pushword\Core\Security;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Pushword\Core\Entity\ApiAccessToken;
use Pushword\Core\Entity\User;
use Pushword\Core\Repository\UserRepository;
use SensitiveParameter;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;

final readonly class ApiTokenStore
{
    public function __construct(
        private EntityManagerInterface $entities,
        private UserRepository $users,
        private ClockInterface $clock,
    ) {
    }

    public static function bearer(Request $request): ?string
    {
        $header = $request->headers->get('Authorization', '');

        return str_starts_with($header, 'Bearer ') ? substr($header, 7) : null;
    }

    /** @param list<string> $permissions */
    public function issue(User $user, string $name, ?string $host, array $permissions, DateTimeImmutable $expiresAt): string
    {
        $secret = ApiAccessToken::PREFIX.bin2hex(random_bytes(32));
        $this->entities->persist(new ApiAccessToken($user, $name, $host, $permissions, $expiresAt, $secret));
        $this->entities->flush();

        return $secret;
    }

    public function resolve(#[SensitiveParameter] string $secret): ?ApiTokenCredentials
    {
        if ('' === $secret) {
            return null;
        }

        if (\strlen($secret) !== \strlen(ApiAccessToken::PREFIX) + 64 || ! str_starts_with($secret, ApiAccessToken::PREFIX)) {
            $user = $this->users->findOneBy(['apiToken' => $secret]);

            return $user instanceof User ? new ApiTokenCredentials($user) : null;
        }

        $token = $this->entities->getRepository(ApiAccessToken::class)->findOneBy([
            'secretHash' => hash('sha256', $secret),
            'revokedAt' => null,
        ]);

        return $token instanceof ApiAccessToken && $token->expiresAt > $this->clock->now()
            ? new ApiTokenCredentials($token->user, $token)
            : null;
    }

    public function recordUse(ApiAccessToken $token): void
    {
        $this->entities->createQueryBuilder()
            ->update(ApiAccessToken::class, 't')
            ->set('t.lastUsedAt', ':now')
            ->where('t.id = :id')
            ->setParameter('now', $this->clock->now())
            ->setParameter('id', $token->id)
            ->getQuery()->execute();
    }
}
