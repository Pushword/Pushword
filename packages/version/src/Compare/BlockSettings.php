<?php

declare(strict_types=1);

namespace Pushword\Version\Compare;

use ReflectionFunction;
use ReflectionMethod;

use function Safe\json_encode;
use function Safe\preg_match;
use function Safe\preg_match_all;

use Twig\Environment;
use Twig\Error\SyntaxError;
use Twig\Node\Expression\ArrayExpression;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FilterExpression;
use Twig\Node\Expression\FunctionExpression;
use Twig\Node\Node;
use Twig\Source;

/**
 * What a block holds beside its text: the anchor and class above it, the
 * arguments of its component, the language of its code. An author sets them in a
 * form, so a comparison names them rather than showing the code that carries them.
 */
final readonly class BlockSettings
{
    public const string TITLE = 'versionSettingTitle';

    /** Parameter name => translation key. The others show under their own name. */
    private const array LABELS = [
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
        'title' => self::TITLE,
        'url' => 'versionSettingAddress',
        'view' => 'versionSettingDisplay',
        'wrapperClass' => 'versionSettingClass',
    ];

    public function __construct(private Environment $twig)
    {
    }

    /** @return array{settings: array<string, string>, rest: string} label => value, and the text no setting covers */
    public function read(?MarkdownBlock $block): array
    {
        if (! $block instanceof MarkdownBlock) {
            return ['settings' => [], 'rest' => ''];
        }

        [$attributes, $text] = $block->parts();
        ['settings' => $settings, 'rest' => $rest] = $this->readText($block->kind(), $text);
        foreach ($this->label($this->readAttributes($attributes)) as $label => $value) {
            // A class can sit above a component and in its arguments.
            $settings[$label] = isset($settings[$label]) ? $value.' '.$settings[$label] : $value;
        }

        return ['settings' => $settings, 'rest' => $rest];
    }

    /** @return array{settings: array<string, string>, rest: string} */
    private function readText(string $kind, string $text): array
    {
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

        if (MarkdownBlock::GROUP_START === $kind && str_starts_with($text, '<')) {
            preg_match_all('/\b(id|class)="([^"]*)"/', $text, $matches, \PREG_SET_ORDER);
            $attributes = [];
            /** @var array{string, string, string} $match */
            foreach ($matches ?? [] as $match) {
                $attributes[$match[1]] = $match[2];
            }

            return ['settings' => $this->label($attributes), 'rest' => ''];
        }

        return $this->readCall($text, $kind) ?? ['settings' => [], 'rest' => $text];
    }

    /** @return array{settings: array<string, string>, rest: string} */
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

    /**
     * Read from Twig's own parser: nothing runs.
     *
     * @return array{settings: array<string, string>, rest: string}|null null when the text is not one call with literal arguments
     */
    private function readCall(string $text, string $kind): ?array
    {
        if (1 !== preg_match('/^\{\{.*\}\}$/s', $text)) {
            return null;
        }

        try {
            $call = $this->onlyCall($this->twig->parse($this->twig->tokenize(new Source($text, '')))->getNode('body'));
        } catch (SyntaxError) {
            return null;
        }

        if (! $call instanceof FunctionExpression) {
            return null;
        }

        $name = $call->getAttribute('name');
        \assert(\is_string($name));
        $parameters = $this->parameters($name);
        $settings = [];
        $structured = [];
        foreach ($call->getNode('arguments') as $position => $argument) {
            $value = $this->literal($argument);
            if (null === $value) {
                return null;
            }

            $parameter = \is_int($position) ? ($parameters[$position] ?? (string) $position) : $position;
            if (! \is_array($value['value'])) {
                $settings[$parameter] = $value['value'];
            } elseif ('snippet' === $name) {
                $settings += array_filter($value['value'], is_scalar(...));
                $structured[] = array_filter($value['value'], is_array(...));
            } else {
                $structured[$parameter] = $value['value'];
            }
        }

        $structured = array_filter($structured);

        return [
            'settings' => $this->label($settings, $name),
            // Two unknown components are told apart by their name alone.
            'rest' => ('raw' === $kind ? $name : '').([] === $structured ? '' : json_encode($structured)),
        ];
    }

    private function onlyCall(Node $node): ?FunctionExpression
    {
        if ($node instanceof FunctionExpression) {
            return $node;
        }

        // Twig wraps what a template prints: module body, print, escaping. A filter the author wrote counts.
        $children = $node instanceof FilterExpression && 'escape' === $node->getAttribute('name') ? [$node->getNode('node')] : iterator_to_array($node, false);

        return 1 === \count($children) ? $this->onlyCall($children[0]) : null;
    }

    /** @return array{value: mixed}|null null when only running the template would tell */
    private function literal(Node $node): ?array
    {
        if ($node instanceof ConstantExpression) {
            return ['value' => $node->getAttribute('value')];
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
     * @return array<string, string>
     */
    private function label(array $settings, string $component = ''): array
    {
        $labelled = [];
        foreach ($settings as $name => $value) {
            $text = match (true) {
                \is_bool($value) => $value ? '✓' : '✗',
                \is_scalar($value) => (string) $value,
                default => '',
            };
            if ('' !== $text) {
                $labelled[self::LABELS[$component.'.'.$name] ?? self::LABELS[$name] ?? (string) $name] = $text;
            }
        }

        return $labelled;
    }
}
