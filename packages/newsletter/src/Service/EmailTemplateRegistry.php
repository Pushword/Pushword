<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Service;

use InvalidArgumentException;

final readonly class EmailTemplateRegistry
{
    /** @param array<string, array{label: string, template: string}> $templates */
    public function __construct(private array $templates)
    {
    }

    /** @return array<string, string|array<string, string>> every layout an audience or an email can use */
    public function layouts(): array
    {
        return [
            'newsletter.design.simple' => 'simple',
            'newsletter.design.wrapped' => 'framed',
            'newsletter.design.personal' => 'personal',
            ...$this->choices(),
        ];
    }

    /** @return array<string, array<string, string>> */
    public function choices(): array
    {
        $choices = [];
        foreach ($this->templates as $name => $template) {
            $choices[$template['label']] = 'twig:'.$name;
        }

        return [] === $choices ? [] : ['newsletter.template.siteGroup' => $choices];
    }

    public function label(string $layout): string
    {
        $this->assertLayout($layout);

        return match ($layout) {
            'simple' => 'newsletter.design.simple',
            'framed' => 'newsletter.design.wrapped',
            'personal' => 'newsletter.design.personal',
            default => $this->templates[substr($layout, 5)]['label'],
        };
    }

    public function template(string $name): string
    {
        return $this->templates[$name]['template'] ?? throw new InvalidArgumentException('Unknown newsletter email template "'.$name.'".');
    }

    public function assertLayout(string $layout): void
    {
        if (\in_array($layout, ['simple', 'framed', 'personal'], true)) {
            return;
        }

        if (str_starts_with($layout, 'twig:')) {
            $this->template(substr($layout, 5));

            return;
        }

        throw new InvalidArgumentException('Unknown newsletter email layout "'.$layout.'".');
    }
}
