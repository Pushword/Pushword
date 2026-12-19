<?php

declare(strict_types=1);

namespace Pushword\Api\Service;

use DOMElement;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

/** Only expose what the controller rendered for this account, including custom fields and actions. */
final class AdminView
{
    public static function url(Request $request, string $url): string
    {
        $origin = $request->getSchemeAndHttpHost();
        if (str_starts_with($url, $origin.'/')) {
            $url = substr($url, \strlen($origin));
        }

        $base = $request->getBaseUrl();
        $path = substr($url, \strlen($base));
        if (str_starts_with($url, $base) && 1 === preg_match('~^/admin(?:/|[?#]|$)~', $path)) {
            return $base.'/api'.$path;
        }

        return $url;
    }

    /** @return array<string, mixed> */
    public function describe(Request $request, string $html): array
    {
        $page = new Crawler(null, $request->getUri());
        $page->addHtmlContent($html, 'UTF-8');
        $events = $page->filter('[data-events]')->first()->attr('data-events', '[]');
        $result = [
            'forms' => $page->filter('form')->each(fn (Crawler $form): array => $this->form($request, $form)),
            'buttons' => $page->filter('button[type="submit"], input[type="submit"], button[formaction], form button:not([type])')->each(static fn (Crawler $button): array => [
                'label' => $button->text(''),
                'form' => $button->attr('form') ?? self::parentFormId($button),
                'name' => $button->attr('name'),
                'value' => $button->attr('value'),
                'action' => self::url($request, $button->attr('formaction') ?? ''),
                'method' => $button->attr('formmethod'),
            ]),
            'links' => $page->filter('a[href]')->each(static fn (Crawler $link): array => [
                'label' => $link->text(''),
                'url' => self::url($request, (string) $link->attr('href')),
            ]),
            'rows' => $page->filter('tr, article[data-id]')->each(static fn (Crawler $row): array => [
                'id' => $row->attr('data-id'),
                'cells' => $row->filter('th, td')->each(static fn (Crawler $cell): string => $cell->text('')),
                'links' => $row->filter('a[href]')->each(static fn (Crawler $link): string => self::url($request, (string) $link->attr('href'))),
            ]),
            'events' => json_decode((string) $events, true),
            'errors' => $page->filter('.invalid-feedback, .form-error-message, form .alert-danger')->each(static fn (Crawler $error): string => $error->text('')),
        ];

        if ('admin_api_access' === $request->attributes->get('_route') && $page->filter('#api-access-secret')->count() > 0) {
            $result['secret'] = $page->filter('#api-access-secret')->attr('value');
        }

        foreach ($page->filter('script, style, template') as $node) {
            $node->parentNode?->removeChild($node);
        }

        $main = $page->filter('main, #main, .content-body');
        $result['text'] = ($main->count() > 0 ? $main : $page)->text('');

        return $result;
    }

    // Crawler::closest() searches the whole document for every submit button.
    private static function parentFormId(Crawler $button): ?string
    {
        $parent = $button->getNode(0)?->parentNode;
        while ($parent instanceof DOMElement) {
            if ('form' === $parent->tagName) {
                return $parent->hasAttribute('id') ? $parent->getAttribute('id') : null;
            }

            $parent = $parent->parentNode;
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function form(Request $request, Crawler $node): array
    {
        $form = $node->form();

        return [
            'id' => $node->attr('id'),
            'name' => $form->getName(),
            'method' => $form->getMethod(),
            'action' => self::url($request, $node->attr('action') ?: $request->getRequestUri()),
            'values' => $form->getPhpValues(),
            'fields' => $node->filter('input[name], textarea[name], select[name]')->each(static fn (Crawler $field): array => [
                'name' => $field->attr('name'),
                'type' => $field->attr('type') ?? $field->nodeName(),
                'required' => null !== $field->attr('required'),
                'disabled' => null !== $field->attr('disabled'),
                'value' => $field->attr('value'),
                'choices' => $field->filter('option')->each(static fn (Crawler $choice): array => [
                    'value' => $choice->attr('value') ?? $choice->text(''),
                    'label' => $choice->text(''),
                ]),
            ]),
        ];
    }
}
