<?php

declare(strict_types=1);

use App\Kernel;
use Pushword\Core\Entity\Page;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Flat\Sync\SyncStateManager;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

$runId = getenv('TEST_RUN_ID');
if (false === $runId || ! str_starts_with($runId, 'editor-')) {
    throw new RuntimeException('Start this server through the Playwright configuration.');
}

require __DIR__.'/../../../core/tests/bootstrap.php';

$kernel = new Kernel('test', true);
$kernel->boot();
$entityManager = $kernel->getContainer()->get('doctrine.orm.default_entity_manager');
$pages = [];
$workers = (int) (getenv('PW_EDITOR_WORKERS') ?: 1);
foreach (['chrome', 'msedge', 'firefox', 'chrome-mobile'] as $browser) {
    for ($worker = 0; $worker < $workers; ++$worker) {
        $page = new Page();
        $page->host = 'admin-block-editor.test';
        $page->locale = 'en';
        $page->slug = 'browser-'.$browser.'-'.$worker;
        $page->h1 = 'Browser '.$browser.' '.$worker;
        $page->mainContent = '{"blocks":[{"type":"paragraph","data":{"text":"Baseline"}}]}';
        $entityManager->persist($page);
        $entityManager->flush();
        $pages[$browser.':'.$worker] = '/admin/page/'.$page->id.'/edit';
    }
}

// The content of the demo was never synced: its alert would sit on top of every page and shift what is measured.
$syncState = $kernel->getContainer()->get('test.service_container')->get(SyncStateManager::class);
foreach ($kernel->getContainer()->get('test.service_container')->get(SiteRegistry::class)->getHosts() as $host) {
    $syncState->recordExport('page', $host);
}

$application = new Application($kernel);
$application->setAutoExit(false);
$status = $application->run(new ArrayInput([
    'command' => 'assets:install', '--symlink' => true, '--relative' => true,
]), new ConsoleOutput());
if (0 !== $status) {
    exit($status);
}

$directory = sys_get_temp_dir().'/com.github.pushword.pushword/tests/'.$runId;
$filesystem = new Filesystem();
$filesystem->dumpFile($directory.'/browser-pages.json', json_encode($pages, \JSON_THROW_ON_ERROR));
$kernel->shutdown();

$publicDirectory = realpath(__DIR__.'/../../../dev-app/public');
if (false === $publicDirectory) {
    throw new RuntimeException('The dev app public directory is missing.');
}

$server = new Process([\PHP_BINARY, '-dopcache.enable_cli=1', '-dvariables_order=EGPCS', '-S', '127.0.0.1:9079', '-t', $publicDirectory], $publicDirectory, timeout: null);
register_shutdown_function(static function () use ($server, $filesystem, $directory): void {
    $server->stop();
    $filesystem->remove($directory);
});
pcntl_async_signals(true);
pcntl_signal(\SIGTERM, static function (): never { exit; });
pcntl_signal(\SIGINT, static function (): never { exit; });
exit($server->run(static function (string $type, string $output) use ($filesystem): void {
    $resultsDirectory = '1' === getenv('PW_EDITOR_WINDOWS') ? 'test-results-windows' : 'test-results';
    $filesystem->appendToFile(__DIR__.'/../../'.$resultsDirectory.'/server.log', $output);
}));
