<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Criteria;

use Pushword\Core\Query\Condition;
use Pushword\Core\Query\Conjunction;
use Pushword\Core\Query\Group;
use Pushword\Newsletter\Controller\CriteriaController;
use Pushword\Newsletter\Segment\SegmentCriteria;
use Pushword\Newsletter\Segment\SegmentException;
use Pushword\Newsletter\Trigger\TriggerSourceRegistry;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Tells a stored rule in a sentence, with the words the condition builder offers
 * ({@see CriteriaVocabulary}), wherever a rule is read rather than edited.
 */
final readonly class RuleReader
{
    private const array DURATION_UNITS = ['m' => 'durationMinutes', 'h' => 'durationHours', 'd' => 'durationDays', 'w' => 'durationWeeks'];

    public function __construct(
        private TriggerSourceRegistry $sources,
        private CriteriaVocabulary $vocabulary,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * Which vocabulary a rule is written in: the source's own for the trigger,
     * the contact language for the rules that select who receives.
     *
     * @return class-string<AbstractCriteria>|null null when nothing answers to the source's name
     */
    public function languageOf(string $side, string $source): ?string
    {
        return match ($side) {
            CriteriaController::SIDE_CONTACT => SegmentCriteria::class,
            CriteriaController::SIDE_TRIGGER => $this->sources->find($source)?->criteria(),
            default => null,
        };
    }

    /**
     * @param array<mixed> $rule
     *
     * @return string|null null when the language no longer reads this rule
     */
    public function read(string $side, array $rule, string $source = ''): ?string
    {
        $language = $this->languageOf($side, $source);
        if (null === $language) {
            return null;
        }

        try {
            $group = $language::normalize($rule);
        } catch (SegmentException) {
            return null;
        }

        return $group instanceof Group ? $this->group($language, $group) : $this->word('empty');
    }

    /** @param class-string<AbstractCriteria> $language */
    private function group(string $language, Group $group): string
    {
        $parts = array_map(
            fn (Group|Condition $child): string => match (true) {
                $child instanceof Condition => $this->condition($language, $child),
                \count($child->children) > 1 => '('.$this->group($language, $child).')',
                default => $this->group($language, $child),
            },
            $group->children,
        );

        return implode(' '.$this->word(Conjunction::Any === $group->conjunction ? 'or' : 'and').' ', $parts);
    }

    /** @param class-string<AbstractCriteria> $language */
    private function condition(string $language, Condition $condition): string
    {
        $value = \is_scalar($condition->value) ? (string) $condition->value : '';
        $field = AbstractCriteria::isProperty($condition->field)
            ? $this->word('propertyNamed', ['%name%' => substr($condition->field, \strlen(AbstractCriteria::PROP_PREFIX))])
            : $this->vocabulary->fieldLabel($condition->field);

        return $field.' '.$this->vocabulary->operatorLabel($condition->operator).match (true) {
            \in_array($condition->operator, AbstractCriteria::VALUELESS_OPERATORS, true) => '',
            \in_array($condition->operator, $language::DURATION_OPERATORS, true) => ' '.$this->duration($value),
            default => ' '.$this->word('quoted', ['%value%' => $value]),
        };
    }

    private function duration(string $value): string
    {
        $unit = self::DURATION_UNITS[substr($value, -1)] ?? null;

        return null === $unit ? $value : $this->word($unit, ['%count%' => (int) $value]);
    }

    /** @param array<string, int|string> $parameters */
    private function word(string $key, array $parameters = []): string
    {
        return $this->translator->trans('newsletter.criteria.'.$key, $parameters);
    }
}
