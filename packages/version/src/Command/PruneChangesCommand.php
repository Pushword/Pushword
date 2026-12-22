<?php

declare(strict_types=1);

namespace Pushword\Version\Command;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Pushword\Version\HistoryPruner;
use Pushword\Version\MediaArchive\MediaArchive;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(name: 'pw:version:prune', description: 'Delete journal entries, archived media and page histories past their retention')]
final readonly class PruneChangesCommand
{
    public function __construct(
        private Connection $connection,
        private MediaArchive $archive,
        private HistoryPruner $history,
        #[Autowire(param: 'pw.pushword_version.retention_days')]
        private int $retentionDays,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $entries = $this->connection->executeStatement(
            'DELETE FROM change_log WHERE created_at < :before',
            ['before' => new DateTimeImmutable('-'.$this->retentionDays.' days')],
            ['before' => Types::DATETIME_IMMUTABLE],
        );
        $days = $this->archive->prune();
        // After the journal: an entry that just expired no longer protects its history.
        $history = $this->history->prune();
        $io->success(\sprintf(
            '%d journal entries, %d days of archived media, %d versions (%d deleted pages or snippets) and %d activity log entries deleted.',
            $entries,
            $days,
            $history['versions'],
            $history['entities'],
            $history['logs'],
        ));

        return Command::SUCCESS;
    }
}
