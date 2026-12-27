<?php

declare(strict_types=1);

namespace Pushword\Version\Compare;

use ReflectionFunction;
use ReflectionMethod;

use function Safe\json_encode;
use function Safe\preg_match;
use function Safe\preg_match_all;
use function Safe\preg_replace;

use Twig\Environment;
use Twig\Error\SyntaxError;
use Twig\Node\Expression\ArrayExpression;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FilterExpression;
use Twig\Node\Expression\FunctionExpression;
use Twig\Node\Expression\Unary\NegUnary;
use Twig\Node\Node;
use Twig\Source;

/**
 * What a block holds beside its text: the anchor and class above it, the
 * arguments of its component, the language of its code. An author sets them in a
 * form, so a comparison names them rather than showing the code that carries them.
 * A reading holds them as label => value, and the rest: the text no setting covers.
 *
 * @phpstan-type Settings array<string, string|array<array-key, mixed>>
 * @phpstan-type Reading array{settings: Settings, rest: string}
 */
final readonly class BlockSettings
{
    /** Parameter name => translation key. The others show under their own name, unless the site translates it. */
    public const array LABELS = [
        'alternativeText' => 'versionSettingAlternativeText',
        'attaches.url' => 'versionSettingFile',
        'class' => 'versionSettingClass',
        'columns' => 'versionSettingColumns',
        'clickable' => 'versionSettingClickable',
        'id' => 'versionSettingAnchor',
        'image' => 'versionSettingThumbnail',
        'language' => 'versionSettingLanguage',
        'level' => 'versionSettingLevel',
        'max' => 'versionSettingMax',
        'maxPages' => 'versionSettingMaxPages',
        'order' => 'versionSettingOrder',
        'search' => 'versionSettingSearch',
        'showMoreBackground' => 'versionSettingBackground',
        'showMoreExtraClass' => 'versionSettingClass',
        'size' => 'versionSettingSize',
        'snippet.name' => 'versionKindSnippet',
        'title' => 'versionSettingTitle',
        'url' => 'versionSettingAddress',
        'view' => 'versionSettingDisplay',
        'wrapperClass' => 'versionSettingClass',
    ];

    public function __construct(private Environment $twig)
    {
    }

    /** @return Reading */
    public function read(?MarkdownBlock $block): array
    {
        if (! $block instanceof MarkdownBlock) {
            return ['settings' => [], 'rest' => ''];
        }

        ['settings' => $settings, 'rest' => $rest] = $this->readText($block);
        foreach ($this->label($this->readAttributes($block->parts()[0])) as $label => $value) {
            $inside = $settings[$label] ?? null;
            // A class can sit above a component and in its arguments.
            $settings[$label] = \is_string($value) && \is_string($inside) ? $value.' '.$inside : $value;
        }

        return ['settings' => $settings, 'rest' => $rest];
    }

    /** @return Reading */
    private function readText(MarkdownBlock $block): array
    {
        [, $text] = $block->parts();
        $kind = $block->kind();
        if (MarkdownBlock::DELIMITER === $kind || (MarkdownBlock::GROUP_END === $kind && str_starts_with($text, '<'))) {
            return ['settings' => [], 'rest' => ''];
        }

        if ('notice' === $kind && 1 === preg_match('/^>[ \t]*\[!([\w-]+)\]/', $text, $level)) {
            return ['settings' => $this->label(['level' => $level[1] ?? '']), 'rest' => substr($text, \strlen($level[0] ?? ''))];
        }

        if ('table' === $kind) {
            return $this->readTable($text);
        }

        if ('code' === $kind || 'diagram' === $kind) {
            [$fence, $code] = explode("\n", $text, 2) + [1 => ''];

            return ['settings' => $this->label(['language' => trim($fence, " `~\t")]), 'rest' => $code];
        }

        if (1 === preg_match('/^<(?<tag>[a-z][\w-]*)(?<attributes>(?:\s+[^\s"\'>=\/]+(?:="[^"]*")?)*)\s*>(?<body>.*)$/si', $text, $element)) {
            return [
                'settings' => $this->label($this->readHtmlAttributes($element['attributes'] ?? '')),
                'rest' => MarkdownBlock::GROUP_START === $kind ? '' : '<'.($element['tag'] ?? '').'>'.($element['body'] ?? ''),
            ];
        }

        $code = $block->code();

        return $this->readInclude($code) ?? $this->readCall($code, $kind) ?? ['settings' => [], 'rest' => $text];
    }

    /** @return Reading */
    private function readTable(string $text): array
    {
        $rows = explode("\n", $text);
        $columns = array_map(static fn (string $rule): string => match ([str_starts_with($rule, ':'), str_ends_with($rule, ':')]) {
            [true, true] => '↔',
            [true, false] => '←',
            [false, true] => '→',
            default => '–',
        }, array_map(trim(...), explode('|', trim($rows[1] ?? '', '| '))));
        unset($rows[1]);

        return ['settings' => $this->label(['columns' => rtrim(implode(' ', $columns), '– ')]), 'rest' => implode("\n", $rows)];
    }

    /** @return Reading|null null when what the template receives cannot be read */
    private function readInclude(string $text): ?array
    {
        if (1 !== preg_match(MarkdownBlock::INCLUDED, $text, $include)) {
            return null;
        }

        $source = $include['variables'] ?? '';
        $variables = $this->parse('{{ {'.$source.'} }}');
        $entries = $variables instanceof ArrayExpression ? $this->entries($variables) : null;
        $settings = null === $entries ? null : $this->values($entries, $source);

        return null === $settings ? null : [
            'settings' => $this->label($settings),
            'rest' => preg_replace('/[\s()]+/', '', ($include['template'] ?? '').($include['options'] ?? '')),
        ];
    }

    /** @return Reading|null null when the text is not one call */
    private function readCall(string $text, string $kind): ?array
    {
        $call = 1 === preg_match('/^\{\{-?\s*\w+\s*\((?<arguments>.*)\)\s*-?\}\}$/s', $text, $source) ? $this->parse($text) : null;
        if (! $call instanceof FunctionExpression) {
            return null;
        }

        $name = $call->getAttribute('name');
        \assert(\is_string($name));
        $values = $this->values(iterator_to_array($call->getNode('arguments')), $source['arguments'] ?? '');
        if (null === $values) {
            return null;
        }

        $parameters = $this->parameters($name);
        $settings = [];
        foreach ($values as $position => $value) {
            if ('snippet' === $name && \is_array($value)) {
                $settings += $value;
            } else {
                $settings[\is_int($position) ? ($parameters[$position] ?? (string) $position) : $position] = $value;
            }
        }

        // The pictures of a gallery and the cards of a list show: only the rest is a setting.
        $shown = \in_array($kind, ['gallery', 'cardList'], true) ? array_filter($settings, is_array(...)) : [];

        return [
            'settings' => $this->label(array_diff_key($settings, $shown), $name),
            'rest' => (MarkdownBlock::COMPONENT === $kind ? $name : '').([] === $shown ? '' : json_encode($shown)),
        ];
    }

    /** Twig's own parser reads it: nothing runs. */
    private function parse(string $source): ?Node
    {
        try {
            return $this->onlyExpression($this->twig->parse($this->twig->tokenize(new Source($source, '')))->getNode('body'));
        } catch (SyntaxError) {
            return null;
        }
    }

    private function onlyExpression(Node $node): ?Node
    {
        if ($node instanceof FunctionExpression || $node instanceof ArrayExpression) {
            return $node;
        }

        // Twig wraps what a template prints: module body, print, escaping. A filter the author wrote counts.
        $children = $node instanceof FilterExpression && 'escape' === $node->getAttribute('name') ? [$node->getNode('node')] : iterator_to_array($node, false);

        return 1 === \count($children) ? $this->onlyExpression($children[0]) : null;
    }

    /**
     * What only the page knows stays as it is written.
     *
     * @param array<array-key, Node> $nodes
     *
     * @return array<array-key, mixed>|null null when the source does not hold one text for each value
     */
    private function values(array $nodes, string $source): ?array
    {
        $sources = $this->split($source);
        if (\count($sources) !== \count($nodes)) {
            return null;
        }

        $values = [];
        foreach (array_keys($nodes) as $position => $name) {
            $literal = $this->literal($nodes[$name]);
            $values[$name] = null !== $literal
                ? $literal['value']
                : trim(preg_replace('/^\s*(?:\w+|"[^"]*"|\'[^\']*\')\s*(?::|=(?!=))/', '', $sources[$position]));
        }

        return $values;
    }

    /** @return list<string> cut on the commas that separate arguments, not on those inside one */
    private function split(string $source): array
    {
        preg_match_all('/"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|[^"\'()\[\]{},]+|./s', $source, $matches);
        /** @var list<string> $pieces */
        $pieces = $matches[0] ?? [];
        $depth = 0;
        $parts = [''];
        foreach ($pieces as $piece) {
            if (',' === $piece && 0 === $depth) {
                $parts[] = '';

                continue;
            }

            $depth += match ($piece) {
                '(', '[', '{' => 1,
                ')', ']', '}' => -1,
                default => 0,
            };
            $parts[array_key_last($parts)] .= $piece;
        }

        if ('' === trim(array_last($parts))) {
            array_pop($parts);
        }

        return $parts;
    }

    /** @return array<array-key, Node>|null null when the page names one of them */
    private function entries(ArrayExpression $hash): ?array
    {
        $entries = [];
        foreach (array_chunk(iterator_to_array($hash, false), 2) as [$name, $value]) {
            $key = $this->literal($name)['value'] ?? null;
            if (! \is_int($key) && ! \is_string($key)) {
                return null;
            }

            $entries[$key] = $value;
        }

        return $entries;
    }

    /** @return array{value: mixed}|null null when only running the template would tell */
    private function literal(Node $node): ?array
    {
        if ($node instanceof ConstantExpression) {
            return ['value' => $node->getAttribute('value')];
        }

        if ($node instanceof NegUnary) {
            $number = $this->literal($node->getNode('node'))['value'] ?? null;

            return \is_int($number) || \is_float($number) ? ['value' => -$number] : null;
        }

        if (! $node instanceof ArrayExpression) {
            return null;
        }

        $values = [];
        foreach (array_chunk(iterator_to_array($node, false), 2) as $pair) {
            $literalKey = $this->literal($pair[0])['value'] ?? null;
            $literal = $this->literal($pair[1]);
            if (null === $literal || (! \is_int($literalKey) && ! \is_string($literalKey))) {
                return null;
            }

            $values[$literalKey] = $literal['value'];
        }

        return ['value' => $values];
    }

    /** @return list<string> */
    private function parameters(string $function): array
    {
        $twigFunction = $this->twig->getFunction($function);
        $callable = $twigFunction?->getCallable();
        $reflection = match (true) {
            \is_array($callable) => new ReflectionMethod($callable[0], $callable[1]),
            null !== $callable => new ReflectionFunction($callable(...)),
            default => null,
        };
        $names = array_column($reflection?->getParameters() ?? [], 'name');

        // What Twig passes by itself comes first.
        return \array_slice($names, (int) $twigFunction?->needsCharset() + (int) $twigFunction?->needsEnvironment() + (int) $twigFunction?->needsContext());
    }

    /** @return array<string, string|true> */
    private function readHtmlAttributes(string $attributes): array
    {
        preg_match_all('/(?<name>[^\s"\'>=\/]+)(?:="(?<value>[^"]*)")?/', $attributes, $matches, \PREG_SET_ORDER);
        $read = [];
        /** @var array<string, string> $match */
        foreach ($matches ?? [] as $match) {
            $read[$match['name'] ?? ''] = $match['value'] ?? true;
        }

        return $read;
    }

    /** @return array<string, string> the `{#anchor .class}` line above a block */
    private function readAttributes(string $line): array
    {
        preg_match_all('/\s*(?:#(?<id>[^\s}]+)|\.(?<class>[^\s}]+)|(?<name>[\w-]+)=(?<value>"[^"]*"|[^\s}]+))/', trim($line, '{} '), $matches, \PREG_SET_ORDER);
        $attributes = ['id' => [], 'class' => []];
        /** @var array<string, string> $match */
        foreach ($matches ?? [] as $match) {
            if ('' !== ($match['name'] ?? '')) {
                $attributes[$match['name']][] = trim($match['value'] ?? '', '"');
            } elseif ('' !== ($match['class'] ?? '')) {
                $attributes['class'][] = $match['class'];
            } else {
                $attributes['id'][] = $match['id'] ?? '';
            }
        }

        return array_map(static fn (array $values): string => implode(' ', $values), $attributes);
    }

    /**
     * @param array<array-key, mixed> $settings
     *
     * @return Settings
     */
    private function label(array $settings, string $component = ''): array
    {
        $labelled = [];
        foreach ($settings as $name => $value) {
            $value = \is_array($value) ? $value : SettingDiff::text($value);
            if ('' !== $value && [] !== $value) {
                $labelled[self::LABELS[$component.'.'.$name] ?? self::LABELS[$name] ?? (string) $name] = $value;
            }
        }

        return $labelled;
    }
}
