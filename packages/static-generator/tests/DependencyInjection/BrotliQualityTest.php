<?php

declare(strict_types=1);

namespace Pushword\StaticGenerator\Tests\DependencyInjection;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Pushword\Core\Site\SiteConfig;
use Pushword\StaticGenerator\DependencyInjection\Configuration;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

final class BrotliQualityTest extends TestCase
{
    public function testOmittedQualityUsesTheDefault(): void
    {
        self::assertSame(10, Configuration::brotliQuality(new SiteConfig(new ParameterBag(), [], true)));
    }

    #[TestWith([0])]
    #[TestWith([11])]
    public function testSiteAcceptsTheQualityLimits(int $quality): void
    {
        $site = new SiteConfig(new ParameterBag(), ['static_brotli_quality' => $quality], true);

        self::assertSame($quality, Configuration::brotliQuality($site));
    }

    #[TestWith([-1])]
    #[TestWith([12])]
    #[TestWith(['7'])]
    public function testSiteRejectsAnInvalidQuality(int|string $quality): void
    {
        $site = new SiteConfig(new ParameterBag(), ['static_brotli_quality' => $quality], true);

        $this->expectException(InvalidArgumentException::class);

        Configuration::brotliQuality($site);
    }
}
