<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Event;

use PHPUnit\Framework\TestCase;
use Pushword\Newsletter\Entity\Audience;
use Pushword\Newsletter\Event\PreviewAutomation;

final class PreviewAutomationTest extends TestCase
{
    public function testPreviewWithoutFormContextDefaultsToTheFirstStepAndAudienceSite(): void
    {
        $preview = new PreviewAutomation('booking', new Audience());

        self::assertSame([], $preview->hosts);
        self::assertSame(0, $preview->stepPosition);
    }
}
