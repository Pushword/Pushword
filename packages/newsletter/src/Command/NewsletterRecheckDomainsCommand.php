<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Command;

use Pushword\Core\Command\AgentOutputTrait;
use Pushword\Newsletter\Service\DomainBounceChecker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Lock\LockFactory;

#[AsCommand(
    name: 'pw:newsletter:recheck-domains',
    description: 'Check campaign domains refused by SMTP at least 24 hours ago against Google and Cloudflare DNS',
)]
final readonly class NewsletterRecheckDomainsCommand
{
    use AgentOutputTrait;

    public function __construct(private DomainBounceChecker $checker, private LockFactory $lockFactory)
    {
    }

    public function __invoke(
        InputInterface $input,
        OutputInterface $output,
        #[Option(description: 'Query DNS without updating contacts or recording checks', name: 'dry-run')]
        bool $dryRun = false,
        #[Option(description: 'Output format: auto, agent (JSON), or text', name: 'format')]
        string $format = 'auto',
    ): int {
        $agent = $this->isAgentFormat($format);
        $io = new SymfonyStyle($input, $output);
        $lock = $this->lockFactory->createLock('pushword_newsletter_recheck_domains');
        if (! $lock->acquire()) {
            if ($agent) {
                $this->writeAgentJson($output, ['tool' => 'pw:newsletter:recheck-domains', 'result' => 'blocked', 'locked' => true]);
            } else {
                $io->note('Another domain check is running.');
            }

            return Command::SUCCESS;
        }

        try {
            $report = $this->checker->check($dryRun);
        } finally {
            $lock->release();
        }

        if ($agent) {
            $this->writeAgentJson($output, ['tool' => 'pw:newsletter:recheck-domains', 'result' => 'done', 'dryRun' => $dryRun] + $report);
        } else {
            $io->success(\sprintf(
                '%d contact(s) %s marked as bounced (%d nonexistent domain, %d without a mail route). %d routable, %d inconclusive.',
                $report['marked'],
                $dryRun ? 'would be' : 'were',
                $report['nonexistent'],
                $report['noRoute'],
                $report['routable'],
                $report['uncertain'],
            ));
        }

        return Command::SUCCESS;
    }
}
