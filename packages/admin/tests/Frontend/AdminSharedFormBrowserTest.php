<?php

declare(strict_types=1);

namespace Pushword\Admin\Tests\Frontend;

use Facebook\WebDriver\WebDriverBy;
use Facebook\WebDriver\WebDriverDimension;
use Facebook\WebDriver\WebDriverKeys;
use PHPUnit\Framework\Attributes\Group;

#[Group('panther')]
final class AdminSharedFormBrowserTest extends AbstractPantherAdminTest
{
    public function testExpandedChoicesRemainReadableAndKeyboardSelectable(): void
    {
        $client = $this->createPantherClientWithLogin();
        $window = $client->getWebDriver()->manage()->window();
        $originalSize = $window->getSize();

        try {
            $window->setSize(new WebDriverDimension(390, 844));
            $client->request('GET', '/admin/user/new');
            $this->waitForElement($client, '#User_roles', 'User roles should load');
            self::assertTrue($this->pollUntilTrue($client, <<<'JS'
                const rows = [...document.querySelectorAll('#User_roles .form-check')];
                return rows.length > 0 && rows.every(row => {
                    const rect = row.getBoundingClientRect();
                    return rect.width >= 200 && rect.height >= 44;
                });
                JS), 'Every choice should use the available width and a touch-sized row');

            $input = $client->getWebDriver()->findElement(WebDriverBy::cssSelector('#User_roles input[type=checkbox]:not(:checked)'));
            $value = $input->getAttribute('value');
            $input->sendKeys(WebDriverKeys::SPACE);
            self::assertTrue($client->executeScript('return [...document.querySelectorAll("#User_roles input:checked")].some(input => input.value === arguments[0])', [$value]));
        } finally {
            $window->setSize($originalSize);
        }
    }

    public function testSitesAreSearchedAndPickedFromTheKeyboard(): void
    {
        $client = $this->createPantherClientWithLogin();
        $window = $client->getWebDriver()->manage()->window();
        $originalSize = $window->getSize();

        try {
            $window->setSize(new WebDriverDimension(390, 844));
            $client->request('GET', '/admin/newsletter/automation/new');
            $this->waitForElement($client, '#Automation_hosts + .ts-wrapper', 'The site search should load');
            $client->executeScript(<<<'JS'
                const source = document.querySelector('#Automation_source');
                source.value = 'page';
                source.dispatchEvent(new Event('change', {bubbles: true}));
                JS);
            self::assertTrue($this->pollUntilTrue($client, <<<'JS'
                const wrapper = document.querySelector('#Automation_hosts + .ts-wrapper');
                return wrapper.offsetWidth >= 200 && [...wrapper.querySelectorAll('input')].some(input => input.placeholder === 'Every site');
                JS), 'An empty selection should say that every site is watched');

            $client->findElement(WebDriverBy::cssSelector('#Automation_hosts + .ts-wrapper .ts-control'))->click();
            // ChromeDriver can leave the focus on the control it clicked; a real click moves it to the search.
            self::assertTrue($this->pollUntilTrue($client, <<<'JS'
                const search = document.querySelector('#Automation_hosts + .ts-wrapper .dropdown-input');
                search.focus();
                return document.activeElement === search;
                JS), 'Opening the list should offer a search');
            $client->getKeyboard()->sendKeys('localhost.dev');
            self::assertTrue($this->pollUntilTrue($client, <<<'JS'
                const options = [...document.querySelectorAll('#Automation_hosts + .ts-wrapper [data-selectable]')];
                return options.length > 0 && options.every(option => option.textContent.includes('localhost.dev'));
                JS), 'Typing should narrow the sites down');
            $client->getKeyboard()->sendKeys(WebDriverKeys::ENTER);
            self::assertTrue($this->pollUntilTrue($client, <<<'JS'
                return new FormData(document.querySelector('form[name="Automation"]')).getAll('Automation[hosts][]').join() === 'localhost.dev'
                    && document.documentElement.scrollWidth <= window.innerWidth;
                JS), 'Enter should pick the site found');
        } finally {
            $window->setSize($originalSize);
        }
    }

