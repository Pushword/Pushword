<?php

declare(strict_types=1);

namespace Pushword\AdminBlockEditor\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pushword\AdminBlockEditor\Editor\EditorJsMessages;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;

final class EditorJsMessagesTest extends TestCase
{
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
    private function messages(): array
    {
        $translator = new Translator('fr');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', [
            'editorAlignLeft' => 'Aligner à gauche',
            'editorCaption' => 'Légende',
            'editorConvertTo' => 'Convertir en',
            'editorConvertToGallery' => 'Convertir en galerie',
            'editorConvertToImage' => 'Convertir en image',
            'editorLinkEdit' => 'Modifier',
            'editorLinkRemove' => 'Retirer le lien',
            'editorMermaidError' => 'Impossible d’afficher le diagramme Mermaid.',
            'editorObfuscate' => 'Obfusquer',
            'editorMoveImageLeft' => 'Déplacer l’image à gauche',
            'editorMoveImageRight' => 'Déplacer l’image à droite',
            'editorWithHeadings' => 'Avec en-têtes',
        ], 'fr');

        return new EditorJsMessages($translator)->getMessages();
    }

    public function testLabelsAreKeyedOnTheStringToolsPass(): void
    {
        $messages = $this->messages();

        self::assertSame('Aligner à gauche', $messages['blockTunes']['textAlign']['Align left']);
        self::assertSame('Avec en-têtes', $messages['tools']['table']['With headings']);
        self::assertSame('Convertir en', $messages['ui']['popover']['Convert to']);
        self::assertSame('Convertir en galerie', $messages['tools']['image']['Convert to gallery']);
        self::assertSame('Convertir en image', $messages['tools']['gallery']['Convert to image']);
        self::assertSame('Déplacer l’image à gauche', $messages['tools']['gallery']['Move image left']);
        self::assertSame('Déplacer l’image à droite', $messages['tools']['gallery']['Move image right']);
        self::assertSame('Impossible d’afficher le diagramme Mermaid.', $messages['tools']['codeBlock']['Unable to render the Mermaid diagram.']);
    }

    public function testALabelSharedBySeveralToolsIsRepeatedUnderEachOfThem(): void
    {
        $messages = $this->messages();

        // api.i18n.t() resolves in the calling tool's namespace, so the media
        // tools cannot share one entry.
        foreach (['attaches', 'embed', 'gallery', 'image'] as $tool) {
            self::assertSame('Légende', $messages['tools'][$tool]['Caption'], $tool.' misses Caption');
        }
    }

    public function testThePickerMessagesAreDeclaredUnderEachToolThatShowsThem(): void
    {
        $messages = $this->messages();

        // The card list and the quiz reach the media picker without the media
        // tools' base class, so each namespace carries its own copy.
        foreach (['card_list', 'quiz'] as $tool) {
            self::assertArrayHasKey('Media picker not available', $messages['tools'][$tool], $tool);
        }

        self::assertArrayHasKey('Upload failed', $messages['tools']['quiz']);
    }

    public function testConvertToIsDeclaredInBothNamespacesEditorJsReadsItFrom(): void
    {
        $messages = $this->messages();

        self::assertSame('Convertir en', $messages['ui']['popover']['Convert to']);
        self::assertSame('Convertir en', $messages['ui']['inlineToolbar']['converter']['Convert to']);
    }

    public function testAnUntranslatedKeyFallsBackToItsKeyRatherThanEmptyingTheLabel(): void
    {
        $messages = $this->messages();

        // Symfony returns the key itself when a catalogue misses it; what
        // matters is that no label comes out empty.
        foreach ($messages['tools'] as $tool => $labels) {
            foreach ($labels as $label => $translation) {
                self::assertNotSame('', $translation, $tool.' / '.$label.' is empty');
            }
        }
    }

    public function testTheHyperlinkLabelsAreTranslatableRatherThanHardcodedFrench(): void
    {
        $messages = $this->messages();

        self::assertSame('Obfusquer', $messages['tools']['link']['Obfuscate']);
        self::assertSame('Modifier', $messages['tools']['link']['Edit link']);
        self::assertSame('Retirer le lien', $messages['tools']['link']['Remove link']);
        self::assertArrayHasKey('New tab', $messages['tools']['link']);
        // The link panel's own design labels, the ones the widget declares.
        self::assertArrayHasKey('Button', $messages['tools']['link']);
        self::assertArrayHasKey('Button outline', $messages['tools']['link']);
        self::assertArrayHasKey('Discreet', $messages['tools']['link']);
    }

    public function testTheLinkTuneGetsTheLabelsItSharesWithTheLinkTool(): void
    {
        $messages = $this->messages();

        // api.i18n.t() resolves under blockTunes.linkTune for a tune, so the two
        // switches the tune renders cannot read the link tool's entries.
        self::assertSame('Obfusquer', $messages['blockTunes']['linkTune']['Obfuscate']);
        self::assertArrayHasKey('New tab', $messages['blockTunes']['linkTune']);
        self::assertArrayHasKey('Link', $messages['blockTunes']['linkTune']);
        self::assertArrayHasKey('Mask the link in the page source.', $messages['blockTunes']['linkTune']);
    }

    public function testPopupCommandsHaveTranslatedLabels(): void
    {
        $translator = new Translator('fr');
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', __DIR__.'/../src/translations/messages.fr.yaml', 'fr');

        $messages = new EditorJsMessages($translator)->getMessages();

        self::assertSame('Confirmer la suppression', $messages['blockTunes']['delete']['Click to delete']);
        self::assertSame('Confirmer la suppression', $messages['tools']['table']['Confirm deletion']);
        self::assertSame('Options de colonne', $messages['tools']['table']['Column options']);
        self::assertSame('Options de ligne', $messages['tools']['table']['Row options']);
        self::assertSame('Transformer cet élément en paragraphe', $messages['tools']['list']['Turn this item into a paragraph']);
        self::assertSame('Barré', $messages['toolNames']['Strikethrough']);
        self::assertSame('Modifier', $messages['tools']['codeBlock']['Edit diagram']);
        self::assertSame('Terminer', $messages['tools']['codeBlock']['Done']);
        self::assertSame('Source Mermaid', $messages['tools']['codeBlock']['Mermaid source']);
        self::assertSame('Dernier aperçu valide', $messages['tools']['codeBlock']['Last valid preview']);
        self::assertSame('Aperçu en direct', $messages['tools']['codeBlock']['Live preview']);
        self::assertSame('Aperçu du diagramme', $messages['tools']['codeBlock']['Diagram preview']);
        self::assertSame('Aperçu indisponible', $messages['tools']['codeBlock']['Preview unavailable']);
        self::assertSame('Passer en plein écran', $messages['tools']['codeBlock']['Enter fullscreen']);
        self::assertSame('Quitter le plein écran', $messages['tools']['codeBlock']['Exit fullscreen']);
        self::assertSame('Éditeur Mermaid', $messages['tools']['codeBlock']['Mermaid editor']);
        self::assertSame('Ajouter un paragraphe', $messages['ui']['toolbar']['toolbox']['Add paragraph']);
        foreach (['raw', 'codeBlock'] as $tool) {
            self::assertSame('Ajouter un paragraphe avant', $messages['tools'][$tool]['Add paragraph before']);
            self::assertSame('Ajouter un paragraphe après', $messages['tools'][$tool]['Add paragraph after']);
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function shippedLocales(): iterable
    {
        yield 'en' => ['en', 'No page has this slug', 'Heading level'];
        yield 'fr' => ['fr', 'Aucune page ne porte ce slug', 'Niveau de titre'];
    }

    #[DataProvider('shippedLocales')]
    public function testTheShippedCataloguesTranslateEveryLabel(string $locale, string $unknownSlug, string $headingLevel): void
    {
        $translator = new Translator($locale);
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', __DIR__.'/../src/translations/messages.'.$locale.'.yaml', $locale);

        $messages = new EditorJsMessages($translator)->getMessages();

        // The namespace is the tool name the widget registers CardList under.
        self::assertSame($unknownSlug, $messages['tools']['card_list']['No page has this slug']);
        // Keyed on the exact string Header.ts passes to api.i18n.t().
        self::assertSame($headingLevel, $messages['tools']['header']['Heading level']);

        // A key missing from the catalogue comes back as itself, e.g. "editorCardListUnknownSlug".
        array_walk_recursive($messages, static function (string $translation, string $label) use ($locale): void {
            self::assertDoesNotMatchRegularExpression('/^editor[A-Z]/', $translation, $locale.' misses the key for "'.$label.'"');
        });
    }

    public function testTheIncompleteStateBlockMessagesAreKeyedOnTheStringsTheToolsShow(): void
    {
        $translator = new Translator('fr');
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', __DIR__.'/../src/translations/messages.fr.yaml', 'fr');

        $messages = new EditorJsMessages($translator)->getMessages();

        // StateBlock passes each tool's incompleteMessage to api.i18n.t() verbatim.
        self::assertSame(
            "Ajoutez d'abord l'URL de la vidéo, sa miniature et son texte alternatif.",
            $messages['tools']['embed']['Add the video URL, its thumbnail and its alternative text first.'],
        );
        self::assertSame("Indiquez d'abord quelles pages lister.", $messages['tools']['pages_list']['Say which pages to list first.']);
    }

    /** @return iterable<string, array{string, string, string}> the namespace a tool reads its labels from, and its source */
    public static function toolSources(): iterable
    {
        yield 'attaches' => ['tools', 'attaches', 'Attaches/Attaches.ts'];
        yield 'card_list' => ['tools', 'card_list', 'CardList/CardList.ts'];
        yield 'clickableTune' => ['blockTunes', 'clickableTune', 'Gallery/ClickableTune.ts'];
        yield 'codeBlock' => ['tools', 'codeBlock', 'CodeBlock/CodeBlock.ts'];
        yield 'gallery' => ['tools', 'gallery', 'Gallery/Gallery.ts'];
        yield 'gallery media' => ['tools', 'gallery', 'Abstract/AbstractMediaTool.ts'];
        yield 'groupEnd' => ['tools', 'groupEnd', 'Group/GroupEnd.ts'];
        yield 'groupStart' => ['tools', 'groupStart', 'Group/GroupStart.ts'];
        yield 'header' => ['tools', 'header', 'Header/Header.ts'];
        yield 'image' => ['tools', 'image', 'Image/Image.ts'];
        yield 'image media' => ['tools', 'image', 'Abstract/AbstractMediaTool.ts'];
        yield 'link' => ['tools', 'link', 'Hyperlink/Hyperlink.ts'];
        yield 'linkTune' => ['blockTunes', 'linkTune', 'HyperlinkTune/HyperlinkTune.ts'];
        yield 'list' => ['tools', 'list', 'List/List.ts'];
        yield 'notice' => ['tools', 'notice', 'Notice/Notice.ts'];
        yield 'pages_list' => ['tools', 'pages_list', 'PagesList/PagesList.ts'];
        yield 'quiz' => ['tools', 'quiz', 'Quiz/Quiz.ts'];
        yield 'raw' => ['tools', 'raw', 'Raw/Raw.ts'];
        yield 'snippet' => ['tools', 'snippet', 'Snippet/Snippet.ts'];
        yield 'table' => ['tools', 'table', 'Table/plugin.ts'];
        yield 'table rows' => ['tools', 'table', 'Table/table.ts'];
        yield 'textAlign' => ['blockTunes', 'textAlign', 'AlignementTune/AlignementTune.ts'];
    }

    /** A label the dictionary misses is shown in English whatever the language of the editor. */
    #[DataProvider('toolSources')]
    public function testEveryLabelAToolShowsIsInTheDictionary(string $kind, string $namespace, string $source): void
    {
        $code = (string) file_get_contents(__DIR__.'/../src/assets/tools/'.$source);
        preg_match_all("/\\bt\\(\\s*(?:[^'()\\n]{0,60}\\? )?'([^'\\n]+)'(?: : '([^'\\n]+)')?/", $code, $matches);
        $labels = array_filter([...$matches[1], ...$matches[2]], static fn (string $label): bool => '' !== $label);
        self::assertNotSame([], $labels, 'No label found in '.$source);

        $dictionary = $this->messages()[$kind][$namespace] ?? null;
        self::assertIsArray($dictionary);
        self::assertSame([], array_values(array_diff($labels, array_keys($dictionary))));
    }

    public function testEveryBlockOfTheToolboxIsNamed(): void
    {
        $toolNames = $this->messages()['toolNames'];

        foreach (['Attaches/Attaches', 'CardList/CardList', 'CodeBlock/CodeBlock', 'Embed/Embed', 'Gallery/Gallery', 'Group/GroupStart', 'Header/Header', 'Image/Image', 'Notice/Notice', 'PagesList/PagesList', 'Quiz/Quiz', 'Raw/Raw', 'Snippet/Snippet', 'Table/plugin'] as $source) {
            $code = (string) file_get_contents(__DIR__.'/../src/assets/tools/'.$source.'.ts');
            self::assertSame(1, preg_match("/\\btitle: '([^']+)'/", $code, $title), $source);
            self::assertArrayHasKey($title[1], $toolNames, $source);
        }

        // @editorjs/list names its three entries itself.
        foreach (['Checklist', 'Ordered List', 'Unordered List'] as $title) {
            self::assertArrayHasKey($title, $toolNames);
        }
    }
}
