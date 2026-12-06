<?php

declare(strict_types=1);

namespace Pushword\Core\Component\EntityFilter\ValueObject;

use Closure;
use DOMComment;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Knp\Menu\ItemInterface;
use Masterminds\HTML5;
use Psr\Cache\CacheItemPoolInterface;
use Pushword\Core\Entity\Page;
use Pushword\Core\Service\Toc\DomCapturingHtml5;
use Pushword\Core\Service\Toc\IndexedUniqueSlugger;
use Stringable;
use Throwable;
use TOC\MarkupFixer;
use TOC\TocGenerator;

final readonly class SplitContent implements Stringable
{
    /** Comments after which headings are left out of the TOC. */
    private const array TOC_CUTOFF_MARKERS = ['stop-toc', 'end-toc'];

    /** Match PHP 8.6's default trim mask on all supported runtimes. */
    private const string MARKER_WHITESPACE = " \t\n\r\0\x0B\f";

    /** Bump when fixHeadings()'s output changes (MarkupFixer behaviour, heading extraction). */
    private const int TOC_CACHE_VERSION = 3;

    /** Every heading, plus the comments a cutoff marker could hide in, in document order. */
    private const string TOC_NODES_XPATH = '//*[local-name() = "h1" or local-name() = "h2" or local-name() = "h3"'
        .' or local-name() = "h4" or local-name() = "h5" or local-name() = "h6"] | //comment()';

    private string $chapeau;

    private string $intro;

    private string $content;

    private string $originalContent;

    /** Heading tags alone, enough for TocGenerator to build the menu from. */
    private string $tocHeadings;

    /** @var string[] */
    private array $contentParts;

    /** @param ?Closure(bool): list<string> $paragraphProvider */
    public function __construct(
        string $mainContent,
        Page $page,
        private ?CacheItemPoolInterface $cache = null,
        private ?PreparedSplitContent $prepared = null,
        private ?Closure $paragraphProvider = null,
    ) {
        if ($this->prepared instanceof PreparedSplitContent) {
            $this->chapeau = $this->prepared->chapeau;
            $content = $this->prepared->body;
        } else {
            $parsedContent = explode('<!--break-->', $mainContent, 2);
            $this->chapeau = isset($parsedContent[1]) ? $parsedContent[0] : '';
            $content = $parsedContent[1] ?? $parsedContent[0];
        }

        if (null !== $page->getCustomProperty('toc') || null !== $page->getCustomProperty('tocTitle')) {
            [$content, $intro, $originalContent, $tocHeadings] = $this->parseToc($content);
            $this->intro = $intro;
            $this->originalContent = $originalContent;
            $this->tocHeadings = $tocHeadings;
        } else {
            $this->intro = '';
            $this->originalContent = '';
            $this->tocHeadings = '';
        }

        [$this->content, $this->contentParts] = $this->splitContentToParts($content);
    }

    /**
     * @return array{string, string, string, string}
     */
    private function parseToc(string $content): array
    {
        [$content, $tocHeadings] = $this->prepared instanceof PreparedSplitContent
            ? [$content, '']
            : $this->fixHeadings($content);

        // this is a bit crazy
        // Because if there is a wrapper, it will make shit ?!
        $originalContent = $content;
        $contentParts = explode('<h', $content, 2);

        $intro = isset($contentParts[1]) ? $contentParts[0] : '';
        $content = isset($contentParts[1]) ? '<h'.$contentParts[1] : $contentParts[0];

        // Fix split
        if (str_ends_with(trim($intro, self::MARKER_WHITESPACE), '<!--break-->')) {
            $content = '<!--break-->'.$content;
        }

        return [$content, $intro, $originalContent, $tocHeadings];
    }

    /**
     * Inject the missing heading ids and serialize the headings the TOC is built
     * from. A pure function of the input string — and by far the most expensive
     * step of a page render (a full HTML5 parse + serialize round-trip) — so the
     * result is cached by content hash. No invalidation needed: a content change
     * changes the key.
     *
     * @return array{string, string} [fixed content, serialized headings]
     */
    private function fixHeadings(string $content): array
    {
        if (! $this->cache instanceof CacheItemPoolInterface) {
            return $this->doFixHeadings($content);
        }

        try {
            $item = $this->cache->getItem('pw_toc.'.hash('xxh3', self::TOC_CACHE_VERSION.'|'.$content));
            if ($item->isHit()) {
                /** @var array{string, string} */
                return $item->get();
            }

            $result = $this->doFixHeadings($content);
            $item->set($result);
            $this->cache->save($item);

            return $result;
        } catch (Throwable) {
            // A cache backend hiccup must never break rendering.
            return $this->doFixHeadings($content);
        }
    }

    /**
     * @return array{string, string}
     */
    private function doFixHeadings(string $content): array
    {
        $html5 = new DomCapturingHtml5();
        $content = new MarkupFixer($html5, new IndexedUniqueSlugger())->fix($content);

        // MarkupFixer just parsed the whole document to inject the heading ids;
        // harvest the headings from that same DOM so getToc() does not have to
        // parse it all over again.
        return [$content, $this->extractTocHeadings($html5)];
    }

    /**
     * Serialize every heading, in document order, up to the first cutoff comment.
     */
    private function extractTocHeadings(DomCapturingHtml5 $html5): string
    {
        if (! $html5->lastDocument instanceof DOMDocument) {
            return '';
        }

        $nodes = new DOMXPath($html5->lastDocument)->query(self::TOC_NODES_XPATH);

        if (false === $nodes) {
            return '';
        }

        $headings = '';
        foreach ($nodes as $node) {
            if ($node instanceof DOMComment) {
                if (\in_array(trim($node->textContent, self::MARKER_WHITESPACE), self::TOC_CUTOFF_MARKERS, true)) {
                    break;
                }

                continue;
            }

            $headings .= $html5->saveHTML($node);
        }

        return $headings;
    }

    /**
     * @return array{string, string[]}
     */
    private function splitContentToParts(string $content): array
    {
        $parsedContent = explode('<!--break-->', $content);

        if (! isset($parsedContent[1])) {
            return [$content, []];
        }

        $mainContent = $parsedContent[0];
        unset($parsedContent[0]);
        $contentParts = array_values($parsedContent);

        return [$mainContent, $contentParts];
    }

    public function getChapeau(): string
    {
        return $this->chapeau;
    }

    public function getIntro(): string
    {
        return $this->intro;
    }

    public function getContent(): string
    {
        return $this->content;
    }

    public function getBody(bool $withChapeau = false): string
    {
        return ($withChapeau ? $this->chapeau : '').$this->intro.$this->content;
    }

    /**
     * The article's opening paragraph, as plain text — what a mail or a listing
     * can quote from a page that has neither chapeau nor intro.
     *
     * Only a top-level paragraph counts, and whatever precedes it is skipped: an
     * article may open on a figure or on an interactive block, and the labels
     * inside that block are not an opening. A page holding no paragraph at all —
     * a tool with a heading and a widget — returns nothing, which is the honest
     * answer and lets the caller leave the slot empty.
     */
    public function getFirstParagraph(): string
    {
        return $this->getParagraphs()[0] ?? '';
    }

    /**
     * Every top-level paragraph, as plain text, in document order — the whole of
     * what {@see getFirstParagraph()} takes one of, for a caller that wants to
     * quote more of the opening than a single paragraph.
     *
     * Headings, figures and interactive blocks are left out rather than
     * flattened: run together as text they read as noise, and a caller taking
     * the first N characters would spend them on a widget's labels.
     *
     * `$withChapeau` reaches above the `<!--break-->` for callers quoting the
     * article from its very top; the default keeps the reading
     * {@see getFirstParagraph()} has always had.
     *
     * @return list<string>
     */
    public function getParagraphs(bool $withChapeau = false): array
    {
        if ($this->paragraphProvider instanceof Closure) {
            return ($this->paragraphProvider)($withChapeau);
        }

        if ($this->prepared instanceof PreparedSplitContent) {
            return $withChapeau ? $this->prepared->paragraphsWithChapeau : $this->prepared->paragraphs;
        }

        return $this->paragraphsIn($withChapeau ? $this->getBody(true) : $this->content);
    }

    /** @return list<string> */
    private function paragraphsIn(string $html): array
    {
        $paragraphs = [];

        foreach (new HTML5()->loadHTMLFragment($html)->childNodes as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }

            if ('p' !== $node->nodeName) {
                continue;
            }

            $text = trim((string) preg_replace('/\s+/', ' ', $node->textContent));

            if ('' !== $text) {
                $paragraphs[] = $text;
            }
        }

        return $paragraphs;
    }

    /** @return string[] */
    public function getContentParts(): array
    {
        return $this->contentParts;
    }

    public function getToc(bool $html = true): ItemInterface|string
    {
        if ('' === $this->originalContent) {
            return '';
        }

        if ($this->prepared instanceof PreparedSplitContent) {
            return $html ? $this->prepared->getToc() : $this->prepared->getMenu();
        }

        return $html ? new TocGenerator()->getHtmlMenu($this->tocHeadings, 2)
            : new TocGenerator()->getMenu($this->tocHeadings, 2);
    }

    public function __toString(): string
    {
        return $this->getBody(true);
    }
}
