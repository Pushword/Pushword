<?php

declare(strict_types=1);

namespace Pushword\Version\Compare;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\HTMLElement;
use Dom\Node;
use Dom\Text;
use Pushword\Core\Service\LinkProvider;

use function Safe\preg_match;
use function Safe\preg_match_all;
use function Safe\preg_replace;

/** Reads rendered HTML into the reduced tree a comparison works on. */
final class HtmlReader
{
    private const array MARKS = [
        'a' => 'a', 'strong' => 'strong', 'b' => 'strong', 'em' => 'em', 'i' => 'em', 'code' => 'code',
        's' => 's', 'del' => 's', 'mark' => 'mark', 'sub' => 'sub', 'sup' => 'sup', 'small' => 'small',
    ];

    private const array BLOCKS = [
        'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'blockquote', 'pre', 'figure', 'figcaption',
        'table', 'caption', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'dl', 'dt', 'dd',
    ];

    private const array CONTAINERS = [
        'div', 'section', 'article', 'aside', 'header', 'footer', 'main', 'nav', 'address', 'form', 'fieldset',
        'details', 'summary',
    ];

    private const array MEDIA = ['iframe', 'video', 'audio', 'embed', 'object'];

    private const array DROPPED = [
        'script', 'style', 'template', 'noscript', 'svg', 'math', 'select', 'datalist', 'textarea', 'title',
    ];

    /** Replaced by words in the template. */
    public const string NEW_TAB = '{newTab}';

    public const string OBFUSCATED = '{obfuscated}';

    private const array KEPT_ATTRIBUTES = ['td' => ['colspan', 'rowspan'], 'th' => ['colspan', 'rowspan'], 'ol' => ['start']];

    /** @var list<HtmlNode> */
    private array $nodes = [];

    /** @var list<HtmlToken> */
    private array $run = [];

    private function __construct(private readonly bool $preformatted)
    {
    }

    /** @return list<HtmlNode> */
    public static function read(string $html): array
    {
        $body = HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, \LIBXML_NOERROR, 'UTF-8')->body;

