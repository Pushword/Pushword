<?php

declare(strict_types=1);

namespace Pushword\AdminBlockEditor\Editor;

use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The dictionary EditorJS looks its labels up in.
 *
 * Every label a tool renders goes through `api.i18n.t()`, which resolves in the
 * namespace of the tool that asked — so a label shared by several tools has to
 * be repeated under each of them, and the keys are the English source strings
 * the tools pass, not our translation keys.
 */
final readonly class EditorJsMessages
{
    /** Paragraph insertion around embedded code editors. */
    private const array RAW = [
        'Add paragraph after' => 'editorAddParagraphAfter',
        'Add paragraph before' => 'editorAddParagraphBefore',
    ];

    /** Labels emitted by the media tools' shared base class. */
    private const array MEDIA = [
        'Alternative text' => 'editorAlternativeText',
        'An error occurred' => 'editorErrorOccurred',
        'Caption' => 'editorCaption',
        'Remove the media' => 'editorRemoveMedia',
        'Select' => 'editorSelect',
        'Upload' => 'editorUpload',
    ];

    /** Labels shared by every table menu. */
    private const array TABLE = [
        'Add column to left' => 'editorAddColumnLeft',
        'Add column to right' => 'editorAddColumnRight',
        'Add row above' => 'editorAddRowAbove',
        'Add row below' => 'editorAddRowBelow',
        'Align center' => 'editorAlignCenter',
        'Align left' => 'editorAlignLeft',
        'Align right' => 'editorAlignRight',
        'Collapse' => 'editorCollapse',
        'Column options' => 'editorColumnOptions',
        'Confirm deletion' => 'editorConfirmDeletion',
        'Delete column' => 'editorDeleteColumn',
        'Delete row' => 'editorDeleteRow',
        'Row options' => 'editorRowOptions',
        'Sticky heading' => 'editorStickyHeading',
        'Stretch' => 'editorStretch',
        'With headings' => 'editorWithHeadings',
        'Without headings' => 'editorWithoutHeadings',
    ];

    public function __construct(private TranslatorInterface $translator)
    {
    }

    /**
     * @return array{
     *     ui: array{
     *         blockTunes: array{toggler: array<string, string>},
     *         inlineToolbar: array{converter: array<string, string>},
     *         toolbar: array{toolbox: array<string, string>},
     *         popover: array<string, string>,
     *     },
     *     toolNames: array<string, string>,
     *     tools: array<string, array<string, string>>,
     *     blockTunes: array<string, array<string, string>>,
     * }
     */
    public function getMessages(): array
    {
        return [
            'ui' => [
                'blockTunes' => [
                    'toggler' => $this->translate([
                        'Click to tune' => 'editorClickToTune',
                        'or drag to move' => 'editorOrDragToMove',
                    ]),
                ],
                'inlineToolbar' => [
                    'converter' => $this->translate(['Convert to' => 'editorConvertTo']),
                ],
                'toolbar' => [
                    'toolbox' => $this->translate([
                        'Add' => 'editorAdd',
                        'Add paragraph' => 'editorAddParagraph',
                    ]),
                ],
                'popover' => $this->translate([
                    'Convert to' => 'editorConvertTo',
                    'Filter' => 'editorFilter',
                    'Nothing found' => 'editorNothingFound',
                ]),
            ],
            'toolNames' => $this->translate([
                'Attachment' => 'editorAttachment',
                'Bold' => 'editorBold',
                'Card List' => 'editorCardList',
                'Code' => 'editorCode',
                'Delimiter' => 'editorDelimiter',
                'Embed' => 'editorEmbed',
                'Gallery' => 'editorGallery',
                'Group' => 'editorGroup',
                'Heading' => 'editorHeading',
                'Image' => 'editorImage',
                'Italic' => 'editorItalic',
                'Link' => 'editorLink',
                'List' => 'editorList',
                'Marker' => 'editorMarker',
                'Notice' => 'editorNotice',
                'Pages List' => 'editorPagesList',
                'Quiz' => 'editorQuiz',
                'Quote' => 'editorQuote',
                'Raw' => 'editorRaw',
                'Small text' => 'editorSmallText',
                'Snippet' => 'editorSnippet',
                'Strikethrough' => 'editorStrikethrough',
                'Table' => 'editorTable',
                'Text' => 'editorText',
                'Underline' => 'editorUnderline',
            ]),
            'tools' => [
                'attaches' => $this->translate(self::MEDIA),
                'card_list' => $this->translate([
                    'Media picker not available' => 'editorMediaPickerUnavailable',
                    'No page has this slug' => 'editorCardListUnknownSlug',
                ]),
                'codeBlock' => $this->translate([
                    ...self::RAW,
                    'Code' => 'editorCode',
                    'Diagram preview' => 'editorMermaidPreview',
                    'Done' => 'editorMermaidDone',
                    'Edit diagram' => 'editorMermaidEdit',
                    'Enter Mermaid code to preview the diagram.' => 'editorMermaidEmpty',
                    'Enter fullscreen' => 'editorMermaidEnterFullscreen',
                    'Exit fullscreen' => 'editorMermaidExitFullscreen',
                    'Language' => 'editorLanguage',
                    'Last valid preview' => 'editorMermaidLastValid',
                    'Live preview' => 'editorMermaidLive',
                    'Loading preview…' => 'editorMermaidLoading',
                    'Mermaid editor' => 'editorMermaidEditor',
                    'Mermaid source' => 'editorMermaidSource',
                    'Preview unavailable' => 'editorMermaidUnavailable',
                    'Unable to render the Mermaid diagram.' => 'editorMermaidError',
                ]),
                'embed' => $this->translate([
                    ...self::MEDIA,
                    'Add the video URL, its thumbnail and its alternative text first.' => 'editorEmbedIncomplete',
                    'Style' => 'editorStyle',
                ]),
                'gallery' => $this->translate([
                    ...self::MEDIA,
                    'Ce média est déjà présent dans la galerie.' => 'editorMediaAlreadyInGallery',
                    'Convert to image' => 'editorConvertToImage',
                    'Move image left' => 'editorMoveImageLeft',
                    'Move image right' => 'editorMoveImageRight',
                ]),
                'groupEnd' => $this->translate([
                    'End of collapsible' => 'editorCollapsibleEnd',
                    'End of group' => 'editorGroupEnd',
                ]),
                'groupStart' => $this->translate([
                    'Anchor' => 'editorAnchor',
                    'Class' => 'editorClass',
                    'Class of the collapsible' => 'editorCollapsibleClass',
                    'Collapsible' => 'editorCollapsible',
                    'Group' => 'editorGroup',
                ]),
                'header' => $this->translate([
                    'Heading' => 'editorHeading',
                    'Heading level' => 'editorHeadingLevel',
                ]),
                'notice' => $this->translate([
                    'Level' => 'editorNoticeLevel',
                    'Notice' => 'editorNotice',
                    'Title' => 'editorNoticeTitle',
                ]),
                'image' => $this->translate([
                    ...self::MEDIA,
                    'Convert to gallery' => 'editorConvertToGallery',
                ]),
                'link' => $this->translate([
                    'Button' => 'editorLinkButton',
                    'Button outline' => 'editorLinkButtonOutline',
                    'Discreet' => 'editorLinkDiscreet',
                    'Done' => 'editorLinkDone',
                    'Edit link' => 'editorLinkEdit',
                    'Enter a valid URL.' => 'editorLinkInvalidUrl',
                    'First 20 pages. Refine your search to see more.' => 'editorLinkSearchLimit',
                    'New tab' => 'editorNewTab',
                    'No matching page. You can paste a URL.' => 'editorLinkNoMatch',
                    'None' => 'editorNone',
                    'Obfuscate' => 'editorObfuscate',
                    'Page or URL' => 'editorLinkSearch',
                    'Pages' => 'editorPagesList',
                    'Rel' => 'editorRel',
                    'Remove link' => 'editorLinkRemove',
                    'Style' => 'editorStyle',
                    'Text link' => 'editorLinkText',
                ]),
                'list' => $this->translate([
                    'Turn this item into a paragraph' => 'editorTurnListItemIntoParagraph',
                ]),
                'pages_list' => $this->translate([
                    'No parameters' => 'editorNoParameters',
                    'Say which pages to list first.' => 'editorPagesListIncomplete',
                ]),
                'quiz' => $this->translate([
                    'Media picker not available' => 'editorMediaPickerUnavailable',
                    'Upload failed' => 'editorUploadFailed',
                ]),
                'raw' => $this->translate(self::RAW),
                'snippet' => $this->translate([
                    'Choose a snippet first.' => 'editorChooseSnippetFirst',
                    'Choose a snippet…' => 'editorChooseSnippet',
                    'No parameters' => 'editorNoParameters',
                    'Parameters (JSON, optional)' => 'editorSnippetParameters',
                    'Snippet' => 'editorSnippet',
                ]),
                'table' => $this->translate(self::TABLE),
            ],
            'blockTunes' => [
                'anchor' => $this->translate(['Anchor' => 'editorAnchor']),
                'class' => $this->translate(['Class' => 'editorClass']),
                'delete' => $this->translate([
                    'Click to delete' => 'editorConfirmDeletion',
                    'Delete' => 'editorDelete',
                ]),
                'linkTune' => $this->translate([
                    'Link' => 'editorLink',
                    'Link help' => 'editorLinkHelp',
                    'Mask the link in the page source.' => 'editorLinkObfuscateHelp',
                    'New tab' => 'editorNewTab',
                    'Obfuscate' => 'editorObfuscate',
                ]),
                'moveDown' => $this->translate(['Move down' => 'editorMoveDown']),
                'moveUp' => $this->translate(['Move up' => 'editorMoveUp']),
                'textAlign' => $this->translate([
                    'Align center' => 'editorAlignCenter',
                    'Align left' => 'editorAlignLeft',
                    'Align right' => 'editorAlignRight',
                ]),
            ],
        ];
    }

    /**
     * @param array<string, string> $keys EditorJS label => Pushword translation key
     *
     * @return array<string, string>
     */
    private function translate(array $keys): array
    {
        $translated = [];
        foreach ($keys as $label => $key) {
            $translated[$label] = $this->translator->trans($key);
        }

        return $translated;
    }
}
