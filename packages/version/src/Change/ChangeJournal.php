<?php

declare(strict_types=1);

namespace Pushword\Version\Change;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Log\LoggerInterface;
use Pushword\Version\Entity\ChangeLog;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Throwable;

/**
 * Appends what the team changes to `change_log`. Doctrine writes arrive by themselves
 * through ChangeListener; a write made with DBAL or to a file calls {@see self::record()}.
 *
 * @phpstan-type Row array{type: string, subject_id: string, action: string, label: ?string, changes: array<string, array{mixed, mixed}>}
 */
final readonly class ChangeJournal
{
    private const int BATCH = 50;

    private const array TYPES = [
        ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING,
        ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING, ParameterType::LARGE_OBJECT,
    ];

    public function __construct(
        private Connection $connection,
        private RequestStack $requests,
        private ChangePolicyInterface $policy,
        private LoggerInterface $logger,
        #[Autowire(param: 'pw.pushword_version.changes')]
        private bool $enabled = true,
    ) {
    }

    /** Null outside a team member's request: commands, visitors and customers are not journaled. */
    public function actor(): ?ChangeActor
    {
        $request = $this->enabled ? $this->requests->getMainRequest() : null;

        return $request instanceof Request ? $this->policy->actor($request) : null;
    }

    /**
     * Journal a write Doctrine did not see. Call it once the write is known to have
     * succeeded; unchanged keys are dropped.
     *
     * @api
     *
     * @param array<string, mixed> $before JSON-safe values, empty on creation
     * @param array<string, mixed> $after  JSON-safe values, empty on deletion
     */
    public function record(string $type, string|int $subjectId, array $before, array $after, ?string $label = null): void
    {
        $actor = $this->actor();
        if (! $actor instanceof ChangeActor) {
            return;
        }

        $changes = [];
        foreach (array_keys($before + $after) as $field) {
            $pair = [$before[$field] ?? null, $after[$field] ?? null];
            if ($pair[0] !== $pair[1]) {
                $changes[$field] = $pair;
            }
        }

        if ([] === $changes) {
            return;
        }

        $action = match (true) {
            [] === $before => ChangeLog::CREATED,
            [] === $after => ChangeLog::DELETED,
            default => ChangeLog::UPDATED,
        };

        $this->append($actor, [[
            'type' => $type,
            'subject_id' => (string) $subjectId,
            'action' => $action,
            'label' => $label,
            'changes' => $changes,
        ]]);
    }

    /**
     * The change itself is already saved: failing here must not tell its author otherwise.
     *
     * @param list<Row> $rows
     */
    public function append(ChangeActor $actor, array $rows): void
    {
        $route = $this->requests->getMainRequest()?->attributes->get('_route');
        $now = new DateTimeImmutable()->format('Y-m-d H:i:s');

        try {
            foreach (array_chunk($rows, self::BATCH) as $batch) {
                $values = [];
                $types = [];
                foreach ($batch as $row) {
                    array_push(
                        $values,
                        $row['type'],
                        mb_substr($row['subject_id'], 0, 64),
                        $row['action'],
                        null === $row['label'] ? null : mb_substr($row['label'], 0, ChangeLog::LABEL_MAX_LENGTH),
                        mb_substr($actor->label, 0, 300),
                        $actor->apiTokenId,
                        \is_string($route) ? mb_substr($route, 0, 120) : null,
                        $now,
                        ChangeLog::encode($row['changes']),
                    );
                    array_push($types, ...self::TYPES);
                }

                $this->connection->executeStatement(
                    'INSERT INTO change_log (type, subject_id, action, label, actor, api_token_id, route, created_at, payload) VALUES '
                    .implode(', ', array_fill(0, \count($batch), '(?, ?, ?, ?, ?, ?, ?, ?, ?)')),
                    $values,
                    $types,
                );
            }
        } catch (Throwable $throwable) {
            $this->logger->error('Change journal not written', [
                'actor' => $actor->label,
                'subjects' => array_map(static fn (array $row): string => $row['type'].'#'.$row['subject_id'].' '.$row['action'], $rows),
                'exception' => $throwable,
            ]);
        }
    }
}
