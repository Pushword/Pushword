<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Command;

use InvalidArgumentException;
use League\HTMLToMarkdown\HtmlConverter;
use Pushword\Core\Command\AgentOutputTrait;
use Pushword\Newsletter\Entity\Audience;
use Pushword\Newsletter\Inbox\InboxImporter;
use Pushword\Newsletter\Inbox\InboxRegistry;
use Pushword\Newsletter\Inbox\PreviewSender;
use Pushword\Newsletter\Repository\AudienceRepository;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Lock\LockFactory;
use Webklex\PHPIMAP\ClientManager;

/**
 * Read the mail sent to the newsletters, and send each author the preview they
 * approve from. Run it from cron every minute, next to the tick and apart from
 * it: a mailbox that does not answer must not hold up a campaign.
 *
 *     * * * * * cd /path/to/app && bin/console pw:newsletter:inbox -q
 */
#[AsCommand(
    name: 'pw:newsletter:inbox',
    description: 'Draft campaigns from the mail sent to a newsletter, and send their authors a preview to approve',
)]
final readonly class NewsletterInboxCommand
{
    use AgentOutputTrait;

    public function __construct(
        private InboxRegistry $inboxes,
        private InboxImporter $importer,
        private PreviewSender $previewSender,
        private AudienceRepository $audienceRepository,
        private LockFactory $lockFactory,
    ) {
    }

    public function __invoke(
        InputInterface $input,
        OutputInterface $output,
        #[Option(description: 'Output format: auto (compact JSON when an AI agent is detected), agent (force JSON), or text', name: 'format')]
        string $format = 'auto',
    ): int {
        $agentMode = $this->isAgentFormat($format);
        $io = new SymfonyStyle($input, $output);

        // Two passes on the same mailbox would draft the same mail twice.
        $lock = $this->lockFactory->createLock('pushword_newsletter_inbox');
        if (! $lock->acquire()) {
            if ($agentMode) {
                $this->writeAgentJson($output, ['tool' => 'pw:newsletter:inbox', 'result' => 'blocked', 'locked' => true]);
            } else {
                $io->note('Another run is reading the mail.');
            }

            return Command::SUCCESS;
        }

        try {
            $report = $this->run();
        } finally {
            $lock->release();
        }

        $failed = [] !== $report['errors'];

        if ($agentMode) {
            $this->writeAgentJson($output, ['tool' => 'pw:newsletter:inbox', 'result' => $failed ? 'failed' : 'done'] + $report);

            return $failed ? Command::FAILURE : Command::SUCCESS;
        }

        foreach ($report['errors'] as $error) {
            $io->error($error);
        }

        $io->writeln(\sprintf(
            '%d message(s) read: %d draft(s), %d ignored, %d failed. %d preview(s) sent, %d waiting, %d undelivered.',
            $report['scanned'],
            $report['drafts'],
            $report['ignored'],
            $report['failed'],
            $report['previews'],
            $report['waiting'],
            $report['undelivered'],
        ));

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }

    /** @return array{scanned: int, drafts: int, ignored: int, failed: int, previews: int, waiting: int, undelivered: int, errors: list<string>} */
    private function run(): array
    {
        $total = ['scanned' => 0, 'drafts' => 0, 'ignored' => 0, 'failed' => 0];
        $errors = [];

        foreach ($this->inboxes->slugs() as $slug) {
            try {
                foreach ($this->read($slug) as $counter => $count) {
                    $total[$counter] += $count;
                }
            } catch (InvalidArgumentException|RuntimeException $exception) {
                // One mailbox out of reach leaves the others, and the previews, alone.
                $errors[] = $slug.': '.$exception->getMessage();
            }
        }

        return $total + $this->previewSender->sendDue() + ['errors' => $errors];
    }

    /** @return array{scanned: int, drafts: int, ignored: int, failed: int} */
    private function read(string $slug): array
    {
        if (! class_exists(ClientManager::class) || ! class_exists(HtmlConverter::class)) {
            throw new InvalidArgumentException('Newsletters written by email need `composer require webklex/php-imap league/html-to-markdown`.');
        }

        $audience = $this->audienceRepository->findOneBy(['slug' => $slug]);
        if (! $audience instanceof Audience) {
            throw new InvalidArgumentException('No audience has this slug.');
        }

        return $this->importer->import($this->inboxes->source($slug), $audience, $this->inboxes->senders($slug));
    }
}
