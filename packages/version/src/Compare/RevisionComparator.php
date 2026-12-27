<?php

declare(strict_types=1);

namespace Pushword\Version\Compare;

use Pushword\Core\Component\EntityFilter\Filter\Markdown;
use Pushword\Core\Content\ContentPipelineFactory;
use Pushword\Core\Entity\Page;
use Pushword\Core\Service\EditorNotice\TwigErrorMarker;
use Pushword\Core\Site\RequestContext;

use function Safe\preg_match_all;
use function Safe\preg_replace;

use Symfony\Component\Translation\LocaleSwitcher;
use Throwable;

/**
 * Compares two revisions the way a reader would: block by block, on what the
 * page shows rather than on its Markdown.
 *
 * @phpstan-import-type Setting from SettingDiff
 *
 * @phpstan-type Link array{text: string, before: string, after: string}
 * @phpstan-type Edit array{before: string, after: string}
 * @phpstan-type Comparison array{html: string, source: bool, links: list<Link>, captions: list<Edit>, settings: list<Setting>}
 * @phpstan-type Code array{label: string, html: string}
 * @phpstan-type ComparedBlock array{type: string, kind: string, label: string, component: string, index: int, html: string, source: bool, links: list<Link>, captions: list<Edit>, settings: list<Setting>, code: Code|null}
 * @phpstan-type Section array{folded: bool, blocks: non-empty-list<ComparedBlock>}
 * @phpstan-type ComparedField array{label: string, html: string, source: bool, links: list<Link>, captions: list<Edit>, settings: list<Setting>}
 * @phpstan-type RevisionChanges array{fields: array<string, ComparedField>, sameFields: array<string, string>, sections: list<Section>, count: int}
 */
