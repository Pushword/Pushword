<?php

declare(strict_types=1);

namespace Pushword\Core\Service\Markdown;

use Exception;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\Attributes\AttributesExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\InlinesOnly\InlinesOnlyExtension;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\Extension\TaskList\TaskListExtension;
use League\CommonMark\MarkdownConverter;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Pushword\Core\Component\EntityFilter\Filter\Date;
use Pushword\Core\Repository\MediaRepository;
use Pushword\Core\Service\LinkProvider;
use Pushword\Core\Service\Markdown\Extension\NoticeExtension;
use Pushword\Core\Service\Markdown\Extension\PushwordExtension;
use Pushword\Core\Service\NativeWorker;
use Pushword\Core\Site\SiteConfig;
use Pushword\Core\Site\SiteRegistry;
use Pushword\Core\Twig\MediaExtension;
use Pushword\Core\Utils\MarkdownUtils;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;
use Twig\Attribute\AsTwigFilter;
use Twig\Environment as Twig;

class MarkdownParser implements ResetInterface
{
    /**
     * Bump when the renderer configuration changes in a way that
     * alters output, to invalidate previously cached fragments.
     */
    private const int CACHE_VERSION = 50;

    private const int NATIVE_CACHE_VERSION = 4;

    private readonly Date $dateFilter;

    private ?TempestMarkdownRenderer $tempestRenderer = null;

    private ?string $cacheVersion = null;

    private readonly ?NativeWorker $nativeWorker;

    private bool $nativeFailed = false;

    private ?MarkdownConverter $converter = null;

    private ?MarkdownConverter $inlineConverter = null;

    private ?PushwordExtension $pushwordExtension = null;

    public function __construct(
        private readonly LinkProvider $linkProvider,
        private readonly MediaExtension $mediaExtension,
        private readonly SiteRegistry $apps,
        private readonly Twig $twig,
        #[Autowire(service: 'cache.pushword_markdown')]
        private readonly ?CacheItemPoolInterface $cache = null,
        #[Autowire(service: 'cache.pushword_media')]
        private readonly ?CacheItemPoolInterface $versionCache = null,
        #[Autowire(param: 'pw.native_markdown_renderer')]
        ?string $nativeBinary = null,
        #[Autowire(param: 'pw.native_content_analyzer_timeout')]
        float $nativeTimeout = 5.0,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
        $this->nativeWorker = null !== $nativeBinary && '' !== $nativeBinary ? new NativeWorker($nativeBinary, $nativeTimeout) : null;
        $this->dateFilter = new Date($apps);
    }

    /**
     * Convert markdown to HTML, blocks included.
     */
    #[AsTwigFilter('markdown', isSafe: ['html'])]
    public function transform(string $text): string
    {
        return $this->convertCached('pw_md.', $text, false);
    }

    public function hasNativeMarkdown(): bool
    {
        return $this->nativeWorker instanceof NativeWorker && ! $this->nativeFailed;
    }

