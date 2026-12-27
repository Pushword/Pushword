<?php

declare(strict_types=1);

namespace Pushword\PageScanner\Scanner;

/**
 * What scanning one page found, in a shape a worker can hand to its parent.
 *
 * @phpstan-import-type ScanError from PageScannerService
 * @phpstan-import-type DeferredExternalCheck from LinkedDocsScanner
 */
final readonly class PageScanResult
{
    /**
     * @param bool                        $indexable      whether the page is a node of the link graph
     * @param list<ScanError>             $errors
     * @param array<string, list<string>> $edges          the page's own links, empty when it rendered no HTML
     * @param list<DeferredExternalCheck> $externalChecks
     */
    public function __construct(
        public int $id,
        public string $host,
        public string $slug,
        public bool $indexable,
        public array $errors,
        public array $edges,
        public array $externalChecks,
        public int $durationMs,
    ) {
    }
}
