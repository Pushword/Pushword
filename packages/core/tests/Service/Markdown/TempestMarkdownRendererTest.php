<?php

declare(strict_types=1);

namespace Pushword\Core\Tests\Service\Markdown;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\MarkdownConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pushword\Core\Event\PushwordEvents;
use Pushword\Core\Service\Markdown\TempestMarkdownRenderer;
use Pushword\Core\Tests\Support\HtmlEquivalence;

final class TempestMarkdownRendererTest extends TestCase
{
    /** @return iterable<string, array{string, ?string}> */
    public static function cases(): iterable
    {
        yield 'Mermaid remains escaped code for browser rendering' => [
            "```mermaid\nflowchart LR\n A[<start>] --> B\n```",
            "<pre><code class=\"language-mermaid\">flowchart LR\n A[&lt;start&gt;] --&gt; B\n</code></pre>\n",
        ];
        yield 'plain text' => ['Une marche en montagne.', "<p>Une marche en montagne.</p>\n"];
        yield 'escaped quote' => ['Une « marche » dite "facile".', "<p>Une « marche » dite &quot;facile&quot;.</p>\n"];
        yield 'heading without Tempest id' => ['## Une marche facile', "<h2>Une marche facile</h2>\n"];
        yield 'heading with a Tempest trailing id' => ['## Une marche ## facile', "<h2>Une marche</h2>\n"];
        yield 'heading with a bare trailing marker' => ['## Une marche ##', "<h2>Une marche</h2>\n"];
        yield 'heading with an accent keeps no id' => ['## Étape à Prébois', "<h2>Étape à Prébois</h2>\n"];
        yield 'heading quote' => ['### La "montagne"', "<h3>La &quot;montagne&quot;</h3>\n"];
        yield 'numbered heading with emphasis' => ['### 1. Etape **facile**', "<h3>1. Etape <strong>facile</strong></h3>\n"];
        yield 'emphasis' => ['Une **marche** et _un voyage_.', "<p>Une <strong>marche</strong> et <em>un voyage</em>.</p>\n"];
        yield 'ordinary link' => ['Voir [la marche](/marche).', "<p>Voir <a href=\"/marche\">la marche</a>.</p>\n"];
        yield 'quoted link label' => ['Voir ["la marche"](/marche).', "<p>Voir <a href=\"/marche\">&quot;la marche&quot;</a>.</p>\n"];
        yield 'fragment link and text quote' => ['Voir [les dates](#dates) en "2026".', "<p>Voir <a href=\"#dates\">les dates</a> en &quot;2026&quot;.</p>\n"];
        yield 'inline code' => ['Un `code` simple.', "<p>Un <code>code</code> simple.</p>\n"];
        yield 'inline code inside bold preserves code text' => ['**`a < b &lt;`**', "<p><strong><code>a &lt; b &amp;lt;</code></strong></p>\n"];
        yield 'leading heading id' => ["{id=programme}\n## Une marche facile", "<h2 id=\"programme\">Une marche facile</h2>\n"];
        yield 'leading paragraph id' => ["{id=programme}\nUne marche facile", "<p id=\"programme\">Une marche facile</p>\n"];
        yield 'paragraph class' => ['Ce que ça demande {.pp-kicker}', "<p class=\"pp-kicker\">Ce que ça demande</p>\n"];
        yield 'heading class' => ['## Une marche {.pp-kicker}', "<h2 class=\"pp-kicker\">Une marche</h2>\n"];
        yield 'heading class and id' => ["{id=rdv .ico-location}\n## Rendez-vous", "<h2 class=\"ico-location\" id=\"rdv\">Rendez-vous</h2>\n"];
        yield 'inline heading class and id' => ['## Hi {.a #b}', "<h2 class=\"a\" id=\"b\">Hi</h2>\n"];
        yield 'link class' => ['Voir [la marche](/marche){.ninja}.', "<p>Voir <a class=\"ninja\" href=\"/marche\">la marche</a>.</p>\n"];
        yield 'link class containing a colon' => ['[CTA](/europe){.block .hover:underline}', "<p><a class=\"block hover:underline\" href=\"/europe\">CTA</a></p>\n"];
        yield 'mixed link classes' => ['[A](/a){.ninja} et [B](/b).', "<p><a class=\"ninja\" href=\"/a\">A</a> et <a href=\"/b\">B</a>.</p>\n"];
        yield 'unordered list' => ["- Une marche\n- Un voyage", "<ul>\n<li>Une marche</li>\n<li>Un voyage</li>\n</ul>\n"];
        yield 'task list checkboxes' => ["- [x] Done\n- [ ] Pending", "<ul>\n<li><input checked=\"\" disabled=\"\" type=\"checkbox\"> Done</li>\n<li><input disabled=\"\" type=\"checkbox\"> Pending</li>\n</ul>\n"];
        yield 'list with link class' => ["- [Une marche](/marche){.ninja}\n- Un voyage", "<ul>\n<li><a class=\"ninja\" href=\"/marche\">Une marche</a></li>\n<li>Un voyage</li>\n</ul>\n"];
        yield 'namespaced PHP class in list code' => ['- **Events:** See `'.PushwordEvents::class.'`.', "<ul>\n<li><strong>Events:</strong> See <code>Pushword\\Core\\Event\\PushwordEvents</code>.</li>\n</ul>\n"];
        yield 'wrapped link label in list' => ["- The [ELTS\n  price](/pricing) increased.", "<ul>\n<li>The <a href=\"/pricing\">ELTS\nprice</a> increased.</li>\n</ul>\n"];
        yield 'ordered list' => ['1. Etape', "<ol>\n<li>Etape</li>\n</ol>\n"];
        yield 'ordered list start' => ['2. Etape', "<ol start=\"2\">\n<li>Etape</li>\n</ol>\n"];
        yield 'soft break' => ["Une ligne\nDeux lignes", "<p>Une ligne\nDeux lignes</p>\n"];
        yield 'horizontal rule despite Tempest front matter' => ['---', "<hr />\n"];
        yield 'literal tilde' => ['Environ ~800 m.', "<p>Environ ~800 m.</p>\n"];
        yield 'tilde in emphasis' => ['_~11 km_', "<p><em>~11 km</em></p>\n"];
        yield 'empty input' => ['', ''];
        yield 'simple fourth-level heading' => ['#### Fin', "<h4>Fin</h4>\n"];
        yield 'spaced asterisk rule' => ['* * *', "<hr />\n"];
        yield 'triple emphasis' => ['***marche***', "<p><strong><em>marche</em></strong></p>\n"];
        yield 'ordinary double underscores' => ['Le texte __important__ reste compatible.', "<p>Le texte <strong>important</strong> reste compatible.</p>\n"];
        yield 'numbered underscore stays literal' => ['3_h de marche._', "<p>3_h de marche._</p>\n"];
        yield 'malformed marker keeps subsequent number literal' => ["1)Départ\n2) Retour", "<p>1)Départ\n2) Retour</p>\n"];
        yield 'ambiguous bold follows Tempest emphasis' => ['pain**, mais les** horaires\\*\\*', "<p>pain<strong>, mais les</strong> horaires**</p>\n"];
        yield 'ambiguous underscore across hard break follows Tempest emphasis' => ["word_.  \nNext._", "<p>word<em>.<br />\nNext.</em></p>\n"];
        yield 'intraword underscores stay literal' => ['a_b_c', "<p>a_b_c</p>\n"];
        yield 'strikethrough' => ['~~marche~~', "<p><del>marche</del></p>\n"];
        yield 'trailing space in emphasis stays literal' => ['_Une marche _', "<p>_Une marche _</p>\n"];
        yield 'trailing space in bold stays literal' => ['**Une marche **', "<p>**Une marche **</p>\n"];
        yield 'literal brackets stay literal' => ['Voir [LIEN_AFFILIATION] ici.', "<p>Voir [LIEN_AFFILIATION] ici.</p>\n"];
        yield 'social handles stay literal' => ['Suivez {x:example}, {gh:example} et {bsky:example}.', "<p>Suivez {x:example}, {gh:example} et {bsky:example}.</p>\n"];
        yield 'social handle in a list stays literal' => ['- {gh:example}', "<ul>\n<li>{gh:example}</li>\n</ul>\n"];
        yield 'quoted link destination' => ['[marche](a"b)', "<p><a href=\"a%22b\">marche</a></p>\n"];
        yield 'image in custom star list uses CommonMark' => ["* Départ\n* ![](carte.jpg)", null];
        yield 'unicode link destination is encoded' => ['[marche](école)', "<p><a href=\"%C3%A9cole\">marche</a></p>\n"];
        yield 'space in link destination stays literal' => ['[marche](a b)', "<p>[marche](a b)</p>\n"];
        yield 'apostrophe in inline code keeps the same code text' => ["Un `x'y` code.", "<p>Un <code>x'y</code> code.</p>\n"];
        yield 'named link class' => ['[la marche](/marche){class="ninja"}', "<p><a class=\"ninja\" href=\"/marche\">la marche</a></p>\n"];
        yield 'link with class and id' => ['[link](/docs){.button #docs}', "<p><a class=\"button\" id=\"docs\" href=\"/docs\">link</a></p>\n"];
        yield 'obfuscated link uses CommonMark' => ['#[la marche](/marche)', null];
        yield 'obfuscated link with two attributes uses CommonMark' => ['#[*Café*](https://example.com/café){.button target="_blank"}', null];
        yield 'obfuscated link with id uses CommonMark' => ['#[docs](/docs){#main-link}', null];
        yield 'email without extension stays literal' => ['contact@example.com', "<p>contact@example.com</p>\n"];
        yield 'phone uses Pushword' => ['01 23 45 67 89', null];
        yield 'international phone uses Pushword' => ['+33 7 81 32 36 55', null];
        yield 'date uses Pushword' => ['date(Y)', null];
        yield 'elapsed years use Pushword' => ['yearsSince(2014)', null];
        yield 'elapsed duration uses Pushword' => ['durationSince(2014-06-15)', null];
        yield 'attributed list' => ["{id=programme}\n- Etape", "<ul id=\"programme\">\n<li>Etape</li>\n</ul>\n"];
        yield 'leading hash heading id' => ["{#programme}\n## Une marche facile", "<h2 id=\"programme\">Une marche facile</h2>\n"];
        yield 'leading hash paragraph id' => ["{#programme}\nUne marche facile", "<p id=\"programme\">Une marche facile</p>\n"];
        yield 'same-line leading paragraph class' => ['{.ico-tip} Les **photos**.', "<p class=\"ico-tip\">Les <strong>photos</strong>.</p>\n"];
        yield 'same-line class before emphasis' => ['{.ico-tip} **photos**', "<p class=\"ico-tip\"><strong>photos</strong></p>\n"];
        yield 'same-line leading paragraph id' => ['{#photos} Les **images**.', "<p id=\"photos\">Les <strong>images</strong>.</p>\n"];
        yield 'same-line leading paragraph class with soft wrap' => ["{.ico-tip} Les **photos**.\nEncore *plus*.", "<p class=\"ico-tip\">Les <strong>photos</strong>.\nEncore <em>plus</em>.</p>\n"];
        yield 'same-line attribute before literal heading marker uses CommonMark' => ['{.ico-tip} # Titre', null];
        yield 'same-line leading paragraph attributes use CommonMark' => ['{.note #more} Les **détails**.', null];
        yield 'same-line named attribute uses CommonMark' => ['{data-role="note"} Un *conseil*.', null];
        yield 'same-line leading paragraph named id' => ['{id=photos} Les images.', "<p id=\"photos\">Les images.</p>\n"];
        yield 'same-line class after a tab' => ["{.ico-tip}\tLes photos.", "<p class=\"ico-tip\">Les photos.</p>\n"];
        yield 'same-line class before inline code' => ['{.ico-tip} `code` après', "<p class=\"ico-tip\"><code>code</code> après</p>\n"];
        yield 'same-line class stays on the paragraph before a heading' => ["{.ico-tip} Les photos.\n## Suite", "<p class=\"ico-tip\">Les photos.</p>\n<h2>Suite</h2>\n"];
        yield 'same-line class in a blockquote' => ['> {.a} Une citation.', "<blockquote>\n<p class=\"a\">Une citation.</p>\n</blockquote>\n"];
        yield 'two classes after code are both kept' => ['`x`{.a .b}', "<p><code class=\"a b\">x</code></p>\n"];
        yield 'named attributes after code' => ['`x`{class="b c" title="a & b"}', "<p><code class=\"b c\" title=\"a &amp; b\">x</code></p>\n"];
        yield 'braces after code that are not attributes use CommonMark' => ['`x`{y}', null];
        yield 'attribute inside inline code stays literal' => ['`{.ico-tip}` Les photos.', "<p><code>{.ico-tip}</code> Les photos.</p>\n"];
        yield 'escaped same-line attribute uses CommonMark' => ['\\{.ico-tip} Les photos.', null];
        yield 'same-line attribute before a list marker uses CommonMark' => ['{.ico-tip} - Etape', null];
        yield 'same-line and trailing attributes use CommonMark' => ['{.a} Les photos {.b}', null];
        yield 'same-line event handler uses CommonMark' => ['{onclick="x"} Les photos.', null];
        yield 'same-line class starting with a digit uses CommonMark' => ['{.1abc} Les photos.', null];
        yield 'same-line class starting with a dash and a digit uses CommonMark' => ['{.-1} Les photos.', null];
        yield 'same-line class starting with an accent uses CommonMark' => ['{.é} Les photos.', null];
        yield 'same-line class starting with two dashes uses CommonMark' => ['{.--a} Les photos.', null];
        yield 'same-line class starting with a dash' => ['{.-a} Les photos.', "<p class=\"-a\">Les photos.</p>\n"];
        yield 'same-line class starting with an underscore' => ['{._a} Les photos.', "<p class=\"_a\">Les photos.</p>\n"];
        yield 'same-line id starting with a digit' => ['{#1abc} Les photos.', "<p id=\"1abc\">Les photos.</p>\n"];
        yield 'same-line class keeps a brace inside a line' => ['{.a} Suivez {gh:example} ici.', "<p class=\"a\">Suivez {gh:example} ici.</p>\n"];
        yield 'same-line class and trailing id use CommonMark' => ['{.a} Les photos {#b}', null];
        yield 'same-line class and trailing id before spaces use CommonMark' => ['{.a} Les photos {#b}  ', null];
        yield 'same-line class and a trailing named attribute use CommonMark' => ['{.a} Les photos {id=b}', null];
        yield 'same-line class and an attribute line use CommonMark' => ["{.a} Les photos\n{#b}", null];
        yield 'same-line class and a mid-line class use CommonMark' => ['{.a} Les photos {.b} ici', null];
        yield 'same-line class and a class opening the next line use CommonMark' => ["{.a} Les photos\n{.b} ici", null];
        yield 'attribute line before a same-line attribute uses CommonMark' => ["{.x}\n{.a} Les photos.", null];
        yield 'leading hash heading class and id' => ["{#rdv .ico-location}\n## Rendez-vous", "<h2 class=\"ico-location\" id=\"rdv\">Rendez-vous</h2>\n"];
        yield 'leading hash attributed list' => ["{#programme}\n- Etape", "<ul id=\"programme\">\n<li>Etape</li>\n</ul>\n"];
        yield 'leading hash attributed blockquote' => ["{#citation}\n> Une longue citation.", "<blockquote id=\"citation\">\n<p>Une longue citation.</p>\n</blockquote>\n"];
        yield 'nested list' => ["- Une marche\n  - Un voyage", "<ul>\n<li>Une marche\n<ul>\n<li>Un voyage</li>\n</ul>\n</li>\n</ul>\n"];
        yield 'simple table' => ["| A | B |\n|---|---|\n| x | y |", "<table>\n<thead>\n<tr>\n<th>A</th>\n<th>B</th>\n</tr>\n</thead>\n<tbody>\n<tr>\n<td>x</td>\n<td>y</td>\n</tr>\n</tbody>\n</table>\n"];
        yield 'aligned table' => ["| A | B | C |\n| :--- | :--: | ---: |\n| 1 | 2 | 3 |", "<table>\n<thead>\n<tr>\n<th align=\"left\">A</th>\n<th align=\"center\">B</th>\n<th align=\"right\">C</th>\n</tr>\n</thead>\n<tbody>\n<tr>\n<td align=\"left\">1</td>\n<td align=\"center\">2</td>\n<td align=\"right\">3</td>\n</tr>\n</tbody>\n</table>\n"];
        yield 'empty table heading' => ["| | B |\n|---|---|\n| x | y |", "<table>\n<thead>\n<tr>\n<th></th>\n<th>B</th>\n</tr>\n</thead>\n<tbody>\n<tr>\n<td>x</td>\n<td>y</td>\n</tr>\n</tbody>\n</table>\n"];
        yield 'indented code' => ['    code', "<pre><code>code\n</code></pre>\n"];
        yield 'html' => ['<span>texte</span>', "<p><span>texte</span></p>\n"];
        yield 'raw input' => ['<input type="checkbox" disabled="" />', "<input type=\"checkbox\" disabled=\"\" />\n"];
        yield 'entity' => ['A & B', "<p>A &amp; B</p>\n"];
        yield 'triple emphasis around a leading dash' => ["***- Si la chaussure est usée.- Si l'usure est répartie.***", "<p><strong><em>- Si la chaussure est usée.- Si l'usure est répartie.</em></strong></p>\n"];
        yield 'triple emphasis glued after punctuation, with a link' => ['Le suivre ?***Notre réponse, [un tapis](/tapis).***', "<p>Le suivre ?<strong><em>Notre réponse, <a href=\"/tapis\">un tapis</a>.</em></strong></p>\n"];
        yield 'triple emphasis in list items' => ["- ***Pensez à la carte.***\n- ***Rejoignez un [club](/orientation).***", "<ul>\n<li><strong><em>Pensez à la carte.</em></strong></li>\n<li><strong><em>Rejoignez un <a href=\"/orientation\">club</a>.</em></strong></li>\n</ul>\n"];
        yield 'bold arrows before an empty link' => ['**>> Dossier : [Préparation](/dossier){class="0"}** [](/dossier)', "<p><strong>&gt;&gt; Dossier : <a class=\"0\" href=\"/dossier\">Préparation</a></strong> <a href=\"/dossier\"></a></p>\n"];
        yield 'different nested bullet markers use CommonMark' => ["1. Parent\n   - First\n   * Second", null];
    }

