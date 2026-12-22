<?php

declare(strict_types=1);

namespace Pushword\Version\Tests;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Pushword\Version\Change\ChangeActor;
use Pushword\Version\Change\ChangeJournal;
use Pushword\Version\Change\ChangePolicyInterface;
use Pushword\Version\Entity\ChangeLog;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class ChangeJournalUnitTest extends TestCase
{
    public function testAFailedInsertIsLoggedAndNotThrown(): void
    {
        $connection = self::createStub(Connection::class);
        $connection->method('executeStatement')->willThrowException(new RuntimeException('no table'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            'Change journal not written',
            self::callback(static fn (array $context): bool => ['site#1 updated'] === $context['subjects'] && 'boss' === $context['actor']),
        );

        $this->journal($connection, $logger)->record('site', 1, ['a' => 1], ['a' => 2]);
    }

    public function testADisabledJournalHasNoActorAndWritesNothing(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('executeStatement');

        $journal = $this->journal($connection, new NullLogger(), false);
        $journal->record('site', 1, [], ['a' => 1]);

        self::assertNull($journal->actor());
    }

    public function testRowsAreInsertedInBatches(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::exactly(2))->method('executeStatement');

        $row = ['type' => 'site', 'subject_id' => '1', 'action' => ChangeLog::UPDATED, 'label' => null, 'changes' => []];
        $this->journal($connection, new NullLogger())->append(new ChangeActor('boss'), array_fill(0, 51, $row));
    }

    public function testChangesSurviveEncoding(): void
    {
        self::assertNull(ChangeLog::encode([]));

        $log = new ChangeLog();
        self::assertSame([], $log->changes());

        $changes = ['price' => [1.0, null], 'title' => ['é/', "a\nb"]];
        $log->payload = ChangeLog::encode($changes);
        self::assertSame($changes, $log->changes());

        $log->type = 'site_settings';
        self::assertSame('site_settings', $log->shortType());
        $log->type = ChangeLog::class;
        self::assertSame('ChangeLog', $log->shortType());
    }

    private function journal(Connection $connection, LoggerInterface $logger, bool $enabled = true): ChangeJournal
    {
        $requests = new RequestStack([Request::create('/admin')]);
        $policy = self::createStub(ChangePolicyInterface::class);
        $policy->method('actor')->willReturn(new ChangeActor('boss'));

        return new ChangeJournal($connection, $requests, $policy, $logger, $enabled);
    }
}
