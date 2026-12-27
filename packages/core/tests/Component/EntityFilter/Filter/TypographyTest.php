<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Component\EntityFilter\Filter;

use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Pushword\Core\Component\EntityFilter\Filter\Typography;
use Pushword\Core\Component\EntityFilter\Manager;
use Pushword\Core\Entity\Page;
use Pushword\Core\Service\Typographer;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Core\Template\TemplateResolver;
use ReflectionClass;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Twig\Environment as Twig;
use Twig\Loader\FilesystemLoader;

final class TypographyTest extends TestCase
{
    private function createFilter(string $siteLocale = 'en', ?CacheItemPoolInterface $cache = null): Typography
    {
        $params = new ParameterBag(['kernel.project_dir' => sys_get_temp_dir()]);
        $templateResolver = new TemplateResolver(new Twig(new FilesystemLoader()), new ArrayAdapter());

        $siteRegistry = new SiteRegistry(
            ['localhost' => [
                'hosts' => ['localhost'],
                'base_url' => 'https://localhost',
                'name' => 'Test',
                'locale' => $siteLocale,
                'locales' => [$siteLocale],
                'template' => '@Pushword',
            ]],
            $templateResolver,
            $params,
        );

        return new Typography(new Typographer(), $siteRegistry, $cache);
    }

    private function createManagerStub(): Manager
    {
        return new ReflectionClass(Manager::class)->newInstanceWithoutConstructor();
    }

    public function testUsesPageLocale(): void
    {
        $page = new Page();
        $page->host = 'localhost';
        $page->locale = 'fr';

        $result = $this->createFilter()->apply("<p>l'ami : oui</p>", $page, $this->createManagerStub());

        self::assertSame("<p>l’ami\u{A0}: oui</p>", $result);
    }

    public function testFallsBackToSiteLocale(): void
    {
        $page = new Page();
        $page->host = 'localhost';

        $result = $this->createFilter('fr')->apply('ok !', $page, $this->createManagerStub());

        self::assertSame("ok\u{202F}!", $result);
    }

    public function testALongTextIsFixedOnceForEachLocale(): void
    {
        $cache = new ArrayAdapter();
        $filter = $this->createFilter(cache: $cache);
        $text = str_repeat('a', 8192);
        $page = new Page();
        $page->host = 'localhost';

        $page->locale = 'fr';
        self::assertSame($text."\u{202F}!", $filter->apply($text.' !', $page, $this->createManagerStub()));
        self::assertCount(1, $cache->getValues());

        $page->locale = 'en';
        self::assertSame($text.'!', $filter->apply($text.' !', $page, $this->createManagerStub()));
        self::assertCount(2, $cache->getValues());

        $page->locale = 'fr';
        foreach (array_keys($cache->getValues()) as $key) {
            $cache->save($cache->getItem($key)->set('from the cache'));
        }

        self::assertSame('from the cache', $filter->apply($text.' !', $page, $this->createManagerStub()));
        self::assertSame($text."\u{202F}?", $filter->apply($text.' ?', $page, $this->createManagerStub()));
        self::assertSame("oui\u{202F}!", $filter->apply('oui !', $page, $this->createManagerStub()));
        self::assertCount(3, $cache->getValues(), 'A short text costs less to fix than to look up.');
    }

    public function testCachingStartsAtEightKibibytes(): void
    {
        $cache = new ArrayAdapter();
        $filter = $this->createFilter(cache: $cache);
        $page = new Page();
        $page->host = 'localhost';

        $filter->apply(str_repeat('a', 8191), $page, $this->createManagerStub());
        self::assertCount(0, $cache->getValues());

        $filter->apply(str_repeat('a', 8192), $page, $this->createManagerStub());
        self::assertCount(1, $cache->getValues());
    }

    public function testNonStringAndEmptyPassthrough(): void
    {
        $filter = $this->createFilter();
        $page = new Page();
        $page->host = 'localhost';

        self::assertSame('', $filter->apply('', $page, $this->createManagerStub()));
        self::assertSame(3, $filter->apply(3, $page, $this->createManagerStub()));
        self::assertNull($filter->apply(null, $page, $this->createManagerStub()));
    }
}
