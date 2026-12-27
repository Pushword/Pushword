<?php

declare(strict_types=1);

namespace Pushword\Admin\Tests\Menu;

use PHPUnit\Framework\Attributes\Group;
use Pushword\Admin\Tests\AbstractAdminTestClass;

use function Safe\file_get_contents;
use function Safe\preg_match;

use Symfony\Component\HttpFoundation\Request;

/** The script of the host filter finds the menu by EasyAdmin's classes: once renamed, the filter vanished in silence. */
#[Group('integration')]
final class SubmenuFilterMarkupTest extends AbstractAdminTestClass
{
    public function testTheMenuCarriesTheClassesTheFilterLooksFor(): void
    {
        $crawler = $this->loginUser()->request(Request::METHOD_GET, '/admin/page', [
            'filters' => ['host' => ['comparison' => '=', 'value' => 'admin-block-editor.test']],
        ]);
        self::assertResponseIsSuccessful();

        $script = file_get_contents(__DIR__.'/../../src/Resources/assets/admin.submenuFilter.js');
        $selectors = array_filter(explode("'", $script), static fn (string $part): bool => 1 === preg_match('/\.(?:ea-|is-|pw-|d-)/', $part));
        self::assertCount(5, $selectors);

        $submenu = $crawler->filter('#main-menu .ea-sidebar-submenu-items')->first();
        self::assertGreaterThan(5, $submenu->children('.ea-sidebar-item')->count(), 'The demo needs enough entries to be filtered.');
        foreach ($selectors as $selector) {
            $found = $crawler->filter(str_replace(':scope', '.ea-sidebar-submenu-items', $selector));
            self::assertGreaterThan(0, $found->count(), $selector);
        }
    }
}
