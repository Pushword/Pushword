<?php

declare(strict_types=1);

namespace Pushword\Flat\Tests\Controller\Admin;

use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Pushword\Admin\Menu\AdminMenuItemsEvent;
use Pushword\Admin\Tests\AbstractAdminTestClass;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Flat\EventSubscriber\GitStatusAdminMenuItemSubscriber;
use Pushword\Flat\FlatFileContentDirFinder;
use Pushword\Flat\Service\FlatLockManager;
use Pushword\Flat\Service\GitAutoCommitter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;

#[Group('integration')]
final class GitStatusControllerTest extends AbstractAdminTestClass
{
    /**
     * The history dates go through format_datetime — an int timestamp in, a
     * locale-formatted string out.
     */
    public function testTheHistoryTableRendersItsDates(): void
    {
        $client = $this->loginUser();
        $client->catchExceptions(false);

        $varDir = self::getContainer()->getParameter('pw.var_dir');
        new Filesystem()->dumpFile($varDir.'/git-autocommit-status.json', json_encode([[
            'timestamp' => 1754300000,
            'success' => true,
            'steps' => [['command' => 'git commit', 'success' => true, 'output' => '']],
        ]], \JSON_THROW_ON_ERROR));

        $crawler = $client->request(Request::METHOD_GET, '/admin/git-status');

        self::assertResponseIsSuccessful();
        $dateCell = $crawler->filter('tbody td')->first()->text();
        self::assertMatchesRegularExpression('#\d{1,2}/\d{1,2}/\d{2}.*\d{1,2}:\d{2}:\d{2}#', $dateCell);
    }

    /** The screen refuses an editor, so their menu must not lead to it. */
    public function testTheMenuItemAsksForTheRoleOfItsScreen(): void
    {
        self::createClient();
        $committer = new GitAutoCommitter(
            true,
            self::getContainer()->get(FlatFileContentDirFinder::class),
            self::getContainer()->get(FlatLockManager::class),
            self::getContainer()->get(SiteRegistry::class),
            new NullLogger(),
            sys_get_temp_dir(),
        );
        $event = new AdminMenuItemsEvent();
        new GitStatusAdminMenuItemSubscriber($committer, self::getContainer()->get(RouterInterface::class))->onMenuItems($event);

        self::assertSame('ROLE_PUSHWORD_ADMIN', $event->getItems()[0]['item']->getAsDto()->getPermission());
    }
}