final readonly class RevisionComparator
{
    /** Fields a template prints as HTML. The others show their characters as they are. */
    private const array HTML_FIELDS = ['h1', 'title', 'name'];

    private const string RAW = 'raw';

    /** Text someone may have slipped HTML or Twig into. */
    private const array TEXTS = ['paragraph', 'header', 'list', 'quote', 'table', 'notice'];

    public function __construct(
        private ContentPipelineFactory $pipelines,
        private RequestContext $context,
        private LocaleSwitcher $locales,
        private BlockSettings $settings,
    ) {
    }

    /**
     * Both sides render on $page as it stands now, so a difference always comes
     * from the text itself, never from the page's settings or relations.
     *
     * @param non-empty-array<string, string> $labels field name => label, the Markdown body first
     * @param array<string, string>           $before
     * @param array<string, string>           $after
     *
     * @return RevisionChanges
     */
    public function compare(Page $page, array $labels, array $before, array $after): array
    {
        $body = array_key_first($labels);
        unset($labels[$body]);

        $fields = [];
        foreach ($labels as $field => $label) {
            [$old, $new] = [$before[$field] ?? '', $after[$field] ?? ''];
            if ($old !== $new) {
                $fields[$field] = ['label' => $label] + (\in_array($field, self::HTML_FIELDS, true)
                    ? $this->compareField($old, $new)
                    : $this->compareSource($old, $new));
            }
        }

        $blocks = $this->compareBody($page, $before[$body] ?? '', $after[$body] ?? '');

        return [
            'fields' => $fields,
            'sameFields' => array_diff_key($labels, $fields),
            'sections' => $this->fold($blocks),
            'count' => \count($fields) + \count(array_filter($blocks, self::isChanged(...))),
        ];
    }

    /** @return list<ComparedBlock> */
    private function compareBody(Page $page, string $before, string $after): array
    {
        $changes = new BlockDiff($before, $after)->changes;
        [$site, $current] = [$this->context->currentSite, $this->context->currentPage];
        $this->context->switchSite($page);

        try {
            return $this->locales->runWithLocale($this->context->getLocale(), fn (): array => array_map(
                fn (BlockChange $change, int $index): array => $this->compareBlock($page, $change, $index),
                $changes,
                array_keys($changes),
            ));
        } finally {
            $this->context->switchSite($site->getMainHost());
            $this->context->currentPage = $current;
        }
    }

    /** @return ComparedBlock */
    private function compareBlock(Page $page, BlockChange $change, int $index): array
    {
        $before = $change->before;
        $after = $change->after;
        if (BlockChange::MOVED === $change->type || BlockChange::UNCHANGED === $change->type) {
            $before = $after;
        }

        $kind = ($after ?? $before)?->kind() ?? '';
        $component = ($after ?? $before)?->component() ?? '';
        $comparison = $this->compareBlocks($page, $kind, $before, $after);

        return [
            'type' => $change->type,
            'kind' => $kind,
            // A site names its own components by translating this key.
            'label' => '' === $component ? 'versionKind'.ucfirst($kind) : 'versionComponent'.ucfirst($component),
            'component' => $component,
            'index' => $index,
            ...$comparison,
            'code' => $comparison['source'] || $before === $after ? null : $this->compareCode($before, $after),
        ];
    }

    /**
     * The code of a block that shows its text: a script, a condition or a style
     * can change behind it.
     *
     * @return Code|null
     */
    private function compareCode(?MarkdownBlock $before, ?MarkdownBlock $after): ?array
    {
        $kinds = [$before?->kind(), $after?->kind()];
        [$old, $new] = [$before->text ?? '', $after->text ?? ''];
        $isEdited = $before instanceof MarkdownBlock && $after instanceof MarkdownBlock && self::markup($old) !== self::markup($new);
        $isRaw = \in_array(self::RAW, $kinds, true);
        $isEditedText = $isEdited && [] === array_diff($kinds, self::TEXTS);
        if (! $isRaw && ! $isEditedText) {
            return null;
        }

        return ['label' => $isEdited ? 'versionCodeEdited' : 'versionCodeShow', 'html' => $this->compareSource($old, $new)['html']];
    }

    /** @return list<string> what a block holds beside its text */
    private static function markup(string $code): array
    {
        $hidden = implode('|', HtmlReader::DROPPED);
        preg_match_all('~<('.$hidden.')\b.*?</\1\s*>|<!--.*?-->|\{[%#{].*?[%#}]\}|</?[a-z](?:[^>"\']|"[^"]*"|\'[^\']*\')*+>~is', $code, $matches);

        /** @var list<string> */
        return $matches[0] ?? [];
    }

    /** @return Comparison */
    private function compareBlocks(Page $page, string $kind, ?MarkdownBlock $before, ?MarkdownBlock $after): array
    {
        // One end of a group is not something to look at.
        $isGroup = true === ($after ?? $before)?->isGroupBoundary();
        $renderedAfter = $isGroup ? null : $this->render($page, $after);
        $renderedBefore = $before === $after ? $renderedAfter : $this->render($page, $before);
        $diff = null === $renderedBefore || null === $renderedAfter ? null : new HtmlDiff($renderedBefore, $renderedAfter);

        $old = $this->settings->read($before);
        $new = $this->settings->read($after);
        $settings = SettingDiff::between($old['settings'], $new['settings']);
        // A component added or removed whole is told by its name and its settings, unless they cannot be read.
        $isWhole = ! $before instanceof MarkdownBlock || ! $after instanceof MarkdownBlock;
        $isNamed = $isWhole && MarkdownBlock::COMPONENT === $kind && $old['rest'].$new['rest'] !== ($after ?? $before)?->parts()[1];
        // Whether the settings alone tell all that differs.
        $explained = $isNamed || ($old['rest'] === $new['rest'] && (! $before instanceof MarkdownBlock || $before->kind() === $kind));

        if (true === $diff?->visible && ($diff->changed || $before === $after || ($explained && [] !== $settings))) {
            return [
                'html' => $diff->html,
                'source' => false,
                'links' => array_values($diff->links),
                // The settings of a video hold the text of its image.
                'captions' => array_values(array_filter(
                    $diff->captions,
                    static fn (array $caption): bool => ! \in_array($caption, array_map(
                        static fn (array $setting): array => ['before' => $setting['before'], 'after' => $setting['after']],
                        $settings,
                    ), true),
                )),
                // A block added or removed whole already shows.
                'settings' => $isWhole ? [] : array_values(array_filter(
                    $settings,
                    fn (array $setting): bool => ! $diff->changed || ! str_starts_with($after->code(), '{')
                        || ! $this->isShown($setting, $diff, $renderedBefore, $renderedAfter),
                )),
            ];
        }

        $isMarker = $isGroup || ($before === $after && ! \in_array($kind, [self::RAW, MarkdownBlock::NOTE], true));
        if ($explained && ([] !== $settings || $isNamed || $isMarker)) {
            return ['html' => '', 'source' => false, 'links' => [], 'captions' => [], 'settings' => $settings];
        }

        return $this->compareSource($before->text ?? '', $after->text ?? '');
    }

    /**
     * Whether the text or its links already show what a component was given: the button of a banner, the page it opens.
     *
     * @param Setting $setting
     */
    private function isShown(array $setting, HtmlDiff $diff, string $before, string $after): bool
    {
        if (array_any($diff->links, static fn (array $link): bool => $link['before'] === $setting['before'] && $link['after'] === $setting['after'])) {
            return true;
        }

        $words = static fn (string $text): string => ' '.trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text)).' ';
        [$shownBefore, $shownAfter] = array_map(
            static fn (string $html): string => $words(implode(' ', array_column(HtmlReader::read($html), 'text'))),
            [$before, $after],
        );
        [$old, $new] = [$words($setting['before']), $words($setting['after'])];
        $isOldShown = str_contains($shownBefore, $old);
        if ('' === trim($new)) {
            return $isOldShown && ! str_contains($shownAfter, $old);
        }

        return ('' === trim($old) || $isOldShown) && str_contains($shownAfter, $new) && ! str_contains($shownBefore, $new);
    }

    /** @return Comparison */
    private function compareField(string $before, string $after): array
    {
        $diff = new HtmlDiff($before, $after);

        // Nothing a reader would notice, or a link that leads elsewhere: only the source can tell what differs.
        return $diff->visible && $diff->changed && [] === $diff->links && [] === $diff->captions
            ? ['html' => $diff->html, 'source' => false, 'links' => [], 'captions' => [], 'settings' => []]
            : $this->compareSource($before, $after);
    }

    /** @return Comparison */
    private function compareSource(string $before, string $after): array
    {
        $diff = new HtmlDiff(...array_map(
            static fn (string $source): string => '' === $source ? '' : "<pre>\n".htmlspecialchars($source).'</pre>',
            [$before, $after],
        ));

        return ['html' => $diff->html, 'source' => true, 'links' => [], 'captions' => [], 'settings' => []];
    }

    /** @return string|null null when the block cannot render on its own */
    private function render(Page $page, ?MarkdownBlock $block): ?string
    {
        if (! $block instanceof MarkdownBlock) {
            return '';
        }

        if (MarkdownBlock::DELIMITER === $block->kind()) {
            return '<hr>';
        }

        if ('quiz' === $block->kind()) {
            return QuizOutline::of($block->text);
        }

        try {
            $html = $this->pipelines->get($page)->applyFilters($block->text, [Markdown::class], 'mainContent');
        } catch (Throwable) {
            return null;
        }

        return \is_string($html) && [] === TwigErrorMarker::extractMessages($html) ? $html : null;
    }

    /**
     * @param list<ComparedBlock> $blocks
     *
     * @return list<Section>
     */
    private function fold(array $blocks): array
    {
        $sections = [];
        foreach ($blocks as $index => $block) {
            // The block on each side of a change stays, to show where it happened.
            $folded = array_all(
                [$blocks[$index - 1] ?? null, $block, $blocks[$index + 1] ?? null],
                static fn (?array $near): bool => null === $near || ! self::isChanged($near),
            );
            $last = array_key_last($sections);
            if (null !== $last && $folded && $sections[$last]['folded']) {
                $sections[$last]['blocks'][] = $block;
            } else {
                $sections[] = ['folded' => $folded, 'blocks' => [$block]];
            }
        }

        // Unfolding a single block costs more attention than reading it.
        return array_map(static fn (array $section): array => ['folded' => $section['folded'] && \count($section['blocks']) > 1] + $section, $sections);
    }

    /** @param ComparedBlock $block */
    private static function isChanged(array $block): bool
    {
        return BlockChange::UNCHANGED !== $block['type'];
    }
}