    /**
     * Probe already-prepared Markdown blocks in one request. Cache hits and
     * accepted native results are strings; declines are left to the PHP caller.
     *
     * @param list<string> $texts
     *
     * @return list<?string>
     */
    public function renderNativeMany(array $texts): array
    {
        $results = array_fill(0, \count($texts), null);
        $worker = $this->nativeWorker;
        if ([] === $texts || ! $worker instanceof NativeWorker || $this->nativeFailed) {
            return $results;
        }

        $pending = [];
        $keys = [];
        $context = null;
        $cache = $this->cache;
        foreach ($texts as $index => $text) {
            // The native renderer cannot expand elapsed-time shortcodes or Twig notices.
            if (str_contains($text, 'yearsSince(') || str_contains($text, 'durationSince(') || MarkdownUtils::mayContainNotice($text)) {
                continue;
            }

            if ($cache instanceof CacheItemPoolInterface) {
                $hash = hash('xxh3', $this->cacheKeyVersion($text).'|'.$text);
                $keys[$index] = 'pw_mdn'.self::NATIVE_CACHE_VERSION.'.'.$hash;

                try {
                    foreach (['pw_md.'.$hash, $keys[$index]] as $key) {
                        $item = $cache->getItem($key);
                        if ($item->isHit() && \is_string($item->get())) {
                            $results[$index] = $item->get();

                            continue 2;
                        }
                    }
                } catch (Throwable) {
                    // Cache availability does not affect rendering.
                }
            }

            $context ??= [
                'fenced_code_pre_class' => $this->apps->get()->getStr(SiteConfig::FENCED_CODE_PRE_CLASS),
                'locale' => $this->apps->getLocale(),
                'allow_obfuscated_links' => $this->linkProvider->canRenderObfuscatedMarkdownLinkNatively(),
            ];
            $pending[$index] = ['markdown' => $text] + $context;
            if (str_contains($text, 'date(')) {
                $dateValues = $this->dateValues($text);
                if ([] !== $dateValues) {
                    $pending[$index]['date_values'] = $dateValues;
                }
            }
        }

        if ([] === $pending) {
            return array_values($results);
        }

        try {
            $response = $worker->request('render_markdown', array_values($pending));
            foreach ($response as $html) {
                if (null !== $html && ! \is_string($html)) {
                    throw new RuntimeException('Invalid native Markdown response.');
                }
            }
        } catch (Throwable $throwable) {
            $worker->reset();
            $this->nativeFailed = true;
            $this->logger->warning('Native Markdown rendering failed; using PHP until the service is reset.', ['exception' => $throwable]);

            return array_values($results);
        }

        foreach (array_keys($pending) as $offset => $index) {
            $html = $response[$offset];
            $results[$index] = $html;
            if (null === $html || ! $cache instanceof CacheItemPoolInterface) {
                continue;
            }

            try {
                $item = $cache->getItem($keys[$index]);
                $item->set($html);
                $cache->save($item);
            } catch (Throwable) {
                // The computed result remains usable without a cache write.
            }
        }

        return array_values($results);
    }

    /** @return array<string, string> */
    private function dateValues(string $text): array
    {
        preg_match_all('/date\([^)]+\)/', $text, $matches);
        $values = [];
        foreach (array_unique($matches[0]) as $shortcode) {
            $values[$shortcode] = $this->dateFilter->convertDateShortCode($shortcode, $this->apps->get()->locale);
        }

        return $values;
    }

    public function reset(): void
    {
        // The worker gets the full site context in each batch and is closed on failure or destruction.
        $this->nativeFailed = false;
        $this->cacheVersion = null;
        $this->converter = null;
        $this->inlineConverter = null;
    }

    /**
     * Convert markdown to HTML without ever emitting a block tag — no `<p>`.
     *
     * For short texts injected inside existing markup (a component lede, a
     * caption, a subtitle): links, emphasis, inline code, strikethrough,
     * `{attributes}`, raw inline HTML and Pushword inline shortcodes are
     * rendered; block syntax (`#`, `-`, `>`, tables…) stays literal text and
     * blank lines don't create paragraphs — meant for one-line inputs.
     */
    #[AsTwigFilter('markdown_inline', isSafe: ['html'])]
    public function transformInline(string $text): string
    {
        return trim($this->convertCached('pw_mdi.', $text, true));
    }

    /**
     * The input is the post-Twig block text, so any dynamic content (snippets,
     * page lists, galleries) is already baked into $text and thus into the cache
     * key. Notices resolve Twig templates during conversion and bypass this cache.
     * Images use the media version token (see cacheKeyVersion()). Elapsed-time fragments
     * refresh daily so an anniversary does not require saving the page. date()
     * shortcodes are cached as-is: the key hashes the text, so a fragment keeps its
     * date until that text changes, the pool entry expires (MARKDOWN_CACHE_LIFETIME
     * in PushwordCoreExtension) or, for image fragments, the media version bumps.
     * That staleness is accepted.
     *
     * Baking the rendered output into the key is also why **a Twig function callable
     * from a page body has to be deterministic**: draw an id from random(), and every
     * render of every page holding the call writes a fresh entry that nothing will
     * ever read back. The pool grows without bound, never hits, and a static build
     * rewrites files whose content did not change. `{{ reviews() }}` did exactly that
     * until rc852 — {@see \Pushword\Conversation\Tests\Twig\ReviewListDeterminismTest}.
     */
    private function convertCached(string $keyPrefix, string $text, bool $inline): string
    {
        if (! $inline && MarkdownUtils::mayContainNotice($text)) {
            return $this->convert($text, false);
        }

        return $this->literal($text, $inline) ?? $this->cached($keyPrefix, $text, fn (): string => $this->convert($text, $inline));
    }