        return $body instanceof HTMLElement ? self::children($body, [], null, false) : [];
    }

    /**
     * @param list<string> $marks
     *
     * @return list<HtmlNode>
     */
    private static function children(Node $parent, array $marks, ?string $href, bool $preformatted): array
    {
        $reader = new self($preformatted);
        $reader->readChildren($parent, $marks, $href);
        $reader->closeRun();

        return $reader->nodes;
    }

    /** @param list<string> $marks */
    private function readChildren(Node $parent, array $marks, ?string $href): void
    {
        foreach ($parent->childNodes as $node) {
            if ($node instanceof Text) {
                $this->readText($node->data, $marks, $href);
            } elseif ($node instanceof Element) {
                $this->readElement($node, $marks, $href);
            }
        }
    }

    /** @param list<string> $marks */
    private function readElement(Element $element, array $marks, ?string $href): void
    {
        $tag = strtolower($element->localName);
        if (\in_array($tag, self::DROPPED, true) || $element->hasAttribute('hidden') || 'true' === $element->getAttribute('aria-hidden')) {
            return;
        }

        if (\in_array($tag, self::BLOCKS, true) || \in_array($tag, self::CONTAINERS, true)) {
            $this->closeRun();
            $children = self::children($element, $marks, $href, $this->preformatted || 'pre' === $tag);
            // An empty cell still holds its column.
            if ([] !== $children || \in_array($tag, ['td', 'th'], true)) {
                $this->nodes[] = new HtmlNode(\in_array($tag, self::BLOCKS, true) ? $tag : 'div', $children, attributes: $this->attributes($element, $tag));
            }

            return;
        }

        if ('hr' === $tag) {
            $this->closeRun();
            $this->nodes[] = new HtmlNode('', tokens: [new HtmlToken('―', '<span class="version-rule"></span>', true)]);

            return;
        }

        if (\in_array($tag, self::MEDIA, true)) {
            $this->readMedia($element, $marks);

            return;
        }

        // An image that opens larger leads nowhere else.
        if (\in_array('glightbox', explode(' ', $element->getAttribute('class') ?? ''), true)) {
            $this->readChildren($element, $marks, null);

            return;
        }

        // An obfuscated link is a link to whoever reads the page.
        if ($element->hasAttribute('data-rot')) {
            $this->readChildren($element, [...$marks, 'a'], $this->target($element));

            return;
        }

        match ($tag) {
            'img' => $this->readImage($element, $marks, $href),
            'br' => $this->run[] = new HtmlToken("\n", '<br>', false),
            'input' => $this->readCheckbox($element),
            'a' => $this->readChildren($element, [...$marks, 'a'], $this->target($element)),
            default => $this->readChildren($element, isset(self::MARKS[$tag]) ? [...$marks, self::MARKS[$tag]] : $marks, $href),
        };
    }

    /** @param list<string> $marks */
    private function readText(string $text, array $marks, ?string $href): void
    {
        if (! $this->preformatted) {
            $text = preg_replace('/[ \t\r\n\f]+/', ' ', $text);
        }

        preg_match_all('/[\p{L}\p{M}\p{N}]+|[ ]+|./su', $text, $matches);
        /** @var list<string> $parts */
        $parts = $matches[0] ?? [];
        foreach ($parts as $part) {
            $this->run[] = new HtmlToken($part, htmlspecialchars($part), 1 === preg_match('/[\p{L}\p{N}]/u', $part), $marks, $href);
        }
    }

    /** Everything a link's settings hold: its address, a new tab, obfuscation and the classes that style it. */
    private function target(Element $link): string
    {
        $obfuscated = $link->getAttribute('data-rot');

        $parts = implode(' ', [
            null === $obfuscated ? $link->getAttribute('href') ?? '' : LinkProvider::decrypt($obfuscated),
            '_blank' === $link->getAttribute('target') ? self::NEW_TAB : '',
            null === $obfuscated ? '' : self::OBFUSCATED,
            preg_replace('/(?<!\S)(?=\S)/', '.', $link->getAttribute('class') ?? ''),
        ]);

        return trim(preg_replace('/\s+/', ' ', $parts));
    }

    /** @param list<string> $marks */
    private function readImage(Element $image, array $marks, ?string $href): void
    {
        $source = $image->getAttribute('src') ?? '';
        $alt = $image->getAttribute('alt') ?? '';
        $this->run[] = new HtmlToken(
            'image:'.$source,
            '<span class="version-image"><img src="'.htmlspecialchars($source).'" alt="'.htmlspecialchars($alt).'" loading="lazy"></span>',
            true,
            array_values(array_diff($marks, ['a'])),
            $href,
            $alt,
        );
    }

    /** @param list<string> $marks */
    private function readMedia(Element $media, array $marks): void
    {
        $source = $media->getAttribute('src') ?? $media->getAttribute('data')
            ?? $media->querySelector('source')?->getAttribute('src') ?? '';
        if ('' !== $source) {
            $this->run[] = new HtmlToken('media:'.$source, '<span class="version-media">'.htmlspecialchars($source).'</span>', true, $marks);
        }
    }

    private function readCheckbox(Element $input): void
    {
        if ('checkbox' === $input->getAttribute('type')) {
            $box = $input->hasAttribute('checked') ? '☑' : '☐';
            $this->run[] = new HtmlToken($box, $box, true);
        }
    }

    private function attributes(Element $element, string $tag): string
    {
        $attributes = '';
        foreach (self::KEPT_ATTRIBUTES[$tag] ?? [] as $name) {
            $value = $element->getAttribute($name) ?? '';
            if (ctype_digit($value)) {
                $attributes .= ' '.$name.'="'.$value.'"';
            }
        }

        return $attributes;
    }

    private function closeRun(): void
    {
        $tokens = $this->run;
        $this->run = [];
        if (! $this->preformatted) {
            $blank = static fn (?HtmlToken $token): bool => $token instanceof HtmlToken && \in_array($token->key, [' ', "\n"], true);
            while ($blank($tokens[0] ?? null)) {
                array_shift($tokens);
            }

            while ($blank(array_last($tokens))) {
                array_pop($tokens);
            }
        }

        if ([] !== $tokens) {
            $this->nodes[] = new HtmlNode('', tokens: $tokens);
        }
    }
}
