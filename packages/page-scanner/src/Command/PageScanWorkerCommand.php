<?php

declare(strict_types=1);

namespace Pushword\PageScanner\Command;

use Pushword\Core\Repository\PageRepository;
use Pushword\PageScanner\Scanner\PageBatchScanner;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;

#[AsCommand(name: self::NAME, description: 'Internal worker for parallel page scans', hidden: true)]
final readonly class PageScanWorkerCommand
{
    public const string NAME = 'pw:page-scan-worker';

    public function __construct(
        private PageBatchScanner $batchScanner,
        private PageRepository $pageRepo,
        private Filesystem $filesystem,
    ) {
    }

    public function __invoke(
        OutputInterface $output,
        #[Argument(description: 'JSON list of the page ids to scan')]
        string $jobFile,
        #[Argument(description: 'Where to write the serialized results, by page id')]
        string $resultFile,
        #[Option(description: 'Report links pointing to unpublished pages', name: 'check-unpublished')]
        bool $checkUnpublished = false,
    ): int {
        /** @var list<int> $ids */
        $ids = json_decode($this->filesystem->readFile($jobFile), true, flags: \JSON_THROW_ON_ERROR);
        $pages = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            array_push($pages, ...$this->pageRepo->getPublishedPages(where: ['id', 'IN', $chunk], orderBy: ['id ASC']));
        }

        $results = [];
        foreach ($this->batchScanner->scan($pages, $checkUnpublished) as $result) {
            $results[$result->id] = $result;
            $output->write('.');
        }

        $this->filesystem->dumpFile($resultFile, serialize($results));

        return Command::SUCCESS;
    }
}
