<?php

declare(strict_types=1);

namespace Pushword\Repurpose\Tests\Model;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/** The history names a field with these words, so one added to the schema needs its own. */
final class SpecWordingTest extends TestCase
{
    private const string SOURCE = __DIR__.'/../../src/';

    /** Shown as the studio shows them: a pattern, a network and a format go by their own name. */
    private const array OWN_NAMES = ['background', 'format', 'network', 'template'];

    #[TestWith(['en'])]
    #[TestWith(['fr'])]
    public function testEveryFieldAndValueOfACarouselHasItsWords(string $locale): void
    {
        /** @var array<string, string> $words */
        $words = Yaml::parseFile(self::SOURCE.'translations/messages.'.$locale.'.yaml');
        $keys = [];
        foreach ($this->fields() as $field => $values) {
            // Slides are numbered instead of named.
            if ('slides' !== $field) {
                $keys[] = 'repurposeField'.ucfirst($field);
            }

            foreach (\in_array($field, self::OWN_NAMES, true) ? [] : $values as $value) {
                $keys[] = ('status' === $field ? 'repurposeStatus' : 'repurposeWord').str_replace(' ', '', ucwords(str_replace('-', ' ', $value)));
            }
        }

        self::assertContains('repurposeWordIntroOutro', $keys);
        self::assertSame([], array_values(array_filter($keys, static fn (string $key): bool => '' === ($words[$key] ?? ''))));
    }

    /** @return array<string, list<string>> each field of the schema => the values it offers */
    private function fields(): array
    {
        $fields = [];
        $read = static function (mixed $node) use (&$read, &$fields): void {
            if (! \is_array($node)) {
                return;
            }

            foreach (\is_array($node['properties'] ?? null) ? $node['properties'] : [] as $field => $definition) {
                $values = \is_array($definition) && \is_array($definition['enum'] ?? null) ? $definition['enum'] : [];
                $fields[(string) $field] = [...$fields[$field] ?? [], ...array_values(array_filter($values, is_string(...)))];
            }

            array_walk($node, $read);
        };
        $read(json_decode((string) file_get_contents(self::SOURCE.'Resources/schema/carousel.schema.json'), true, flags: \JSON_THROW_ON_ERROR));

        return $fields;
    }
}
