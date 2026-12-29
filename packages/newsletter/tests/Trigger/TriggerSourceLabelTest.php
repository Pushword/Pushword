<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Trigger;

use PHPUnit\Framework\TestCase;
use Pushword\Newsletter\Trigger\TriggerSourceLabel;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

final class TriggerSourceLabelTest extends TestCase
{
    public function testASourceGoesByItsTranslationOrByItsName(): void
    {
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['newsletter.automation.source.booking' => 'Confirmed booking'], 'en');
        $translator->addResource('array', ['newsletter.automation.source.booking' => 'Réservation confirmée'], 'fr');

        self::assertSame('Confirmed booking', new TriggerSourceLabel('booking')->trans($translator));
        self::assertSame('Réservation confirmée', new TriggerSourceLabel('booking')->trans($translator, 'fr'));
        self::assertSame('departure_advice', new TriggerSourceLabel('departure_advice')->trans($translator));
    }
}
