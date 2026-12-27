<?php

declare(strict_types=1);

namespace Pushword\Version\Compare;

use function Safe\preg_match;
use function Safe\preg_replace;

/**
 * A quiz as its author thinks of it: questions, answers, the right one ticked. On
 * the page it is a game that hides them. Every key of the quiz is written out, so
 * no edit goes unseen.
 */
final readonly class QuizOutline
{
    /** Keys whose value reads on its own. */
    private const array TEXTS = ['title', 'difficulty', 'q', 'a', 'text', 'msg', 'explanation'];

    /** @return string|null HTML, or null when the block holds no readable quiz */
    public static function of(string $markdown): ?string
    {
        $json = match (true) {
            1 === preg_match('/\{%\s*quiz\s*%\}(.*?)\{%\s*endquiz\s*%\}/s', $markdown, $tag) => $tag[1] ?? '',
            1 === preg_match('/\{\{\s*quiz\(\s*\'(.*)\'\s*\)\s*\}\}/s', $markdown, $call) => preg_replace('/\\\\(.)/s', '$1', $call[1] ?? ''),
            default => '',
        };
        $quiz = json_decode($json, true);

        return \is_array($quiz) ? self::outline($quiz) : null;
    }

    /** @param array<array-key, mixed> $values */
    private static function outline(array $values): string
    {
        if (array_is_list($values)) {
            return '<ul>'.implode('', array_map(
                static fn (mixed $value): string => '<li>'.(\is_array($value) ? self::outline($value) : self::text($value)).'</li>',
                $values,
            )).'</ul>';
        }

        $tick = true === ($values['correct'] ?? null) ? '☑ ' : '';
        unset($values['correct']);

        $html = '';
        foreach ($values as $name => $value) {
            if (\is_array($value)) {
                $html .= (\in_array($name, ['questions', 'answers'], true) ? '' : '<p>'.self::text($name).'</p>').self::outline($value);
            } elseif (\in_array($name, self::TEXTS, true)) {
                $html .= '<p>'.$tick.self::text($value).'</p>';
                $tick = '';
            } else {
                $html .= '<p>'.self::text($name).' : '.self::text($value).'</p>';
            }
        }

        return $html.('' === $tick ? '' : '<p>'.$tick.'</p>');
    }

    private static function text(mixed $value): string
    {
        return htmlspecialchars(match (true) {
            \is_bool($value) => $value ? '✓' : '✗',
            \is_scalar($value) => (string) $value,
            default => '',
        });
    }
}