    public function testNewAutomationStepsHaveIndependentResponsivePreviews(): void
    {
        $client = $this->createPantherClientWithLogin();
        $window = $client->getWebDriver()->manage()->window();
        $originalSize = $window->getSize();

        try {
            $window->setSize(new WebDriverDimension(1500, 960));
            $client->request('GET', '/admin/newsletter/automation/new');
            $this->waitForElement($client, '.field-collection-add-button', 'The automation editor should load');
            $add = $client->findElement(WebDriverBy::cssSelector('.field-collection-add-button'));
            $add->click();
            $this->waitForElement($client, '[data-preview-step="0"] .pw-newsletter-design-editor', 'The first step should open');
            $client->executeScript(<<<'JS'
                const audience = document.querySelector('#Automation_audience');
                audience.value = [...audience.options].find(option => option.value).value;
                audience.dispatchEvent(new Event('change', {bubbles: true}));
                JS);
            $client->findElement(WebDriverBy::id('Automation_steps_0_subject'))->sendKeys('Welcome to the mountains');
            $paragraph = '[data-preview-step="0"] .ce-paragraph';
            $this->waitForElement($client, $paragraph, 'The block editor should be ready');
            $client->findElement(WebDriverBy::cssSelector($paragraph))->sendKeys('Hello %name%. Discover our latest walks.');
            self::assertTrue($this->pollUntilTrue($client, <<<'JS'
                const panel = document.querySelector('[data-preview-step="0"]');
                return panel.querySelector('iframe').srcdoc.includes('Hello Alex. Discover our latest walks.')
                    && !panel.querySelector('[data-test-url]').disabled;
                JS), 'The current step should render the unsaved body before testing');
            $client->findElement(WebDriverBy::cssSelector('[data-preview-step="0"] [data-test-url]'))->click();
            self::assertTrue($this->pollUntilTrue($client, <<<'JS'
                return document.querySelector('[data-test-status]').textContent.includes('admin@example.tld');
                JS), 'The test should go to the logged-in editor without submitting the form');
            self::assertTrue($this->pollUntilTrue($client, <<<'JS'
                const panel = document.querySelector('[data-preview-step="0"]');
                const editor = panel.querySelector('.pw-newsletter-design-editor').getBoundingClientRect();
                const preview = panel.querySelector('.pw-newsletter-design-preview').getBoundingClientRect();
                return editor.width > 0 && preview.left >= editor.right && preview.width > 0;
                JS), 'The preview should be next to the editor on a wide screen');

            $add->click();
            $window->setSize(new WebDriverDimension(390, 844));
            $selector = '[data-preview-step="1"] [data-design-panel="preview"]';
            $this->waitForElement($client, $selector, 'Narrow screens should offer a preview switch');
            // After resizing, Chrome can scroll the focused subject while WebDriver is aiming at the switch.
            $client->executeScript('document.querySelector(arguments[0]).scrollIntoView({block: "center", behavior: "instant"})', [$selector]);
            $client->findElement(WebDriverBy::cssSelector($selector))->click();
            self::assertTrue($this->pollUntilTrue($client, <<<'JS'
                const first = document.querySelector('[data-preview-step="0"]');
                const second = document.querySelector('[data-preview-step="1"]');
                return first.querySelector('.pw-newsletter-design-editor').offsetWidth > 0
                    && second.querySelector('.pw-newsletter-design-editor').offsetWidth === 0
                    && second.querySelector('[data-test-url]').offsetWidth > 0
                    && document.documentElement.scrollWidth <= window.innerWidth;
                JS), 'Only the second step should switch to preview, without overflowing the page');
            self::assertTrue($client->executeScript(<<<'JS'
                const unit = document.querySelector('[data-preview-step="0"] [data-delay-unit]');
                const style = getComputedStyle(unit);
                const available = unit.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
                const context = document.createElement('canvas').getContext('2d');
                context.font = style.font;
                return available >= Math.floor(context.measureText(unit.selectedOptions[0].text).width);
                JS), 'The delay unit should be readable in full on a narrow screen');
        } finally {
            $window->setSize($originalSize);
        }
    }

    public function testMediaSettingsStackOnTabletAndSaveActionsShareAMobileRow(): void
    {
        $client = $this->createPantherClientWithLogin();
        $window = $client->getWebDriver()->manage()->window();
        $originalSize = $window->getSize();

        try {
            $window->setSize(new WebDriverDimension(800, 1000));
            $client->request('GET', '/admin/media/new');
            $this->waitForElement($client, '.ea-new-form .form-column', 'Media form should load');
            self::assertTrue($client->executeScript(<<<'JS'
                const columns = [...document.querySelectorAll('.ea-new-form > .row > .form-column')];
                const main = columns[0].getBoundingClientRect();
                const settings = columns[1].getBoundingClientRect();
                return Math.abs(main.left - settings.left) < 2 && settings.top >= main.bottom;
                JS), 'Tablet settings should have a full row below the main fields');

            $window->setSize(new WebDriverDimension(390, 844));
            self::assertTrue($this->pollUntilTrue($client, <<<'JS'
                const actions = document.querySelector('.page-actions');
                const primary = actions.querySelector('.action-saveAndReturn');
                const secondary = actions.querySelector('.action-saveAndAddAnother');
                if (!primary || !secondary) return false;
                const first = primary.getBoundingClientRect();
                const second = secondary.getBoundingClientRect();
                return actions.firstElementChild === primary && first.left < second.left
                    && Math.abs(first.top - second.top) < 2 && first.height >= 44 && second.height >= 44
                    && document.documentElement.scrollWidth <= window.innerWidth;
                JS), 'Mobile save actions should be reachable in one row, in keyboard order');
        } finally {
            $window->setSize($originalSize);
        }
    }
}