    private function literal(string $text, bool $inline): ?string
    {
        if ('' === $text) {
            return '';
        }

        if (! $this->isLiteral($text)) {
            return null;
        }

        $escaped = str_replace('"', '&quot;', $text);

        return $inline ? $escaped : '<p>'.$escaped."</p>\n";
    }

    private function isLiteral(string $text): bool
    {
        // The allowlist excludes Markdown delimiters and the zero that can start a phone number.
        return '' === $text || (! str_contains($text, '0')
            && 1 === preg_match('/\A\p{L}[\p{L}\p{M}\p{N} \x{00A0}\x{202F}\'"’.,;:!?«»“”–—…-]*\z/u', $text));
    }

    /**
     * Cache consecutive text blocks together to avoid a file for every paragraph.
     * Each block is still parsed independently. The positions are for diagnostics
     * only, so moving a run within a page does not invalidate it.
     *
     * @param array<int, string> $blocks
     */
    public function transformBlocks(array $blocks): string
    {
        if (1 === \count($blocks) || ! $this->cache instanceof CacheItemPoolInterface
            || array_all($blocks, $this->isLiteral(...)) || array_any($blocks, MarkdownUtils::mayContainNotice(...))) {
            return $this->renderBlocks($blocks, useFragmentCache: true);
        }

        return $this->cached('pw_mdb.', serialize(array_values($blocks)), fn (): string => $this->renderBlocks($blocks, useFragmentCache: false));
    }

    /** @param array<int, string> $blocks */
    private function renderBlocks(array $blocks, bool $useFragmentCache): string
    {
        $html = '';
        foreach ($blocks as $index => $block) {
            try {
                $content = $useFragmentCache
                    ? $this->transform($block)
                    : $this->literal($block, false) ?? $this->convert($block, false);
                $html .= $content."\n\n";
            } catch (Exception $error) {
                throw self::blockError($index, $block, $error);
            }
        }

        return $html;
    }

    public static function blockError(int $index, string $part, Exception $error): Exception
    {
        return new Exception(\sprintf('Error in markdown block #%d: "%s" — %s', $index + 1, mb_substr(trim($part), 0, 100), $error->getMessage()), 0, $error);
    }

    /** @param callable(): string $render */
    private function cached(string $keyPrefix, string $text, callable $render): string
    {
        if (! $this->cache instanceof CacheItemPoolInterface) {
            return $render();
        }

        try {
            $item = $this->cache->getItem($keyPrefix.hash('xxh3', $this->cacheKeyVersion($text).'|'.$text));
            if ($item->isHit()) {
                /** @var string */
                return $item->get();
            }
        } catch (Throwable) {
            // A cache backend hiccup must never break rendering.
            return $render();
        }

        $html = $render();

        try {
            $item->set($html);
            $this->cache->save($item);
        } catch (Throwable) {
            // Rendering succeeded even if the cache write did not.
        }

        return $html;
    }

    /**
     * Tempest declines the syntax it cannot render faithfully (multi-attribute
     * `{…}`, ambiguous emphasis…); CommonMark renders those fragments, so a page
     * never fails on Markdown that rendered before Tempest.
     */
    private function convert(string $text, bool $inline): string
    {
        $renderer = $this->tempestRenderer ??= new TempestMarkdownRenderer($this->linkProvider, $this->apps, $this->twig, $this->mediaExtension);
        $html = $inline ? $renderer->renderInline($text) : $renderer->render($text);
        if (null !== $html) {
            return $html;
        }

        $this->logger->notice('Markdown rendered by CommonMark: Tempest declined it.', ['markdown' => mb_substr($text, 0, 160)]);

        return ($inline ? $this->inlineConverter() : $this->converter())->convert($text)->getContent();
    }

    private function converter(): MarkdownConverter
    {
        if ($this->converter instanceof MarkdownConverter) {
            return $this->converter;
        }

        $environment = new Environment();
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new AttributesExtension());
        $environment->addExtension(new StrikethroughExtension());
        $environment->addExtension(new TableExtension());
        $environment->addExtension(new TaskListExtension());
        $environment->addExtension($this->pushwordExtension());
        $environment->addExtension(new NoticeExtension($this->twig, $this->apps));

