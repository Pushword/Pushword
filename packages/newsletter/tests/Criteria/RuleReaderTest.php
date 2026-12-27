<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Tests\Criteria;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Pushword\Newsletter\Content\PageCriteria;
use Pushword\Newsletter\Controller\CriteriaController;
use Pushword\Newsletter\Criteria\CriteriaVocabulary;
use Pushword\Newsletter\Criteria\RuleReader;
use Pushword\Newsletter\Segment\SegmentCriteria;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Group('integration')]
final class RuleReaderTest extends KernelTestCase
{
    private RuleReader $rules;

    protected function setUp(): void
    {
        $this->speak('en');
        $this->rules = self::getContainer()->get(RuleReader::class);
    }

    /** @param array<mixed> $rule */
    #[TestWith([[], 'No condition — everything matches.'])]
    #[TestWith([[['field' => 'tag', 'op' => 'has', 'value' => 'hike']], 'Tags include “hike”'])]
    #[TestWith([[['field' => 'locale', 'op' => '!=', 'value' => 'en'], ['field' => 'email', 'op' => 'isSet']], 'Language is not “en” and Email has a value'])]
    #[TestWith([['any' => [['field' => 'createdAt', 'op' => 'olderThan', 'value' => '1w'], ['field' => 'createdAt', 'op' => 'newerThan', 'value' => '90m']]], 'Sign-up date goes back more than 1 week or Sign-up date goes back less than 90 minutes'])]
    #[TestWith([[['field' => 'prop.level', 'op' => '=', 'value' => '3'], ['any' => [['field' => 'locale', 'op' => '=', 'value' => 'fr'], ['field' => 'tag', 'op' => 'hasNot', 'value' => 'off']]]], 'Property “level” is “3” and (Language is “fr” or Tags do not include “off”)'])]
    #[TestWith([[['field' => 'tag', 'op' => 'has', 'value' => 'a'], ['any' => [['field' => 'locale', 'op' => '=', 'value' => 'fr']]]], 'Tags include “a” and Language is “fr”'], 'a group of one needs no parentheses')]
    public function testARuleReadsAsASentence(array $rule, string $sentence): void
    {
        self::assertSame($sentence, $this->rules->read(CriteriaController::SIDE_CONTACT, $rule));
    }

    public function testARuleOfAPublicationReadsInItsOwnLanguage(): void
    {
        $rule = [['field' => 'ancestor', 'op' => '=', 'value' => 'blog']];

        self::assertSame('Section is “blog”', $this->rules->read(CriteriaController::SIDE_TRIGGER, $rule, 'page'));
        self::assertNull($this->rules->read(CriteriaController::SIDE_CONTACT, $rule), 'a contact has no section');
        self::assertNull($this->rules->read(CriteriaController::SIDE_TRIGGER, $rule, 'gone'), 'nothing answers to that source any more');
        self::assertNull($this->rules->read('elsewhere', $rule));
    }

    #[TestWith(['de'])]
    #[TestWith(['en'])]
    #[TestWith(['fr'])]
    #[TestWith(['it'])]
    #[TestWith(['nl'])]
    public function testEveryFieldAndOperatorHasItsWords(string $locale): void
    {
        $this->speak($locale);
        $vocabulary = self::getContainer()->get(CriteriaVocabulary::class);
        $unnamed = [];
        foreach ([SegmentCriteria::class, PageCriteria::class] as $language) {
            foreach ([...$language::FIELD_OPERATORS, 'prop.' => $language::PROP_OPERATORS] as $field => $operators) {
                foreach ([$field => $vocabulary->fieldLabel($field), ...array_combine($operators, array_map($vocabulary->operatorLabel(...), $operators))] as $name => $label) {
                    if ($label === $name) {
                        $unnamed[] = $name;
                    }
                }
            }
        }

        self::assertSame([], $unnamed);
        self::assertSame('weather', $vocabulary->fieldLabel('weather'), 'a language of a site keeps its own names until it translates them');
        self::assertSame('near', $vocabulary->operatorLabel('near'));
    }

    private function speak(string $locale): void
    {
        self::getContainer()->get(TranslatorInterface::class)->setLocale($locale);
    }
}
