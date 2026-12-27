<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Service;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Pushword\Newsletter\Service\MergeException;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;

/** Every refusal of a merge has its words, while the message stays English. */
final class MergeExceptionTest extends TestCase
{
    #[TestWith(['itself'])]
    #[TestWith(['otherAudience'])]
    #[TestWith(['oneAddress'])]
    #[TestWith(['otherPhone'])]
    public function testARefusalIsToldInWords(string $reason): void
    {
        $refusal = new MergeException($reason, 'In English.');

        self::assertSame('In English.', $refusal->getMessage());
        foreach (['de', 'en', 'fr', 'it', 'nl'] as $locale) {
            $translator = new Translator('en');
            $translator->addLoader('yaml', new YamlFileLoader());
            $translator->addResource('yaml', __DIR__.'/../../src/translations/messages.'.$locale.'.yaml', $locale);

            self::assertStringNotContainsString('newsletter.contact', $refusal->trans($translator, $locale), $locale);
        }
    }
}