        return $this->converter = new MarkdownConverter($environment);
    }

    private function inlineConverter(): MarkdownConverter
    {
        if ($this->inlineConverter instanceof MarkdownConverter) {
            return $this->inlineConverter;
        }

        $environment = new Environment();
        $environment->addExtension(new InlinesOnlyExtension());
        $environment->addExtension(new AttributesExtension());
        $environment->addExtension(new StrikethroughExtension());
        // PushwordExtension's ImageRenderer (priority 10) overrides InlinesOnly's,
        // so `![](…)` stays media-rendered and cacheKeyVersion()'s image
        // detection applies to inline fragments too.
        $environment->addExtension($this->pushwordExtension());

        return $this->inlineConverter = new MarkdownConverter($environment);
    }

    private function pushwordExtension(): PushwordExtension
    {
        return $this->pushwordExtension ??= new PushwordExtension($this->linkProvider, $this->mediaExtension, $this->apps, $this->dateFilter);
    }

    /**
     * Version token for a fragment's cache key.
     *
     * Image rendering (Markdown `![](…)` → ImageRenderer → media table) is the
     * only convert-time media dependency. A fragment with no Markdown image is
     * media-independent: it keeps the bare parser version and stays cached across
     * media writes. Only image-bearing fragments mix in the media version. Raw
     * `<img>` HTML (e.g. from gallery shortcodes already expanded by Twig) is
     * emitted verbatim by the Markdown renderer, so it is media-independent here too.
     *
     * A fragment also carries whichever per-site render setting its own syntax can
     * reach: image sizes and the page locale for an image, `fenced_code_pre_class` for a fenced
     * block, or the site locale for a date or duration. This pool is content-keyed
     * and shared by every host, so without these settings
     * two apps rendering the same markdown collide on one entry, and editing a
     * value never invalidates anything — the pool lives beside the cache dir
     * precisely to survive cache:clear. Appending them only where the syntax
     * appears is what keeps the invalidation surgical, and what lets a fragment
     * reaching neither still serve every host from one entry.
     */
    private function cacheKeyVersion(string $text): string
    {
        $version = (string) self::CACHE_VERSION;

        if (str_contains($text, '![')) {
            $version = $this->cacheVersion().'s'.$this->apps->get()->getStr(SiteConfig::BODY_IMAGE_SIZES).'l'.$this->apps->getLocale();
        }

        if (str_contains($text, '```') || str_contains($text, '~~~')) {
            $version .= 'p'.$this->apps->get()->getStr(SiteConfig::FENCED_CODE_PRE_CLASS);
        }

        $phone = (str_contains($text, '0') || str_contains($text, '+33'))
            && 1 === preg_match('/(?:(?:\+|00)33|0)(?:\s|&nbsp;|\xC2\xA0)*[1-9](?:(?:[\s.-]|&nbsp;|\xC2\xA0)*\d{2}){4}/u', $text);
        if (str_contains($text, '#[') || $phone) {
            $version .= 'a'.(int) $this->linkProvider->canRenderObfuscatedMarkdownLinkNatively();
        }

        if ($phone) {
            $version .= 'l'.$this->apps->getLocale();
        }

        if (str_contains($text, 'durationSince(') || false !== stripos($text, 'date(')) {
            $version .= 'l'.$this->apps->get()->locale;
        }

        if (str_contains($text, 'yearsSince(') || str_contains($text, 'durationSince(')) {
            $version .= 'y'.date('Y-m-d');
        }

        return $version;
    }

    /**
     * Version token mixing the parser's own version with the media version, so
     * cached fragments are invalidated whenever a media changes (image rendering
     * depends on the media table). The media version is read from cache.pushword_media — the
     * counter the media lifecycle listener bumps on every write — never via a DB
     * query, so this stays safe to call mid-render while another result set is
     * being iterated (e.g. during pw:static).
     */
    private function cacheVersion(): string
    {
        if (null !== $this->cacheVersion) {
            return $this->cacheVersion;
        }

        $mediaVersion = 0;
        if ($this->versionCache instanceof CacheItemPoolInterface) {
            $item = $this->versionCache->getItem(MediaRepository::VERSION_CACHE_KEY);
            $mediaVersion = $item->isHit() && \is_int($item->get()) ? $item->get() : 0;
        }

        return $this->cacheVersion = self::CACHE_VERSION.'m'.$mediaVersion;
    }
}
