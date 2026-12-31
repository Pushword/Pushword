<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Inbox;

use Dom\Element;
use Dom\HTMLDocument;
use League\HTMLToMarkdown\HtmlConverter;

/**
 * A mail's body as the Markdown a campaign is written in.
 *
 * What the mail client added around the message is left out: the signature, the
 * conversation it answers, the tracking pixel of a plug-in. The author reads the
 * result in the preview, so a guess gone wrong is seen before it is sent.
 */
final readonly class BodyConverter
{
    /** What no reader is meant to see, 1px trackers included. */
    private const string NOISE = 'script, style, title, .gmail_signature, .gmail_signature_prefix, .gmail_attr, .moz-signature, .moz-cite-prefix, img[width="0"], img[width="1"], img[height="0"], img[height="1"]';

    private const string QUOTES = '.gmail_quote, blockquote[type="cite"]';

    /** "Sent from my iPhone", as phones write it in the languages of the bundle. */
    private const string PHONE_SIGNATURE = '/(?:^|\n)\h*(?:Envoyé|Sent|Gesendet|Von meinem|Inviato|Verstuurd|Verzonden)\b[^\n]{0,60}\b(?:iPhone|iPad|Android|Outlook|Samsung|Galaxy|Yahoo|mobile|Mobiltelefon|smartphone)\b[^\n]{0,20}\s*$/iu';

    /**
     * @param callable(IncomingImage): ?string $publish the image's URL, or null when it cannot be shown
     */
    public function convert(IncomingMail $mail, callable $publish): string
    {
        $document = HTMLDocument::createFromString(
            '' !== trim($mail->html) ? $mail->html : $this->plainTextAsHtml($mail->text),
            \LIBXML_NOERROR,
            'UTF-8',
        );
        $body = $document->body;
        if (! $body instanceof Element) {
            return '';
        }

        $inserted = $this->contentIds($body);
        $body = $this->withoutNoise($body);
        $this->publishInserted($body, $mail->images, $publish);

        $markdown = $this->toMarkdown($document->saveHtml($body));

        // Attached rather than inserted: nothing says where they go, so after the text.
        // One the text did name was in the signature or the quote, and goes with it.
        foreach ($mail->images as $image) {
            if (\in_array($image->contentId, $inserted, true)) {
                continue;
            }

            $url = $publish($image);
            if (null !== $url) {
                $markdown .= "\n\n![](".$url.')';
            }
        }

        return trim($markdown);
    }

    private function withoutNoise(Element $body): Element
    {
        $this->remove($body, self::NOISE);

        $own = $body->cloneNode(true);
        \assert($own instanceof Element);
        $this->remove($own, self::QUOTES);

        // A forwarded mail is nothing but a quote, and then it is the message.
        return 1 === preg_match('/\S/u', $own->textContent ?? '') || $own->querySelector('img') instanceof Element ? $own : $body;
    }

    private function remove(Element $element, string $selector): void
    {
        foreach (iterator_to_array($element->querySelectorAll($selector)) as $node) {
            $node->remove();
        }
    }

    /** @return list<string> */
    private function contentIds(Element $body): array
    {
        $ids = [];
        foreach ($body->querySelectorAll('img') as $image) {
            $id = $this->contentId($image);
            if (null !== $id) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    private function contentId(Element $image): ?string
    {
        $source = trim($image->getAttribute('src') ?? '');

        return 0 === stripos($source, 'cid:') ? rawurldecode(substr($source, 4)) : null;
    }

    /**
     * @param list<IncomingImage>              $images
     * @param callable(IncomingImage): ?string $publish
     */
    private function publishInserted(Element $body, array $images, callable $publish): void
    {
        foreach (iterator_to_array($body->querySelectorAll('img')) as $element) {
            $id = $this->contentId($element);

            if (null === $id) {
                if (1 !== preg_match('#^https?://#i', $element->getAttribute('src') ?? '')) {
                    $element->remove();
                }

                continue;
            }

            $image = array_find($images, static fn (IncomingImage $image): bool => $image->contentId === $id);
            $url = $image instanceof IncomingImage ? $publish($image) : null;
            if (null === $url) {
                $element->remove();

                continue;
            }

            $element->setAttribute('src', $url);
            // The client wrote the file name there, which is nothing to read out to anybody.
            $element->setAttribute('alt', '');
        }
    }

    private function toMarkdown(string $html): string
    {
        $markdown = new HtmlConverter(['strip_tags' => true, 'header_style' => 'atx'])->convert($html);

        // The converter escapes the bar, and `%firstName|there%` would no longer be recognised.
        $markdown = str_replace('%firstName\|', '%firstName|', $markdown);
        $markdown = preg_replace('/^\h+$/mu', '', $markdown) ?? $markdown;
        $markdown = preg_replace('/\n{3,}/', "\n\n", $markdown) ?? $markdown;

        return trim(preg_replace(self::PHONE_SIGNATURE, '', trim($markdown)) ?? $markdown);
    }

    /** Through the same path as the HTML part, so that what is typed is never read as Markdown. */
    private function plainTextAsHtml(string $text): string
    {
        $text = str_replace("\r\n", "\n", $text);
        // RFC 3676: everything after "-- " is the signature, and a line ending with a space continues.
        $text = preg_split('/^-- $/m', $text, 2)[0] ?? $text;
        $text = preg_replace('/(?<=\S) \n(?=\S)/', ' ', $text) ?? $text;
        $paragraphs = preg_split('/\n\s*\n/', trim($text));

        return '<body>'.implode('', array_map(
            static fn (string $paragraph): string => '<p>'.nl2br(htmlspecialchars($paragraph)).'</p>',
            false !== $paragraphs ? $paragraphs : [$text],
        )).'</body>';
    }
}