    #[DataProvider('cases')]
    public function testOnlyMatchingSubsetUsesTempest(string $source, ?string $expected): void
    {
        $actual = new TempestMarkdownRenderer()->render($source);
        if (null === $expected) {
            self::assertNull($actual);

            return;
        }

        self::assertNotNull($actual);
        self::assertSame(HtmlEquivalence::structure($expected), HtmlEquivalence::structure($actual));
    }

    /**
     * Attributes CommonMark applies, or drops, where Tempest would print them.
     *
     * @return iterable<string, array{string}>
     */
    public static function attributesLeftToCommonMark(): iterable
    {
        yield 'named class before a paragraph' => ["{class=\"b\"}\nLes photos."];
        yield 'class before a wrapped paragraph' => ["{.b}\nLes photos\nde l'été."];
        yield 'class before a list' => ["{.b}\n- Une marche\n- Un voyage"];
        yield 'named class before a table' => ["{class=\"b\"}\n| A | B |\n|---|---|\n| 1 | 2 |"];
        yield 'class before a fence' => ["{.b}\n```php\ncode\n```"];
        yield 'class before a star rule' => ["{.b}\n***"];
        yield 'class before an underscore rule' => ["{.b}\n___"];
        yield 'named class ending a paragraph' => ['Les photos {class="b"}'];
        yield 'id ending a paragraph' => ['Les photos {#b}'];
        yield 'class glued to a word' => ['Les photos{.b}'];
        yield 'class after a stray brace' => ['Les photos {{.b}'];
        yield 'class inside a line' => ['Les {.b} photos.'];
        yield 'accented class ending a heading' => ['## Les photos {.ico-été}'];
        yield 'class ending a setext heading' => ["Les photos {.b}\n---"];
        yield 'class under a paragraph' => ["Les photos\n{.b}"];
        yield 'class under a list' => ["- Une marche\n{.b}"];
        yield 'named class opening a list item' => ['- {class="b"} Une marche'];
        yield 'class ending a list item' => ["- Une marche {.b}\n- Un voyage"];
        yield 'class on its own' => ['{.b}'];
        yield 'class after emphasis' => ['**Les photos**{.b}'];
        yield 'class inside a raw span' => ['<span>Les {.b}</span> photos'];
        yield 'class under a fence' => ["```php\ncode\n```\n{.b}"];
        yield 'class under a fence, before a blank line' => ["```php\ncode\n```\n{.b}\n\nLes photos."];
    }

