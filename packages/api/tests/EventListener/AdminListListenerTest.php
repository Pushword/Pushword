<?php

declare(strict_types=1);

namespace Pushword\Api\Tests\EventListener;

use Doctrine\ORM\Mapping\ClassMetadata;
use EasyCorp\Bundle\EasyAdminBundle\Collection\EntityCollection;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Orm\EntityPaginatorInterface;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use PHPUnit\Framework\TestCase;
use Pushword\Api\EventListener\AdminListListener;
use Pushword\Api\Routing\AdminRoutes;
use Pushword\Core\Entity\Media;
use Pushword\Core\Entity\Page;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ViewEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class AdminListListenerTest extends TestCase
{
    public function testIndexSerializesOnlyVisibleRowsInControllerOrder(): void
    {
        $page = new Page();
        $page->host = 'cms.test';
        $page->slug = 'first';
        $page->h1 = 'Title';
        $metadata = new ClassMetadata(Page::class);
        $visible = new EntityDto(Page::class, $metadata, entityInstance: $page);
        $hidden = new EntityDto(Page::class, $metadata, entityInstance: new Page());
        $hidden->markAsInaccessible();
        $request = Request::create('/admin/page?apiView=items', server: ['HTTP_ACCEPT' => 'application/json']);
        $request->attributes->set(AdminRoutes::ORIGINAL, 'admin_page_index');
        $result = $this->respond($request, $this->listView(new EntityCollection(['hidden' => $hidden, 'visible' => $visible])));
        self::assertNotNull($result);
        self::assertSame([
            'route' => 'admin_page_index',
            'items' => [['id' => null, 'host' => 'cms.test', 'slug' => 'first', 'h1' => 'Title']],
            'page' => 3, 'per_page' => 10, 'total' => 22,
        ], json_decode((string) $result->getContent(), true));

        $request->attributes->set(AdminRoutes::ORIGINAL, 'admin_media_index');
        $media = new Media()->setFileName('trail.jpg');
        $file = new EntityDto(Media::class, new ClassMetadata(Media::class), entityInstance: $media);
        $result = $this->respond($request, $this->listView(new EntityCollection(['file' => $file])));
        self::assertNotNull($result);
        self::assertSame([
            'route' => 'admin_media_index',
            'items' => [['id' => null, 'filename' => 'trail.jpg']],
            'page' => 3, 'per_page' => 10, 'total' => 22,
        ], json_decode((string) $result->getContent(), true));
    }

    public function testOnlyOptedInApiListsWithAPaginatorSkipRendering(): void
    {
        $request = Request::create('/admin/page?apiView=items', server: ['HTTP_ACCEPT' => 'application/json']);
        $view = $this->listView(new EntityCollection());
        self::assertNull($this->respond($request, $view));
        $request->attributes->set(AdminRoutes::ORIGINAL, 'admin_user_index');
        self::assertNull($this->respond($request, $view));
        $request->attributes->set(AdminRoutes::ORIGINAL, 'admin_page_index');
        self::assertNull($this->respond($request, []));
        self::assertNull($this->respond($request, KeyValueStore::new(['entities' => new EntityCollection(), 'calendarView' => true])));
        self::assertNull($this->respond($request, KeyValueStore::new(['paginator' => $view->get('paginator')])));
        self::assertNotNull($this->respond($request, $view));
        $request = Request::create('/admin/page?apiView=items', server: ['HTTP_ACCEPT' => 'text/html']);
        $request->attributes->set(AdminRoutes::ORIGINAL, 'admin_page_index');
        self::assertNull($this->respond($request, $view));
        $request = Request::create('/admin/page', server: ['HTTP_ACCEPT' => 'application/json']);
        $request->attributes->set(AdminRoutes::ORIGINAL, 'admin_page_index');
        self::assertNull($this->respond($request, $view));
    }

    private function listView(EntityCollection $entities): KeyValueStore
    {
        $paginator = self::createStub(EntityPaginatorInterface::class);
        $paginator->method('getCurrentPage')->willReturn(3);
        $paginator->method('getPageSize')->willReturn(10);
        $paginator->method('getNumResults')->willReturn(22);

        return KeyValueStore::new(['entities' => $entities, 'paginator' => $paginator]);
    }

    private function respond(Request $request, mixed $result): ?Response
    {
        $event = new ViewEvent(self::createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $result);
        new AdminListListener()($event);

        return $event->getResponse();
    }
}
