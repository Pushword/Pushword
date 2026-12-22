<?php

declare(strict_types=1);

namespace Pushword\Version\Command;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Pushword\Version\MediaArchive\MediaArchive;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(name: 'pw:version:prune', description: 'Delete change journal entries and archived media past their retention')]
final readonly class PruneChangesCommand
{
    public function __construct(
        private Connection $connection,
        private MediaArchive $archive,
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
        $io->success(\sprintf('%d journal entries and %d days of archived media deleted.', $entries, $days));

        return Command::SUCCESS;
    }
}
