<?php

declare(strict_types=1);

namespace Pushword\Admin\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Config\Option\EA;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Admin\Controller\MediaCrudController;
use Pushword\Admin\Controller\PageCrudController;
use Pushword\Admin\Tests\AbstractAdminTestClass;
use Pushword\Core\Repository\MediaRepository;
use Pushword\Core\Tests\Perf\QueryCountingTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

#[Group('integration')]
final class MediaFilterMetadataTest extends AbstractAdminTestClass
{
    use QueryCountingTrait;

    /** @return iterable<string, array{class-string|null, string, array<string, mixed>, int}> */
    public static function requests(): iterable
    {
        yield 'unfiltered index' => [MediaCrudController::class, 'index', [], 0];
        yield 'search' => [MediaCrudController::class, 'index', ['query' => 'logo'], 0];
        yield 'media edit' => [MediaCrudController::class, 'edit', [], 0];
        yield 'page association with host filter' => [PageCrudController::class, 'edit', ['filters' => ['host' => ['value' => 'localhost.dev']]], 0];
        yield 'page association with tag filter' => [PageCrudController::class, 'edit', ['filters' => ['tags' => ['value' => ['logo']]]], 0];
        yield 'filter dialog' => [MediaCrudController::class, 'renderFilters', [], 5];
        yield 'no request' => [null, 'index', [], 5];
        yield 'legacy filter URL' => [MediaCrudController::class, 'renderFilters', [EA::CRUD_CONTROLLER_FQCN => MediaCrudController::class, EA::CRUD_ACTION => 'renderFilters'], 5];
        yield 'media subclass filter dialog' => [MediaFilterMetadataChildController::class, 'renderFilters', [], 5];
        yield 'applied MIME filter' => [MediaCrudController::class, 'index', ['filters' => ['mimeType' => ['comparison' => '=', 'value' => ['image/png']]]], 3];
        yield 'applied ratio filter' => [MediaCrudController::class, 'index', ['filters' => ['ratioLabel' => ['comparison' => '=', 'value' => ['16:9']]]], 3];
        yield 'applied dimensions filter' => [MediaCrudController::class, 'index', ['filters' => ['dimensionIntFilter' => ['comparison' => '>=', 'value' => 1200]]], 0];
        yield 'applied media tag filter' => [MediaCrudController::class, 'index', ['filters' => ['tags' => ['logo']]], 1];
        yield 'applied page tag filter' => [MediaCrudController::class, 'index', ['filters' => ['pageTags' => ['logo']]], 1];
    }

    /**
     * @param class-string|null    $controller
     * @param array<string, mixed> $query
     */
    #[DataProvider('requests')]
    public function testChoicesAreOnlyLoadedForTheMediaFilterForm(?string $controller, string $action, array $query, int $expectedQueries): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $stack = $container->get(RequestStack::class);
        if (null !== $controller) {
            $request = new Request($query);
            if (! isset($query[EA::CRUD_CONTROLLER_FQCN])) {
                $request->attributes->set(EA::CRUD_CONTROLLER_FQCN, $controller);
                $request->attributes->set(EA::CRUD_ACTION, $action);
            }
            $stack->push($request);
        }

        $crud = $container->get(MediaCrudController::class);
        $repository = $container->get(MediaRepository::class);
        $repository->reset();
        $this->startCountingQueries($container->get(EntityManagerInterface::class)->getConnection());

        try {
            $filters = null;
            $queries = $this->countQueries(static function () use ($crud, &$filters): void {
                $filters = $crud->configureFilters(Filters::new());
            });

            self::assertSame($expectedQueries, $queries);
            self::assertNotNull($filters);
            self::assertArrayHasKey('alt', $filters->getAsDto()->all());
            self::assertSame($expectedQueries >= 3, isset($filters->getAsDto()->all()['mimeType']));
        } finally {
            $this->stopCountingQueries();
            if (null !== $controller) {
                $stack->pop();
            }
        }
    }

    public function testTheFilterDialogStillOffersItsChoicesAndValidatesSelection(): void
    {
        $client = $this->loginUser();
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $original = $connection->fetchAssociative('SELECT tags, page_tags FROM media WHERE id = 1');
        self::assertIsArray($original);
        $connection->update('media', ['tags' => '["picker-metadata-test"]', 'page_tags' => '["picker-page-tag-test"]'], ['id' => 1]);

        try {
            $crawler = $client->request(Request::METHOD_GET, '/admin/media/render-filters');
            self::assertResponseIsSuccessful();
            self::assertGreaterThan(0, $crawler->filter('select[name="filters[mimeType][value][]"] option')->count());
            self::assertCount(1, $crawler->filter('select[name="filters[tags][]"] option[value="picker-metadata-test"]'));
            self::assertCount(1, $crawler->filter('select[name="filters[pageTags][]"] option[value="picker-page-tag-test"]'));

            $client->request(Request::METHOD_GET, '/admin/media', ['filters' => ['mimeType' => ['comparison' => '=', 'value' => ['image/png']]]]);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('.media-mosaic__card');
            self::assertSelectorExists('.media-mosaic__meta dd:contains("image/png")');
            self::assertSelectorNotExists('.media-mosaic__meta dd:contains("image/jpeg")');
        } finally {
            $connection->update('media', $original, ['id' => 1]);
        }
    }
}

final class MediaFilterMetadataChildController extends MediaCrudController
{
}