    #[DataProvider('attributesLeftToCommonMark')]
    public function testAttributesTempestCannotApplyAreLeftToCommonMark(string $source): void
    {
        self::assertNull(new TempestMarkdownRenderer()->render($source));
    }

    public function testBracesThatAreNotAttributesStayText(): void
    {
        $renderer = new TempestMarkdownRenderer();

        self::assertSame("<p>Une {accolade} et {}</p>\n", $renderer->render('Une {accolade} et {}'));
        self::assertSame("<h2>Une {accolade}</h2>\n", $renderer->render("Une {accolade}\n---"));
    }

    /**
     * The code span examples of the CommonMark spec (0.31.2, 328–349), then code spans meeting
     * block and inline structure. Tempest either renders a source as CommonMark does or declines it.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function codeSpans(): iterable
    {
        yield 'spec 328' => ['`foo`', true];
        yield 'spec 329: a shorter run is code text' => ['`` foo ` bar ``', true];
        yield 'spec 330' => ['` `` `', true];
        yield 'spec 331' => ['`  ``  `', true];
        yield 'spec 332' => ['` a`', true];
        yield 'spec 333: non-breaking spaces are not stripped' => ["`\u{A0}b\u{A0}`", true];
        yield 'spec 334' => ["` `\n`  `", true];
        yield 'padding stripped when the span is the whole source' => ['` foo `', true];
        yield 'spec 335: a span over several lines' => ["``\nfoo\nbar  \nbaz\n``", false];
        yield 'spec 336' => ["``\nfoo \n``", false];
        yield 'spec 337' => ["`foo   bar \nbaz`", false];
        yield 'spec 338: no backslash escape in code' => ['`foo\`bar`', false];
        yield 'spec 339' => ['``foo`bar``', true];
        yield 'spec 340' => ['` foo `` bar `', true];
        yield 'spec 341' => ['*foo`*`', true];
        yield 'spec 342' => ['[not a `link](/foo`)', true];
        yield 'spec 343: an unclosed run stays literal' => ['`<a href="`">`', false];
        yield 'spec 344: an HTML tag wins' => ['<a href="`">`', false];
        yield 'spec 345' => ['`<https://foo.bar.`baz>`', false];
        yield 'spec 346: an autolink wins' => ['<https://foo.bar.`baz>`', false];
        yield 'spec 347: runs of different lengths' => ['```foo``', false];
        yield 'spec 348: a lone backtick' => ['`foo', false];
        yield 'spec 349' => ['`foo``bar``', false];
        yield 'fenced code after a paragraph line keeps its backticks' => ["intro\n```\n`y`\n```", true];
        yield 'fenced code after a blank line keeps its backticks' => ["text `x`\n\n```php\n\$a = `ls`;\n```\n\nafter `z`", true];
        yield 'fenced code in a numbered item keeps its backticks' => ["1. Step `one`\n   ```bash\n   echo `date`\n   ```\n2. Two `x`", true];
        yield 'indented code' => ["para\n\n    `x`", false];
        yield 'unclosed run across list items' => ["- `a\n- b`", false];
        yield 'unclosed run across paragraphs' => ["`a\n\nb`", false];
        yield 'backticks in a link destination' => ['[link](/foo`bar`)', false];
        yield 'pipe in code inside a table cell' => ["| a | b |\n|---|---|\n| `x` | `y|z` |", false];
        yield 'pipe in code outside a table' => ['Run `a | b` now.', true];
        yield 'tilde fence keeps its backticks' => ["intro\n~~~\n`` a`b ``\n~~~\nafter `z`", true];
        yield 'backtick line does not close a tilde fence' => ["intro\n~~~\n```\n`` a`b ``\n~~~\nafter `z`", true];
        yield 'shorter fence line does not close the fence' => ["intro\n````\n```\n`` a`b ``\n````\nafter `z`", true];
        yield 'indented line inside a fence keeps its backticks' => ["intro\n```\n    \$a = `ls`;\n```\nafter `z`", true];
        yield 'backtick in the info string makes no fence' => ['``` a`b ```', true];
        yield 'backticks in an HTML attribute' => ['<span title="`a`">x</span>', false];
        yield 'span after a closed HTML tag' => ['a <b>x</b> `c`', true];
        yield 'angle bracket inside a span opens no tag' => ['Use `<div` then `x`', true];
        yield 'span inside a link label' => ['[`render()`](/api)', true];
        yield 'span after a link' => ['[a](/b) and `c`', true];
        yield 'attributes after a mid-sentence span' => ['Use `x`{.y} here', false];
        yield 'tab is not a stripped space' => ["x ` \t ` y", true];
    }

    #[DataProvider('codeSpans')]
    public function testCodeSpansRenderAsCommonMarkOrDecline(string $source, bool $rendersWithTempest): void
    {
        $actual = new TempestMarkdownRenderer()->render($source);
        if (! $rendersWithTempest) {
            self::assertNull($actual, 'Tempest renders this now: check it against CommonMark and flip the case.');

            return;
        }

        self::assertNotNull($actual);

        $environment = new Environment();
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new TableExtension());

        $expected = new MarkdownConverter($environment)->convert($source)->getContent();

        self::assertSame(HtmlEquivalence::structure($expected), HtmlEquivalence::structure($actual));
    }

    public function testLinkInsideAmbiguousEmphasisKeepsItsHref(): void
    {
        $html = new TempestMarkdownRenderer()->render('_Laura__, la_ [_Colombie_](/blog/colombie)');

        self::assertNotNull($html);
        self::assertStringContainsString('<a href="/blog/colombie"><em>Colombie</em></a>', $html);
    }
}
