<?php

declare(strict_types=1);

namespace Pushword\Api\Security;

use DateTimeInterface;
use Doctrine\ORM\QueryBuilder;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\AbstractWebResource;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Util\RegexHelper;
use Pushword\Core\Entity\ApiAccessToken;
use Pushword\Core\Entity\Page;
use Pushword\Core\Security\ApiTokenCredentials;
use Pushword\Core\Site\SiteRegistry;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class PageTokenAccess
{
    private const array EDITORIAL_FIELDS = ['h1', 'title', 'name', 'editMessage'];

    private const array PUBLICATION_FIELDS = ['publishedAt', 'holdPublication', 'holdPublicationAt'];

    public function __construct(
        private RequestStack $requests,
        private ClockInterface $clock,
        private SiteRegistry $sites,
    ) {
    }

    public function scoped(): ?ApiAccessToken
    {
        $token = ApiTokenCredentials::fromRequest($this->requests->getMainRequest())?->token;

        return true === $token?->allowsSection('pages') ? null : $token;
    }

    public function restrictSearch(QueryBuilder $query): void
    {
        $token = $this->scoped();
        if (! $token instanceof ApiAccessToken) {
            return;
        }

        $query->andWhere('p.host = :tokenHost')->setParameter('tokenHost', $token->host);
        if (! $this->readsDrafts($token)) {
            $query->andWhere('p.publishedAt <= :tokenNow AND p.holdPublicationAt IS NULL')
                ->setParameter('tokenNow', $this->clock->now());
        }
    }

    public function assertRead(Page $page): void
    {
        $token = $this->scoped();
        if ($token instanceof ApiAccessToken && ! $this->readsDrafts($token) && (! $page->isPublished() || $page->isHoldPublication())) {
            throw new AccessDeniedException();
        }
    }

    /** @param array<string, mixed> $frontmatter */
    public function assertWrite(?Page $page, array $frontmatter, ?string $body): void
    {
        $token = $this->scoped();
        if (! $token instanceof ApiAccessToken) {
            return;
        }

        $publication = array_intersect(self::PUBLICATION_FIELDS, array_keys($frontmatter));
        $editorial = array_diff(array_keys($frontmatter), self::PUBLICATION_FIELDS, $page instanceof Page ? [] : ['slug']);
        if (! $page instanceof Page || null !== $body || [] !== $editorial) {
            $this->assertDraftWrite($token, $page, $editorial, $frontmatter, $body);
        }

        if ([] !== $publication && ! $token->allows(ApiAccessToken::PUBLISH)) {
            throw new AccessDeniedException();
        }
    }

    /**
     * @param array<string, mixed> $frontmatter
     *
     * @return array<string, mixed>
     */
    public function filterFrontmatter(array $frontmatter): array
    {
        if (! $this->scoped() instanceof ApiAccessToken) {
            return $frontmatter;
        }

        return array_intersect_key($frontmatter, array_flip([...self::EDITORIAL_FIELDS, ...self::PUBLICATION_FIELDS, 'locale', 'slug']));
    }

    /**
     * @param array<array-key>     $editorial
     * @param array<string, mixed> $frontmatter
     */
    private function assertDraftWrite(ApiAccessToken $token, ?Page $page, array $editorial, array $frontmatter, ?string $body): void
    {
        if (! $token->allows(ApiAccessToken::DRAFT) || [] !== array_diff($editorial, self::EDITORIAL_FIELDS)) {
            throw new AccessDeniedException();
        }

        if ($page?->publishedAt instanceof DateTimeInterface && ! ($page->isPublished() && $page->isHoldPublication()
            && true === $this->sites->findByHost($page->host)?->getBoolean('api_drafts_on_held_pages', false))) {
            throw new AccessDeniedException();
        }

        foreach (array_intersect_key($frontmatter, array_flip(self::EDITORIAL_FIELDS)) as $value) {
            if (null !== $value && (! \is_string($value) || false !== strpbrk($value, '<{'))) {
                throw new AccessDeniedException();
            }
        }

        if (null !== $body) {
            $this->assertSafeMarkdown($body);
        }
    }

    private function assertSafeMarkdown(string $body): void
    {
        // The editorial renderer accepts HTML, Twig, and Markdown attributes.
        if (false !== strpbrk($body, '<{')) {
            throw new AccessDeniedException();
        }

        $environment = new Environment()->addExtension(new CommonMarkCoreExtension());
        $document = new MarkdownParser($environment)->parse($body);
        foreach ($document->iterator() as $node) {
            if ($node instanceof AbstractWebResource && RegexHelper::isLinkPotentiallyUnsafe($node->getUrl())) {
                throw new AccessDeniedException();
            }
        }
    }

    private function readsDrafts(ApiAccessToken $token): bool
    {
        return $token->allows(ApiAccessToken::DRAFT) || $token->allows(ApiAccessToken::PUBLISH);
    }
}
