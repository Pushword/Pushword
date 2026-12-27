<?php

declare(strict_types=1);

namespace Pushword\Flat\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Network-free paths of bin/pushword-deploy: configuration discovery, argument
 * validation and the database-protection promise baked into the push excludes.
 * The rsync/ssh legs are exercised against real sites with --dry-run.
 */
final class DeployScriptTest extends TestCase
{
    private const string SCRIPT = __DIR__.'/../bin/pushword-deploy';

    private string $siteDir = '';

    protected function setUp(): void
    {
        $this->siteDir = sys_get_temp_dir().'/pushword-deploy-test-'.uniqid();
        mkdir($this->siteDir);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->siteDir);
    }

    /**
     * @param string[] $args
     */
    private function runScript(array $args, ?string $cwd = null): Process
    {
        $process = new Process(['bash', self::SCRIPT, ...$args], $cwd ?? $this->siteDir);
        $process->run();

        return $process;
    }

    public function testFailsWithoutConf(): void
    {
        $process = $this->runScript(['pull']);

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('No deploy.conf found', $process->getErrorOutput());
    }

    public function testFailsWhenConfMissesRemote(): void
    {
        file_put_contents($this->siteDir.'/deploy.conf', "REMOTE_PATH=/tmp\n");

        $process = $this->runScript(['pull']);

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('must set REMOTE and REMOTE_PATH', $process->getErrorOutput());
    }

    public function testNoModePrintsUsage(): void
    {
        $this->writeValidConf();

        $process = $this->runScript([]);

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('pushword-deploy pull', $process->getOutput());
        self::assertStringContainsString('--ship-db', $process->getOutput());
    }

    public function testUnknownOptionIsRejected(): void
    {
        $this->writeValidConf();

        $process = $this->runScript(['push', '--nuke']);

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('Unknown option: --nuke', $process->getErrorOutput());
    }

    public function testConfIsFoundUpwardFromASubdirectory(): void
    {
        file_put_contents($this->siteDir.'/deploy.conf', "REMOTE_PATH=/tmp\n");
        mkdir($this->siteDir.'/content');

        $process = $this->runScript(['pull'], $this->siteDir.'/content');

        // Reaching the REMOTE validation proves deploy.conf was found upward.
        self::assertStringContainsString('must set REMOTE and REMOTE_PATH', $process->getErrorOutput());
    }

    public function testPushAlwaysProtectsTheDatabase(): void
    {
        $this->writeValidConf();

        $process = $this->runShimmed(['push', '--dry-run']);

        $output = $process->getOutput();
        self::assertStringContainsString('--exclude=var/app.db*', $output, 'The push must always exclude the database');
        self::assertStringContainsString('--exclude=var/flat-sync/', $output, 'The push must always exclude the per-machine sync state');
        self::assertStringContainsString('[dry-run] local: php bin/console pw:flat:sync', $output, 'Dry-run must announce, not execute, the local chain');

        // Generated outputs, rebuilt by the remote chain, stay out by default.
        foreach (['static/', 'public/assets/', 'public/bundles/', 'public/media/'] as $generated) {
            self::assertStringContainsString('--exclude='.$generated, $output, $generated.' is a build output and must not travel by default');
        }
    }

    public function testPushWithDeleteAbortsUnlessConfirmed(): void
    {
        $process = $this->runGuardedPush(input: "no\n");

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('content/prod-only.md', $process->getOutput());
        self::assertStringContainsString('the push would DELETE them', $process->getOutput());
        self::assertStringContainsString('Aborted', $process->getOutput());
    }

    public function testPushWithDeleteProceedsWhenConfirmed(): void
    {
        $process = $this->runGuardedPush(input: "delete\n");

        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        self::assertStringContainsString('RSYNC', $process->getOutput(), 'The real rsync must run after confirmation');
        self::assertStringContainsString('Done: push', $process->getOutput());
    }

    public function testPushWithoutDeleteNeverPrompts(): void
    {
        // Closed stdin: any prompt would read EOF and abort — completion
        // proves DELETE=0 skips the probe entirely.
        $process = $this->runGuardedPush(input: null, delete: 0);

        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        self::assertStringContainsString('Done: push', $process->getOutput());
    }

    public function testShipDbAbortsUnlessConfirmed(): void
    {
        $this->writeOfflineConf();

        $process = $this->runShimmed(['push', '--ship-db'], input: "nope\n");

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('OVERWRITES the production database', $process->getOutput());
        self::assertStringContainsString('Aborted', $process->getOutput());
        self::assertStringNotContainsString('RSYNC', $process->getOutput(), 'Nothing may be transferred after a refusal');
    }

    public function testShipDbConfirmedSendsTheDatabaseExplicitly(): void
    {
        $this->writeOfflineConf();

        $process = $this->runShimmed(['push', '--ship-db'], input: "ship\n");

        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        self::assertStringContainsString('var/app.db user@example.invalid:/srv/site/var/app.db', $process->getOutput(), 'The database file must be sent explicitly on top of the tree');
    }

    public function testPublishSendsOnlyTheConfiguredPaths(): void
    {
        $this->writeOfflineConf();

        $process = $this->runShimmed(['publish']);

        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        self::assertStringContainsString('content media user@example.invalid:/srv/site/', $process->getOutput());
        self::assertStringContainsString("SSH user@example.invalid cd '/srv/site' &&", $process->getOutput(), 'The remote publish chain must run over ssh');
        self::assertStringNotContainsString('--exclude=.git', $process->getOutput(), 'Publish transfers named paths, not the filtered tree');
    }

    public function testPublishWithDeleteAbortsUnlessConfirmed(): void
    {
        $process = $this->runGuardedPublish(input: "no\n");

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('media/prod-only.jpg', $process->getOutput());
        self::assertStringContainsString('the publish would DELETE them', $process->getOutput());
        self::assertStringNotContainsString('SSH', $process->getOutput(), 'Nothing may reach prod after a refusal');
    }

    public function testPublishWithDeleteProceedsWhenConfirmed(): void
    {
        $process = $this->runGuardedPublish(input: "delete\n");

        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        self::assertStringContainsString('--delete --exclude=*~conflict-* content media user@example.invalid:/srv/site/', $process->getOutput());
        self::assertStringContainsString('Done: publish', $process->getOutput());
    }

    public function testDeletionPromptWithoutAnswerAborts(): void
    {
        $process = $this->runGuardedPublish(input: null);

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('Aborted', $process->getOutput());
    }

    public function testFailedProbeAborts(): void
    {
        $this->writeOfflineConf(delete: 1);

        $process = $this->runShimmed(['push'], probeExit: 255);

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('Could not list what the push would delete', $process->getErrorOutput());
        self::assertStringNotContainsString('--progress', $process->getOutput(), 'An unreachable probe proves nothing: no transfer');
    }

    public function testDeletionProbeListsWhatTheTransferWouldSend(): void
    {
        $this->writeOfflineConf(delete: 1);

        $process = $this->runShimmed(['push']);

        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        // Without the transfer's excludes the probe would report prod's database as doomed.
        $probe = (string) file_get_contents($this->siteDir.'/shims/probe.log');
        foreach (['--delete', '--exclude=var/app.db*', '--exclude=var/flat-sync/', '--exclude=vendor/', './ user@example.invalid:/srv/site/'] as $argument) {
            self::assertStringContainsString($argument, $probe);
        }
    }

    public function testDeleteWithNothingToRemoveNeverPrompts(): void
    {
        $this->writeOfflineConf(delete: 1);

        // Closed stdin: a prompt would read EOF and abort.
        $process = $this->runShimmed(['push'], probeReports: "sending incremental file list\ncontent/page.md\n");

        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        self::assertStringContainsString('Done: push', $process->getOutput());
    }

    public function testDryRunWithDeleteNeverPrompts(): void
    {
        $this->writeOfflineConf(delete: 1);

        $process = $this->runShimmed(['push', '--dry-run'], probeReports: "deleting content/prod-only.md\n");

        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        self::assertStringContainsString('content/prod-only.md', $process->getOutput(), 'The dry run still shows what would go');
        self::assertStringNotContainsString("Type 'delete'", $process->getOutput().$process->getErrorOutput());
        self::assertStringNotContainsString('Aborted', $process->getOutput());
    }

    public function testLongDeletionListIsTruncated(): void
    {
        $this->writeOfflineConf(delete: 1);
        $report = implode('', array_map(static fn (int $i): string => \sprintf("deleting content/page-%02d.md\n", $i), range(1, 25)));

        $process = $this->runShimmed(['push'], input: "no\n", probeReports: $report);

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('content/page-20.md', $process->getOutput());
        self::assertStringNotContainsString('content/page-21.md', $process->getOutput());
        self::assertStringContainsString('and 5 more', $process->getOutput());
        self::assertStringContainsString('25 file(s) exist on prod', $process->getOutput());
    }

    public function testPublishWithDeleteAcceptsASingleFilePath(): void
    {
        $this->writeOfflineConf(delete: 1, extra: "PUBLISH_PATHS=('redirects.csv')\n");
        $this->writePublishedFile('redirects.csv');

        $process = $this->runShimmed(['publish']);

        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        self::assertStringContainsString('Done: publish', $process->getOutput());
    }

    /** A fresh clone has no media/, and flat sync creates it empty: --delete would then empty prod's. */
    #[DataProvider('unpublishableMediaProvider')]
    public function testPublishWithDeleteRefusesAMissingOrEmptyPath(bool $createEmptyMedia): void
    {
        $this->writeOfflineConf(delete: 1, extra: "PRE_PUSH=('echo PRE_PUSH_RAN')\n");
        $this->writePublishedFile('content/page.md');
        if ($createEmptyMedia) {
            mkdir($this->siteDir.'/media');
        }

        $process = $this->runShimmed(['publish']);

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('media is missing or empty here', $process->getErrorOutput());
        self::assertSame('', $process->getOutput(), 'Neither the local chain nor rsync may run');
    }

    /** @return iterable<string, array{bool}> */
    public static function unpublishableMediaProvider(): iterable
    {
        yield 'missing' => [false];
        yield 'empty' => [true];
    }

    public function testDeployBranchAcceptsACleanPushedTree(): void
    {
        $this->initGitSite();

        $process = $this->runShimmed(['push']);

        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        self::assertStringContainsString('Done: push', $process->getOutput());
    }

    #[DataProvider('undeployableTreeProvider')]
    public function testDeployBranchRefusesAnyOtherTree(string $change, string $reason): void
    {
        $this->initGitSite();
        $this->shell($change);

        $process = $this->runShimmed(['push']);

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString($reason, $process->getErrorOutput());
        self::assertStringNotContainsString('RSYNC', $process->getOutput());
        self::assertSame(0, $this->runShimmed(['push', '--dry-run'])->getExitCode(), 'A dry run may inspect any tree');
    }

    /** @return iterable<string, array{string, string}> */
    public static function undeployableTreeProvider(): iterable
    {
        yield 'other branch' => ['git switch -qc wip', 'on wip, deploy from main'];
        yield 'detached head' => ['git switch -q --detach', 'on a detached HEAD, deploy from main'];
        yield 'uncommitted change' => ['echo x > new.txt', 'the working tree is not clean'];
        yield 'unpushed commit' => ['git commit -q --allow-empty -m local', 'main differs from origin/main'];
        yield 'unreachable origin' => ['git remote set-url origin ./nowhere', 'cannot fetch origin/main'];
    }

    public function testPostDeployLocalRunsEvenWhenTheRemoteChainFails(): void
    {
        $this->writeOfflineConf(extra: "REMOTE_DEPLOY='composer update && yarn build'\nPOST_DEPLOY_LOCAL=('echo OPCACHE_RESET')\n");

        $process = $this->runShimmed(['push'], sshExit: 1);

        self::assertSame(1, $process->getExitCode(), 'The push must still report the remote failure');
        self::assertStringContainsString('OPCACHE_RESET', $process->getOutput(), 'A dead remote chain may have rebuilt the container: the reset is most needed exactly then');
        self::assertStringContainsString('running POST_DEPLOY_LOCAL anyway', $process->getErrorOutput());
        self::assertStringNotContainsString('Done: push', $process->getOutput());
    }

    public function testPostDeployLocalRunsExactlyOnceOnSuccess(): void
    {
        $this->writeOfflineConf(extra: "POST_DEPLOY_LOCAL=('echo OPCACHE_RESET')\n");

        $process = $this->runShimmed(['push']);

        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        self::assertSame(1, substr_count($process->getOutput(), 'OPCACHE_RESET'), 'The disarmed failure net must not replay the chain on exit');
    }

    public function testPostDeployLocalDoesNotRunWhenThePushIsAborted(): void
    {
        $this->writeOfflineConf(delete: 1, extra: "POST_DEPLOY_LOCAL=('echo OPCACHE_RESET')\n");

        $process = $this->runShimmed(['push'], input: "no\n", probeReports: "deleting content/prod-only.md\n");

        self::assertSame(1, $process->getExitCode());
        self::assertStringNotContainsString('OPCACHE_RESET', $process->getOutput(), 'An aborted push touched nothing on prod — no reset must fire');
    }

    public function testPullDbBacksUpTheLocalDatabaseFirst(): void
    {
        $this->writeOfflineConf();
        mkdir($this->siteDir.'/var');
        file_put_contents($this->siteDir.'/var/app.db', 'local data');

        $process = $this->runShimmed(['pull-db']);

        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        $backups = glob($this->siteDir.'/var/app.db.before-pull-*') ?: [];
        self::assertCount(1, $backups, 'The local database must be backed up before being overwritten');
        self::assertSame('local data', file_get_contents($backups[0]));
    }

    /**
     * Push against an rsync shim: the --dry-run probe reports one prod-only
     * file, the real invocation prints its arguments.
     */
    private function runGuardedPush(?string $input, int $delete = 1): Process
    {
        $this->writeOfflineConf($delete);

        return $this->runShimmed(['push'], input: $input, probeReports: "deleting content/prod-only.md\n");
    }

    private function runGuardedPublish(?string $input): Process
    {
        $this->writeOfflineConf(delete: 1);
        $this->writePublishedFile('content/page.md');
        $this->writePublishedFile('media/photo.jpg');

        return $this->runShimmed(['publish'], input: $input, probeReports: "deleting media/prod-only.jpg\n");
    }

    private function writePublishedFile(string $path): void
    {
        new Filesystem()->dumpFile($this->siteDir.'/'.$path, 'x');
    }

    /** A site on main, committed and pushed to a local bare origin. */
    private function initGitSite(): void
    {
        $this->writeOfflineConf(extra: "DEPLOY_BRANCH=main\n");
        $this->shell(<<<'BASH'
            printf '/shims/\n/origin.git/\n' > .gitignore
            git init -q -b main . && git init -q --bare -b main origin.git
            git config user.email test@example.invalid && git config user.name Test
            git add . && git commit -qm init
            git remote add origin ./origin.git && git push -q origin main
            BASH);
    }

    private function shell(string $commands): void
    {
        Process::fromShellCommandline('set -e; '.$commands, $this->siteDir)->mustRun();
    }

    /**
     * Run the script against rsync/ssh shims printing their arguments — fully
     * offline. A --dry-run rsync invocation logs its arguments to probe.log, prints
     * $probeReports and, when $probeExit is not 0, fails with it.
     *
     * @param string[] $args
     */
    private function runShimmed(array $args, ?string $input = null, string $probeReports = '', int $sshExit = 0, int $probeExit = 0): Process
    {
        if (! is_dir($this->siteDir.'/shims')) {
            mkdir($this->siteDir.'/shims');
            file_put_contents($this->siteDir.'/shims/rsync', <<<BASH
                #!/bin/bash
                dry=0
                for a in "\$@"; do
                    if [[ \$a == --dry-run ]]; then dry=1; fi
                done
                if [[ \$dry == 1 ]]; then
                    echo "\$@" >> "\$(dirname "\$0")/probe.log"
                    printf '%s' '{$probeReports}'
                    if [[ {$probeExit} != 0 ]]; then exit {$probeExit}; fi
                fi
                echo RSYNC "\$@"
                BASH);
            chmod($this->siteDir.'/shims/rsync', 0o755);
            file_put_contents($this->siteDir.'/shims/ssh', "#!/bin/bash\necho SSH \"\$@\"\nexit {$sshExit}\n");
            chmod($this->siteDir.'/shims/ssh', 0o755);
        }

        $process = new Process(
            ['bash', self::SCRIPT, ...$args],
            $this->siteDir,
            ['PATH' => $this->siteDir.'/shims:'.getenv('PATH')],
            $input,
        );
        $process->run();

        return $process;
    }

    private function writeOfflineConf(int $delete = 0, string $extra = ''): void
    {
        file_put_contents(
            $this->siteDir.'/deploy.conf',
            "REMOTE=user@example.invalid\nREMOTE_PATH=/srv/site\nDELETE={$delete}\nPRE_PUSH=()\n".$extra,
        );
    }

    private function writeValidConf(): void
    {
        file_put_contents(
            $this->siteDir.'/deploy.conf',
            "REMOTE=user@example.invalid\nREMOTE_PATH=/srv/site\n",
        );
    }
}
