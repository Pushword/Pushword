<?php

declare(strict_types=1);

namespace Pushword\Api\Tests\Service;

use PHPUnit\Framework\TestCase;
use Pushword\Api\Service\AdminView;
use Symfony\Component\HttpFoundation\Request;

final class AdminViewTest extends TestCase
{
    public function testFormCanBeSubmittedWithNestedValuesAndButtonOverrides(): void
    {
        $request = Request::create('https://cms.test/admin/edit?locale=fr');
        $view = new AdminView()->describe($request, <<<'HTML'
            <main>
              <form id="form-id" name="Page" method="post">
                <input type="hidden" name="Page[_token]" value="token">
                <select required name="Page[tags][]" multiple>
                  <option value="1" selected>First</option><option>Second</option>
                </select>
                <input disabled name="unused" value="x">
                <textarea name="Page[body]">Été &amp; neige</textarea>
                <input type="checkbox" name="Page[draft]">
                <button formaction="https://cms.test/admin/save" formmethod="post" name="save" value="close">Save</button>
              </form>
              <div class="invalid-feedback">Validation failed</div>
              <div data-events='[{"id":42}]'></div>
              <script>private script</script><style>css</style><template>hidden</template>
              <table><tr data-id="42"><td>Test</td><td><a href="/admin/page">Pages</a></td></tr></table>
            </main>
            HTML);
        $forms = $view['forms'];
        self::assertIsArray($forms);
        self::assertCount(1, $forms);
        $form = $forms[0];
        self::assertIsArray($form);
        self::assertSame('/api/admin/edit?locale=fr', $form['action']);
        self::assertSame('POST', $form['method']);
        self::assertSame('Page', $form['name']);
        self::assertSame('form-id', $form['id']);
        self::assertSame(['Page' => ['_token' => 'token', 'tags' => ['1'], 'body' => 'Été & neige']], $form['values']);
        self::assertIsArray($form['fields']);
        self::assertIsArray($form['fields'][0]);
        self::assertSame('hidden', $form['fields'][0]['type']);
        self::assertSame([
            'name' => 'Page[tags][]', 'type' => 'select', 'required' => true, 'disabled' => false, 'value' => null,
            'choices' => [['value' => '1', 'label' => 'First'], ['value' => 'Second', 'label' => 'Second']],
        ], $form['fields'][1]);
        self::assertSame([['label' => 'Save', 'form' => 'form-id', 'name' => 'save', 'value' => 'close', 'action' => '/api/admin/save', 'method' => 'post']], $view['buttons']);
        self::assertSame([['label' => 'Pages', 'url' => '/api/admin/page']], $view['links']);
        self::assertSame([['id' => '42', 'cells' => ['Test', 'Pages'], 'links' => ['/api/admin/page']]], $view['rows']);
        self::assertSame([['id' => 42]], $view['events']);
        self::assertSame(['Validation failed'], $view['errors']);
        self::assertIsString($view['text']);
        self::assertStringContainsString('Été & neige', $view['text']);
        self::assertStringNotContainsString('private script', $view['text']);
        self::assertStringNotContainsString('css', $view['text']);
        self::assertStringNotContainsString('hidden', $view['text']);
    }

    public function testLinksRespectTheBasePathAndSecretsOnlyAppearOnTokenManagement(): void
    {
        $request = Request::create('https://cms.test/sub/index.php/admin', server: ['SCRIPT_NAME' => '/sub/index.php', 'SCRIPT_FILENAME' => '/sub/index.php']);
        self::assertSame('/sub/index.php/api/admin', AdminView::url($request, '/sub/index.php/admin'));
        self::assertSame('/sub/index.php/api/admin?q=title', AdminView::url($request, '/sub/index.php/admin?q=title'));
        foreach (['/admin', '/sub/index.php/administrator', '/sub/index.php/site/admin/edit', 'https://cms.test.example/admin', 'https://other.test/sub/index.php/admin', '//other.test/admin'] as $url) {
            self::assertSame($url, AdminView::url($request, $url));
        }

        $html = '<input id="api-access-secret" value="issued"><span>Result</span>';
        $view = new AdminView();
        self::assertArrayNotHasKey('secret', $view->describe($request, $html));
        $request->attributes->set('_route', 'admin_api_access');
        self::assertSame('issued', $view->describe($request, $html)['secret']);
        self::assertArrayNotHasKey('secret', $view->describe($request, 'Result'));
        self::assertSame('Result', $view->describe($request, $html)['text']);
    }

    public function testButtonsCanBelongToAnotherFormOrHaveNoOwner(): void
    {
        $view = new AdminView()->describe(new Request(), <<<'HTML'
            <form id="first"><button type="submit" form="other">Go</button></form>
            <form id="other"><div id="nested"><span><button>Nested</button></span></div></form>
            <form><button type="submit">Anonymous</button></form>
            <form id=""><input type="submit"></form>
            <button type="submit">Detached</button>
            HTML);
        self::assertIsArray($view['buttons']);
        self::assertSame(['other', 'other', null, '', null], array_column($view['buttons'], 'form'));
    }
}
