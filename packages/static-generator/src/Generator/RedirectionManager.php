<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator\Generator;

use Pushword\Core\Entity\Page;
use Pushword\Core\Entity\ValueObject\PageRedirection;

class RedirectionManager extends AbstractGenerator
{
    /**
     * Used in .htaccess generation.
     *
     * @var array<int, array{0: string, 1: string, 2: int}> where 0 is the from, 1 is the to, 2 is the code
     */
    protected array $redirections = [];

    /**
     * The function cache redirection found during generatePages.
     */
    public function add(string $from, string $to = '', int $code = 0): void
    {
        $this->redirections[] = [$from, $to, $code];
    }

    public function addPage(Page $page): void
    {
        $this->addDeclaration($page->getRealSlug(), new PageRedirection($page->getRedirectionUrl(), $page->getRedirectionCode()), []);
    }

    /**
     * Collect the page's `redirectFrom` entries: each old path 30x to this page.
     */
    public function addRedirectFrom(Page $page): void
    {
        $this->addDeclaration($page->getRealSlug(), null, $page->redirectFrom);
    }

    /** @param array<string, int> $redirectFrom */
    public function addDeclaration(string $slug, ?PageRedirection $redirect, array $redirectFrom): void
    {
        if ($redirect instanceof PageRedirection) {
            $this->add($this->router->generate($slug), $redirect->url, $redirect->code);

            return;
        }

        if ([] !== $redirectFrom) {
            $to = $this->router->generate($slug);
            foreach ($redirectFrom as $from => $code) {
                $this->add($this->router->generate($from), $to, $code);
            }
        }
    }

    public function count(): int
    {
        return \count($this->redirections);
    }

    /** @return list<array{string, string, int}> */
    public function drainSince(int $offset): array
    {
        return array_splice($this->redirections, $offset);
    }

    /**
     * @return array<int, array{0: string, 1: string, 2: int}> where 0 is the from, 1 is the to, 2 is the code
     */
    public function get(): array
    {
        return $this->redirections;
    }

    public function reset(): void
    {
        $this->redirections = [];
    }

    public function exportToFile(string $path): void
    {
        file_put_contents($path, json_encode($this->redirections, \JSON_THROW_ON_ERROR));
    }

    public function importFromFile(string $path): void
    {
        if (! file_exists($path)) {
            return;
        }

        /** @var array<int, array{0: string, 1: string, 2: int}> $data */
        $data = json_decode((string) file_get_contents($path), true) ?? [];
        $this->redirections = [...$this->redirections, ...$data];

        unlink($path);
    }
}
