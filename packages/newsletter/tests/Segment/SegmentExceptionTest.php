<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Segment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Pushword\Newsletter\Content\PageCriteria;
use Pushword\Newsletter\Criteria\CriteriaLabel;
use Pushword\Newsletter\Segment\SegmentCriteria;
use Pushword\Newsletter\Segment\SegmentException;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;

/** A refused rule is told in the words of the condition builder, and in English to the API. */
final class SegmentExceptionTest extends TestCase
{
    /** @return iterable<string, array{class-string<SegmentCriteria|PageCriteria>, string, string, string}> */
    public static function refusedRules(): iterable
    {
        yield 'no value' => [SegmentCriteria::class, '[{"field":"tag","op":"has"}]', 'Condition 1 (Tags comprennent) : indiquez une valeur.', 'Condition #0 (tag has) needs a value.'];
        yield 'a condition of the second row' => [SegmentCriteria::class, '[{"field":"tag","op":"has","value":"a"},{"any":[{"field":"locale","op":"!="}]}]', 'Condition 2.1 (Langue n’est pas) : indiquez une valeur.', 'Condition #1.0 (locale !=) needs a value.'];
        yield 'an unnamed property' => [SegmentCriteria::class, '[{"field":"prop.","op":"=","value":"x"}]', 'Condition 1 : indiquez la clé de la propriété.', 'Condition #0: "prop." needs a property name.'];
        yield 'a duration in words' => [SegmentCriteria::class, '[{"field":"createdAt","op":"olderThan","value":"7 jours"}]', 'Condition 1 : « 7 jours » n’est pas une durée. Exemples : 90m, 6h, 7d, 2w.', 'Condition #0: "7 jours" is not a duration (expected e.g. 90m, 6h, 7d, 2w).'];
        yield 'an empty group' => [SegmentCriteria::class, '[{"any":[]}]', 'Condition 1 : ce groupe est vide.', 'Condition #0 is an empty group.'];
        yield 'not a condition' => [SegmentCriteria::class, '["tag"]', 'Condition 1 : ce n’est pas une condition valide.', 'Condition #0 is not an object.'];
        yield 'no operator' => [SegmentCriteria::class, '[{"field":"tag"}]', 'Condition 1 : il manque « op ».', 'Condition #0 is missing "op".'];
        yield 'an operator of another field' => [SegmentCriteria::class, '[{"field":"tag","op":"=","value":"x"}]', 'Condition 1 : « = » ne s’applique pas à « tag ». Opérateurs possibles : has, hasNot.', 'Condition #0: operator "=" does not apply to "tag". Allowed: has, hasNot.'];
        yield 'a field of the other rule' => [SegmentCriteria::class, '[{"field":"slug","op":"startsWith","value":"x"}]', 'Condition 1 : « slug » filtre une page, pas un contact.', 'Condition #0: "slug" filters a page, not a contact.'];
        yield 'a contact field in the rule of a page' => [PageCriteria::class, '[{"field":"confirmedAt","op":"olderThan","value":"7d"}]', 'Condition 1 : « confirmedAt » filtre un contact, pas une page.', 'Condition #0: "confirmedAt" filters a contact, not a page.'];
        yield 'a refused field' => [PageCriteria::class, '[{"field":"publishedAt","op":"=","value":"x"}]', 'Condition 1 : « publishedAt » ne peut pas être utilisé ici.', 'Condition #0: "publishedAt" cannot be used here — it is already bounded, by the trigger\'s triggerFrom and by the tick it runs in.'];
        yield 'an unknown field' => [PageCriteria::class, '[{"field":"nope","op":"=","value":"x"}]', 'Condition 1 : le champ « nope » n’existe pas. Champs possibles : slug, template, parent, ancestor, tag, prop.<clé>.', 'Condition #0: unknown field "nope". Known fields: slug, template, parent, ancestor, tag, prop.<key>.'];
        yield 'not a rule' => [SegmentCriteria::class, '{bad', 'Cette règle n’est pas une liste de conditions valide.', 'Criteria must be a JSON list of conditions.'];
    }

    /** @param class-string<SegmentCriteria|PageCriteria> $criteria */
    #[DataProvider('refusedRules')]
    public function testARefusedRuleIsToldInWords(string $criteria, string $rule, string $words, string $message): void
    {
        try {
            $criteria::fromJson($rule);
            self::fail('The rule should be refused.');
        } catch (SegmentException $segmentException) {
            self::assertSame($message, $segmentException->getMessage());
            self::assertSame($words, $segmentException->trans($this->translator('fr')));
            foreach (['de', 'en', 'it', 'nl'] as $locale) {
                self::assertStringNotContainsString('newsletter.criteria', $segmentException->trans($this->translator($locale)));
            }
        }
    }

    /** A page search is parsed by the core, which only has English for it. */
    public function testAnErrorWithoutWordsIsToldAsItIs(): void
    {
        self::assertSame('Unclosed parenthesis.', new SegmentException('Unclosed parenthesis.')->trans($this->translator('fr')));
    }

    /** A field a bundle adds without translating it goes by its own name. */
    public function testAnUntranslatedFieldKeepsItsName(): void
    {
        try {
            SegmentCriteria::fromJson('[{"field":"prop.vip","op":"="}]');
            self::fail('The rule should be refused.');
        } catch (SegmentException $segmentException) {
            self::assertSame('Condition 1 (prop.vip est) : indiquez une valeur.', $segmentException->trans($this->translator('fr')));
        }
    }

    #[TestWith(['prop.', 'Propriété personnalisée'])]
    #[TestWith(['tag', 'Tags'])]
    #[TestWith(['invoice', 'invoice'], 'a field no translation knows')]
    public function testAFieldGoesByItsNameInTheBuilder(string $field, string $name): void
    {
        self::assertSame($name, CriteriaLabel::field($field)->trans($this->translator('fr')));
    }

    private function translator(string $locale): Translator
    {
        $translator = new Translator($locale);
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', __DIR__.'/../../src/translations/messages.'.$locale.'.yaml', $locale);

        return $translator;
    }
}
