<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Criteria;

use Override;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The name a field or an operator goes by in the condition builder. One a bundle
 * added without translating it is shown as it is written.
 */
final readonly class CriteriaLabel implements TranslatableInterface
{
    private function __construct(private string $key, private string $default)
    {
    }

    public static function field(string $field): self
    {
        return new self('fields.'.rtrim($field, '.'), $field);
    }

    public static function operator(string $operator): self
    {
        return new self('operators.'.match ($operator) {
            '=' => 'is',
            '!=' => 'isNot',
            default => $operator,
        }, $operator);
    }

    #[Override]
    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        $key = 'newsletter.criteria.'.$this->key;
        $label = $translator->trans($key, [], 'messages', $locale);

        return $label === $key ? $this->default : $label;
    }
}
