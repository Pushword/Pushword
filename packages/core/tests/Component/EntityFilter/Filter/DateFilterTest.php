<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Component\EntityFilter\Filter;

use Pushword\Core\Component\EntityFilter\Filter\Date;
use Pushword\Core\Site\SiteRegistry;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DateFilterTest extends KernelTestCase
{
    public function testNoFormatterIsCreatedForOrdinaryText(): void
    {
        self::bootKernel();
        $filter = new Date(self::getContainer()->get(SiteRegistry::class));
        $text = 'A date without a shortcode (2026).';
        self::assertSame($text, $filter->convertDateShortCode($text));
        self::assertSame([], new ReflectionProperty(Date::class, 'formatterCache')->getValue($filter));
        self::assertSame('Year '.date('Y'), $filter->convertDateShortCode('Year DaTe("%Y")'));
    }
}
