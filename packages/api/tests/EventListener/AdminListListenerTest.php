<?php

declare(strict_types=1);

namespace Pushword\Api\Tests\EventListener;

use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\Mapping\ClassMetadata;
use EasyCorp\Bundle\EasyAdminBundle\Collection\EntityCollection;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FieldCollection;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Orm\EntityPaginatorInterface;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use PHPUnit\Framework\TestCase;
use Pushword\Api\EventListener\AdminListListener;
use Pushword\Api\Routing\AdminRoutes;
use Pushword\Core\Entity\Media;
use Pushword\Core\Entity\Page;
use Pushword\Core\Entity\User;
use ReflectionProperty;
use RoundingMode;
use stdClass;
use Stringable;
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

    public function testOtherIndexesReturnTheirDisplayedValues(): void
    {
        $user = new User();
        new ReflectionProperty(User::class, 'id')->setValue($user, 9);
        $metadata = new ClassMetadata(User::class);
        $metadata->setIdentifier(['id']);
        $entity = new EntityDto(User::class, $metadata, entityInstance: $user);
        $date = TextField::new('createdAt');
        $date->getAsDto()->setValue(new DateTimeImmutable('2026-01-02T03:04:05+00:00'));
        $email = TextField::new('email');
        $email->getAsDto()->setValue('editor@example.test');
        $related = TextField::new('pages');
        $related->getAsDto()->setValue(new ArrayCollection([1, 2]));
        $entity->setFields(new FieldCollection([$date, $email, $related]));

        $request = Request::create('/admin/user?apiView=items', server: ['HTTP_ACCEPT' => 'application/json']);
        $request->attributes->set(AdminRoutes::ORIGINAL, 'admin_user_index');
        $result = $this->respond($request, $this->listView(new EntityCollection(['user' => $entity])));

        self::assertNotNull($result);
        $data = json_decode((string) $result->getContent(), true);
        self::assertIsArray($data);
        self::assertSame([[
            'id' => 9, 'createdAt' => '2026-01-02T03:04:05+00:00', 'email' => 'editor@example.test', 'pages' => 2,
        ]], $data['items']);
    }

    public function testValuesWithoutATextFormAreNotExposed(): void
    {
        $metadata = new ClassMetadata(User::class);
        $metadata->setIdentifier(['id']);
        $entity = new EntityDto(User::class, $metadata, entityInstance: new User());
        $values = ['state' => RoundingMode::HalfEven, 'level' => Level::High, 'object' => new stdClass(), 'roles' => ['a'], 'name' => new class implements Stringable {
            public function __toString(): string
            {
                return 'Label';
            }
        }];
        $fields = [];
        foreach ($values as $property => $value) {
            $field = TextField::new($property);
            $field->getAsDto()->setValue($value);
            $fields[] = $field;
        }

        $entity->setFields(new FieldCollection($fields));

        $request = Request::create('/admin/user?apiView=items', server: ['HTTP_ACCEPT' => 'application/json']);
        $request->attributes->set(AdminRoutes::ORIGINAL, 'admin_user_index');
        $result = $this->respond($request, $this->listView(new EntityCollection(['user' => $entity])));

        self::assertNotNull($result);
        $data = json_decode((string) $result->getContent(), true);
        self::assertIsArray($data);
        self::assertSame([['id' => null, 'state' => null, 'level' => 'high', 'object' => null, 'roles' => ['a'], 'name' => 'Label']], $data['items']);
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

enum Level: string
{
    case High = 'high';
}
