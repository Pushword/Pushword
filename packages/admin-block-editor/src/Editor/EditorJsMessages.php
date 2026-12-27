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
        'Upload failed. Please try again.' => 'editorMediaUploadFailed',
    ];

    /** The form of the quiz block, and the words a quiz falls back to when it sets none. */
    private const array QUIZ = [
        '%count% answer' => 'editorQuizAnswerCount',
        '%count% answers' => 'editorQuizAnswersCount',
        '%count% point' => 'editorQuizPointCount',
        '%count% points' => 'editorQuizPointsCount',
        'After each question' => 'editorQuizFeedbackImmediate',
        'Answer' => 'editorQuizAnswer',
        'Answer image (optional)' => 'editorQuizAnswerImage',
        'Answer numbering' => 'editorQuizNumbering',
        'Assessment (lowest answer value)' => 'editorQuizModeAssessment',
        'At the end' => 'editorQuizFeedbackEnd',
        'Back' => 'editorQuizLabelBack',
        'Band' => 'editorQuizBand',
        'Better than {p}% of participants' => 'editorQuizLabelBetter',
        'Browse the media library' => 'editorQuizBrowseMedia',
        'Change my answers' => 'editorQuizLabelEditAnswers',
        'Click to add a point, again to raise it, past ×%max% to clear it' => 'editorQuizChipHelp',
        'Confirm answer' => 'editorQuizLabelConfirm',
        'Conversation form type' => 'editorQuizFormType',
        'Declare a profile above first' => 'editorQuizDeclareProfile',
        'Description (shown on the result card)' => 'editorQuizProfileDescription',
        'Difficulty' => 'editorQuizDifficulty',
        'End form (optional)' => 'editorQuizEndForm',
        'Explanation' => 'editorQuizLabelExplanation',
        'Explanation (shown after answering)' => 'editorQuizExplanation',
        'Heading above the form (call to action)' => 'editorQuizFormTitle',
        'Hint (optional)' => 'editorQuizHint',
        'Image alt text' => 'editorQuizImageAlt',
        'Image filename — also the video poster' => 'editorQuizQuestionImage',
        'Key (short handle, e.g. naxos)' => 'editorQuizProfileKey',
        'Knowledge quiz' => 'editorQuizModeQuiz',
        'Knowledge quiz with difficulty levels (tabs)' => 'editorQuizModeLevels',
        'Labels (optional — override the default words)' => 'editorQuizLabels',
        'Level' => 'editorQuizLevel',
        'Mark as a correct answer' => 'editorQuizMarkCorrect',
        'Media alt text (required for video)' => 'editorQuizMediaAlt',
        'Media picker not available' => 'editorMediaPickerUnavailable',
        'Message (Markdown)' => 'editorQuizBandMessage',
        'min %' => 'editorQuizMinimumPercent',
        'Minimum value' => 'editorQuizMinimumValue',
        'Next level' => 'editorQuizLabelNextLevel',
        'No answer leads here' => 'editorQuizProfileUnreachable',
        'No answer weighs a profile' => 'editorQuizQuestionMute',
        'No numbering' => 'editorQuizNoNumbering',
        'Pass % (default 50)' => 'editorQuizPass',
        'Personality test (answers weigh profiles)' => 'editorQuizModeProfile',
        'Profile' => 'editorQuizProfile',
        'Profiles (personality results)' => 'editorQuizProfiles',
        'Question' => 'editorQuizQuestion',
        'Question text' => 'editorQuizQuestionText',
        'questions' => 'editorQuizLabelQuestions',
        'Quiz' => 'editorQuiz',
        'Quiz type' => 'editorQuizType',
        'Record completed attempts' => 'editorQuizRecordResults',
        'Remove answer' => 'editorQuizRemoveAnswer',
        'Remove level' => 'editorQuizRemoveLevel',
        'Remove profile' => 'editorQuizRemoveProfile',
        'Remove question' => 'editorQuizRemoveQuestion',
        'Restart the quiz' => 'editorQuizLabelRestart',
        'Result image (optional)' => 'editorQuizResultImage',
        'Results and comparisons' => 'editorQuizStatistics',
        'Score bands (optional)' => 'editorQuizBands',
        'See my result' => 'editorQuizLabelFinish',
        'Show participant comparisons' => 'editorQuizShowComparison',
        'Tab label (defaults to difficulty)' => 'editorQuizLevelLabel',
        'Title' => 'editorQuizTitle',
        'Title (shown on the result card)' => 'editorQuizProfileTitle',
        'Topic (optional)' => 'editorQuizTopic',
        'Type' => 'editorQuizKind',
        'Untitled profile' => 'editorQuizUntitledProfile',
        'Upload a file' => 'editorQuizUploadFile',
        'Upload failed' => 'editorUploadFailed',
        'Value' => 'editorQuizValue',
        'Video URL (optional)' => 'editorQuizVideoUrl',
        'When to reveal the answer' => 'editorQuizFeedback',
        'Your profile:' => 'editorQuizLabelProfile',
        'Your score:' => 'editorQuizLabelScore',
        '{p}% got the same profile' => 'editorQuizLabelShare',
        '{p}% got the same result' => 'editorQuizLabelShareResult',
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
        'Heading' => 'editorHeading',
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
                'Checklist' => 'editorListChecklist',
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
                'Ordered List' => 'editorListOrdered',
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
                'Unordered List' => 'editorListUnordered',
            ]),
            'tools' => [
                'attaches' => $this->translate([
                    ...self::MEDIA,
                    'File title' => 'editorAttachmentTitle',
                ]),
                'card_list' => $this->translate([
                    'Add card' => 'editorCardListAdd',
                    'Button Label' => 'editorCardListButtonLabel',
                    'Button Link' => 'editorCardListButtonLink',
                    'Description' => 'editorCardListDescription',
                    'ID (anchor)' => 'editorCardListId',
                    'Image' => 'editorImage',
                    'Info Label' => 'editorCardListInfoLabel',
                    'Learn more' => 'editorCardListLearnMore',
                    'Link' => 'editorLink',
                    'Media picker not available' => 'editorMediaPickerUnavailable',
                    'No page has this slug' => 'editorCardListUnknownSlug',
                    'Obfuscate link' => 'editorCardListObfuscateLink',
                    'Page slug...' => 'editorCardListPageSlug',
                    'Select' => 'editorSelect',
                    'Show info button' => 'editorCardListShowInfo',
                    'Title' => 'editorNoticeTitle',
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
                    'Video URL (e.g. https://youtube.com/watch?v=…)' => 'editorEmbedUrl',
                ]),
                'gallery' => $this->translate([
                    ...self::MEDIA,
                    'Convert to image' => 'editorConvertToImage',
                    'Move image left' => 'editorMoveImageLeft',
                    'Move image right' => 'editorMoveImageRight',
                    'This media is already in the gallery.' => 'editorMediaAlreadyInGallery',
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
                    'Checklist' => 'editorListChecklist',
                    'Counter type' => 'editorListCounterType',
                    'Lower Alpha' => 'editorListLowerAlpha',
                    'Lower Roman' => 'editorListLowerRoman',
                    'Numeric' => 'editorListNumeric',
                    'Ordered' => 'editorListOrdered',
                    'Start with' => 'editorListStart',
                    'Turn this item into a paragraph' => 'editorTurnListItemIntoParagraph',
                    'Unordered' => 'editorListUnordered',
                    'Upper Alpha' => 'editorListUpperAlpha',
                    'Upper Roman' => 'editorListUpperRoman',
                ]),
                'pages_list' => $this->translate([
                    'Cards' => 'editorPagesListDisplayCard',
                    'Format' => 'editorPagesListFormat',
                    'Heaviest first, then newest' => 'editorPagesListOrderWeight',
                    'List' => 'editorPagesListDisplayList',
                    'Newest first' => 'editorPagesListOrderNewest',
                    'No parameters' => 'editorNoParameters',
                    'Number of pagination pages' => 'editorPagesListMaxPages',
                    'Oldest first' => 'editorPagesListOrderOldest',
                    'Order of the search' => 'editorPagesListOrderSearch',
                    'Order of the search, then heaviest and newest' => 'editorPagesListOrderSearchWeight',
                    'Order' => 'editorPagesListOrder',
                    'Pages shown at once' => 'editorPagesListMax',
                    'Say which pages to list first.' => 'editorPagesListIncomplete',
                    'Scrolling row of cards' => 'editorPagesListDisplayScroll',
                ]),
                'quiz' => $this->translate(self::QUIZ),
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
                'clickableTune' => $this->translate(['Clickable' => 'editorClickable']),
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
