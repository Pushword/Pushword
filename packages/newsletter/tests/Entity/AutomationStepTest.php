<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Entity;

use PHPUnit\Framework\TestCase;
use Pushword\Newsletter\Entity\AutomationStep;

final class AutomationStepTest extends TestCase
{
    public function testEditorNumbersKeepTheExistingDeliveryPositions(): void
    {
        $step = new AutomationStep();
        self::assertSame(1, $step->sequenceNumber);
        self::assertSame('Email 1', (string) $step);
        $step->sequenceNumber = 4;
        self::assertSame(3, $step->position);
        $step->position = 1;
        self::assertSame(2, $step->sequenceNumber);
        $step->subject = 'Welcome';
        self::assertSame('Welcome', (string) $step);
    }

    public function testAnEmptyLayoutFollowsTheAudience(): void
    {
        $step = new AutomationStep();
        $step->emailLayout = 'framed';
        self::assertSame('framed', $step->emailLayout);
        $step->emailLayout = '';
        self::assertNull($step->emailLayout);
    }

    public function testARevisionSavedBeforeLayoutsExistedFollowsTheAudience(): void
    {
        $saved = ['id' => 1, 'utmId' => null, 'position' => 0, 'delayMinutes' => 0, 'subject' => 'Welcome', 'bodyMarkdown' => ''];
        self::assertNull(AutomationStep::fromRevision($saved)->emailLayout);
        self::assertSame('personal', AutomationStep::fromRevision($saved + ['emailLayout' => 'personal'])->emailLayout);
    }
}
